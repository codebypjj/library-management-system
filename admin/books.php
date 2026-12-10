<?php

declare(strict_types=1);

/**
 * Admin book management.
 *
 * Features:
 * - Add books
 * - Edit book details and total inventory
 * - Archive and restore books
 * - Search, filter, and paginate
 *
 * There is deliberately no delete operation.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const BOOKS_PER_PAGE = 10;
const BOOK_SEARCH_MAX = 100;
const BOOK_TITLE_MAX = 200;
const BOOK_AUTHOR_MAX = 150;
const BOOK_ISBN_MAX = 20;
const BOOK_PUBLISHER_MAX = 150;
const BOOK_SHELF_MAX = 100;
const BOOK_DESCRIPTION_MAX = 10000;
const BOOK_MAX_COPIES = 100000;

const BOOK_STATUS_LABELS = [
    'active' => 'Active',
    'archived' => 'Archived',
];

function book_e(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function book_request_string(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? $source[$key]
        : '';
}

function book_parse_id(mixed $value): ?int
{
    if (
        (!is_string($value) && !is_int($value))
        || (string) $value === ''
        || !ctype_digit((string) $value)
        || strlen((string) $value) > 10
    ) {
        return null;
    }

    $id = (int) $value;

    return $id >= 1 && $id <= 4294967295 ? $id : null;
}

function book_parse_integer(mixed $value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    $value = (string) $value;

    if ($value === '' || !ctype_digit($value) || strlen($value) > 10) {
        return null;
    }

    return (int) $value;
}

function book_url(array $filters, int $page = 1, ?int $editId = null): string
{
    $params = [];

    foreach ($filters as $key => $value) {
        if ($value !== '') {
            $params[$key] = $value;
        }
    }

    if ($page > 1) {
        $params['page'] = $page;
    }

    if ($editId !== null) {
        $params['edit'] = $editId;
    }

    $query = http_build_query($params);

    return 'books.php' . ($query !== '' ? '?' . $query : '');
}

function book_set_flash(string $type, string $message): void
{
    $_SESSION[$type === 'success' ? 'flash_success' : 'flash_error'] = $message;
}

function book_validate_form(array $source): array
{
    $data = [
        'isbn' => trim(book_request_string($source, 'isbn')),
        'title' => trim(book_request_string($source, 'title')),
        'author' => trim(book_request_string($source, 'author')),
        'publisher' => trim(book_request_string($source, 'publisher')),
        'publication_year' => trim(book_request_string($source, 'publication_year')),
        'category_id' => trim(book_request_string($source, 'category_id')),
        'description' => trim(book_request_string($source, 'description')),
        'shelf_location' => trim(book_request_string($source, 'shelf_location')),
        'total_copies' => book_parse_integer($source['total_copies'] ?? null),
    ];

    $errors = [];

    if ($data['title'] === '') {
        $errors[] = 'Book title is required.';
    } elseif (mb_strlen($data['title']) > BOOK_TITLE_MAX) {
        $errors[] = 'Book title must not exceed ' . BOOK_TITLE_MAX . ' characters.';
    }

    if ($data['author'] === '') {
        $errors[] = 'Author is required.';
    } elseif (mb_strlen($data['author']) > BOOK_AUTHOR_MAX) {
        $errors[] = 'Author must not exceed ' . BOOK_AUTHOR_MAX . ' characters.';
    }

    if ($data['isbn'] !== '' && mb_strlen($data['isbn']) > BOOK_ISBN_MAX) {
        $errors[] = 'ISBN must not exceed ' . BOOK_ISBN_MAX . ' characters.';
    }

    if ($data['publisher'] !== '' && mb_strlen($data['publisher']) > BOOK_PUBLISHER_MAX) {
        $errors[] = 'Publisher must not exceed ' . BOOK_PUBLISHER_MAX . ' characters.';
    }

    if ($data['shelf_location'] !== '' && mb_strlen($data['shelf_location']) > BOOK_SHELF_MAX) {
        $errors[] = 'Shelf location must not exceed ' . BOOK_SHELF_MAX . ' characters.';
    }

    if (mb_strlen($data['description']) > BOOK_DESCRIPTION_MAX) {
        $errors[] = 'Description must not exceed ' . BOOK_DESCRIPTION_MAX . ' characters.';
    }

    if ($data['total_copies'] === null) {
        $errors[] = 'Enter a valid total number of copies.';
    } elseif (
        $data['total_copies'] < 1
        || $data['total_copies'] > BOOK_MAX_COPIES
    ) {
        $errors[] = 'Total copies must be between 1 and ' . BOOK_MAX_COPIES . '.';
    }

    if ($data['publication_year'] !== '') {
        $year = book_parse_integer($data['publication_year']);

        if (
            $year === null
            || $year < 1901
            || $year > 2155
        ) {
            $errors[] = 'Enter a valid publication year.';
        } else {
            $data['publication_year'] = $year;
        }
    } else {
        $data['publication_year'] = null;
    }

    if ($data['category_id'] === '') {
        $data['category_id'] = null;
    } else {
        $categoryId = book_parse_id($data['category_id']);

        if ($categoryId === null) {
            $errors[] = 'Select a valid category.';
        } else {
            $data['category_id'] = $categoryId;
        }
    }

    $data['isbn'] = $data['isbn'] === '' ? null : $data['isbn'];
    $data['publisher'] = $data['publisher'] === '' ? null : $data['publisher'];
    $data['shelf_location'] = $data['shelf_location'] === '' ? null : $data['shelf_location'];
    $data['description'] = $data['description'] === '' ? null : $data['description'];

    return [$data, $errors];
}

function book_category_exists(PDO $pdo, ?int $categoryId): bool
{
    if ($categoryId === null) {
        return true;
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM categories WHERE id = :id LIMIT 1'
    );

    $stmt->execute([':id' => $categoryId]);

    return $stmt->fetchColumn() !== false;
}

function book_save(
    PDO $pdo,
    array $data,
    int $adminId,
    ?int $bookId
): array {
    if (!book_category_exists($pdo, $data['category_id'])) {
        return [
            'success' => false,
            'message' => 'The selected category no longer exists.'
        ];
    }

    try {
        $pdo->beginTransaction();

        if ($bookId === null) {
            // A new book starts with every copy available.
            $stmt = $pdo->prepare(
                "INSERT INTO books (
                    isbn,
                    title,
                    author,
                    publisher,
                    publication_year,
                    category_id,
                    description,
                    shelf_location,
                    total_copies,
                    available_copies,
                    status
                ) VALUES (
                    :isbn,
                    :title,
                    :author,
                    :publisher,
                    :publication_year,
                    :category_id,
                    :description,
                    :shelf_location,
                    :total_copies,
                    :available_copies,
                    'active'
                )"
            );

            $stmt->execute([
                ':isbn' => $data['isbn'],
                ':title' => $data['title'],
                ':author' => $data['author'],
                ':publisher' => $data['publisher'],
                ':publication_year' => $data['publication_year'],
                ':category_id' => $data['category_id'],
                ':description' => $data['description'],
                ':shelf_location' => $data['shelf_location'],
                ':total_copies' => $data['total_copies'],
                ':available_copies' => $data['total_copies'],
            ]);

            $pdo->commit();

            return [
                'success' => true,
                'message' => 'Book added successfully.'
            ];
        }

        // Lock the book before calculating inventory changes.
        $lockStmt = $pdo->prepare(
            "SELECT id, total_copies, available_copies, status
               FROM books
              WHERE id = :id
              FOR UPDATE"
        );

        $lockStmt->execute([':id' => $bookId]);

        $existing = $lockStmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The book could not be found.'
            ];
        }

        $oldTotal = (int) $existing['total_copies'];
        $oldAvailable = (int) $existing['available_copies'];

        // Preserve all unavailable copies.
        // This includes currently borrowed copies and any damaged copies
        // that have not yet been removed from the total inventory.
        $unavailableCopies = $oldTotal - $oldAvailable;

        if ($data['total_copies'] < $unavailableCopies) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'Total copies cannot be lower than the number of unavailable copies (' . $unavailableCopies . ').'
            ];
        }

        $newAvailable = $data['total_copies'] - $unavailableCopies;

        $stmt = $pdo->prepare(
            "UPDATE books
                SET isbn = :isbn,
                    title = :title,
                    author = :author,
                    publisher = :publisher,
                    publication_year = :publication_year,
                    category_id = :category_id,
                    description = :description,
                    shelf_location = :shelf_location,
                    total_copies = :total_copies,
                    available_copies = :available_copies
              WHERE id = :id"
        );

        $stmt->execute([
            ':isbn' => $data['isbn'],
            ':title' => $data['title'],
            ':author' => $data['author'],
            ':publisher' => $data['publisher'],
            ':publication_year' => $data['publication_year'],
            ':category_id' => $data['category_id'],
            ':description' => $data['description'],
            ':shelf_location' => $data['shelf_location'],
            ':total_copies' => $data['total_copies'],
            ':available_copies' => $newAvailable,
            ':id' => $bookId,
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Book details updated successfully.'
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

function book_change_status(
    PDO $pdo,
    int $bookId,
    string $newStatus
): array {
    if (!in_array($newStatus, ['active', 'archived'], true)) {
        return [
            'success' => false,
            'message' => 'Invalid book status.'
        ];
    }

    try {
        $pdo->beginTransaction();

        $lockStmt = $pdo->prepare(
            "SELECT id, status
               FROM books
              WHERE id = :id
              FOR UPDATE"
        );

        $lockStmt->execute([':id' => $bookId]);

        $book = $lockStmt->fetch(PDO::FETCH_ASSOC);

        if (!$book) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The book could not be found.'
            ];
        }

        if ($book['status'] === $newStatus) {
            $pdo->commit();

            return [
                'success' => true,
                'message' => $newStatus === 'archived'
                    ? 'This book is already archived.'
                    : 'This book is already active.'
            ];
        }

        if ($newStatus === 'archived') {
            // Active borrowings prevent archiving.
            $borrowingsStmt = $pdo->prepare(
                "SELECT COUNT(*)
                   FROM borrowings
                  WHERE book_id = :book_id
                    AND status = 'borrowed'"
            );

            $borrowingsStmt->execute([':book_id' => $bookId]);

            $activeBorrowings = (int) $borrowingsStmt->fetchColumn();

            // Pending and approved-but-not-issued requests prevent archiving.
            $requestsStmt = $pdo->prepare(
                "SELECT COUNT(*)
                   FROM borrow_requests br
                   LEFT JOIN borrowings bw
                     ON bw.request_id = br.id
                  WHERE br.book_id = :book_id
                    AND br.status IN ('pending', 'approved')
                    AND bw.id IS NULL"
            );

            $requestsStmt->execute([':book_id' => $bookId]);

            $openRequests = (int) $requestsStmt->fetchColumn();

            // Pending and ready reservations also prevent archiving.
            $reservationsStmt = $pdo->prepare(
                "SELECT COUNT(*)
                   FROM reservations
                  WHERE book_id = :book_id
                    AND status IN ('pending', 'ready')"
            );

            $reservationsStmt->execute([':book_id' => $bookId]);

            $activeReservations = (int) $reservationsStmt->fetchColumn();

            if (
                $activeBorrowings > 0
                || $openRequests > 0
                || $activeReservations > 0
            ) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'This book cannot be archived while it has active borrowings, open requests, or active reservations.'
                ];
            }
        }

        $updateStmt = $pdo->prepare(
            'UPDATE books SET status = :status WHERE id = :id'
        );

        $updateStmt->execute([
            ':status' => $newStatus,
            ':id' => $bookId
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => $newStatus === 'archived'
                ? 'Book archived successfully.'
                : 'Book restored successfully.'
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ------------------------------------------------------------------
 * Request state
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();

$search = trim(book_request_string($_GET, 'q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, BOOK_SEARCH_MAX);

$statusFilter = book_request_string($_GET, 'status');

if (!array_key_exists($statusFilter, BOOK_STATUS_LABELS)) {
    $statusFilter = '';
}

$categoryFilter = book_request_string($_GET, 'category');

$requestedPage = $_GET['page'] ?? 1;

$validatedPage = (
    is_string($requestedPage) || is_int($requestedPage)
)
    ? filter_var(
        $requestedPage,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$page = $validatedPage === false ? 1 : $validatedPage;

$editId = book_parse_id($_GET['edit'] ?? null);

$filters = [
    'q' => $search,
    'status' => $statusFilter,
    'category' => $categoryFilter,
];

$csrfValid = false;

/* ------------------------------------------------------------------
 * Handle POST actions
 * ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;

    $postedFilters = [
        'q' => mb_substr(
            trim(book_request_string($_POST, 'return_q')),
            0,
            BOOK_SEARCH_MAX
        ),
        'status' => book_request_string($_POST, 'return_status'),
        'category' => book_request_string($_POST, 'return_category'),
    ];

    if (!array_key_exists($postedFilters['status'], BOOK_STATUS_LABELS)) {
        $postedFilters['status'] = '';
    }

    $postedPage = book_parse_integer($_POST['return_page'] ?? 1);
    $redirectPage = ($postedPage !== null && $postedPage > 0)
        ? $postedPage
        : 1;

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        book_set_flash('error', 'Your form session is invalid or has expired.');
    } else {
        $action = book_request_string($_POST, 'action');

        try {
            if ($action === 'add' || $action === 'update') {
                [$data, $errors] = book_validate_form($_POST);

                $postedBookId = null;

                if ($action === 'update') {
                    $postedBookId = book_parse_id($_POST['book_id'] ?? null);

                    if ($postedBookId === null) {
                        $errors[] = 'Invalid book record.';
                    }
                }

                if ($errors !== []) {
                    book_set_flash('error', implode(' ', $errors));

                    header(
                        'Location: ' . book_url(
                            $postedFilters,
                            $redirectPage,
                            $postedBookId
                        ),
                        true,
                        303
                    );
                    exit;
                }

                $result = book_save(
                    $pdo,
                    $data,
                    (int) $admin['id'],
                    $postedBookId
                );
            } elseif ($action === 'archive' || $action === 'restore') {
                $postedBookId = book_parse_id($_POST['book_id'] ?? null);

                if ($postedBookId === null) {
                    $result = [
                        'success' => false,
                        'message' => 'Invalid book record.'
                    ];
                } else {
                    $result = book_change_status(
                        $pdo,
                        $postedBookId,
                        $action === 'archive' ? 'archived' : 'active'
                    );
                }
            } else {
                $result = [
                    'success' => false,
                    'message' => 'Invalid action.'
                ];
            }

            book_set_flash(
                $result['success'] ? 'success' : 'error',
                $result['message']
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1062) {
                book_set_flash(
                    'error',
                    'That ISBN is already assigned to another book.'
                );
            } elseif ($driverCode === 1213 || $driverCode === 1205) {
                book_set_flash(
                    'error',
                    'The system is busy processing another transaction. Please try again.'
                );
            } else {
                error_log(
                    'Admin book management database error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                book_set_flash(
                    'error',
                    'The book operation could not be completed. Please try again later.'
                );
            }
        } catch (Throwable $ex) {
            error_log(
                'Admin book management error (admin '
                    . $admin['id'] . '): ' . $ex->getMessage()
            );

            book_set_flash(
                'error',
                'The book operation could not be completed. Please try again later.'
            );
        }
    }

    header(
        'Location: ' . book_url($postedFilters, $redirectPage),
        true,
        303
    );
    exit;
}

/* ------------------------------------------------------------------
 * Flash messages
 * ------------------------------------------------------------------ */

$flashSuccess = $_SESSION['flash_success'] ?? '';
$flashError = $_SESSION['flash_error'] ?? '';

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

/* ------------------------------------------------------------------
 * Load categories and list data
 * ------------------------------------------------------------------ */

$categories = [];
$rows = [];
$bookCounts = [
    'all' => 0,
    'active' => 0,
    'archived' => 0,
];
$filteredCount = 0;
$totalPages = 1;
$loadError = false;
$editBook = null;

try {
    $categoryStmt = $pdo->query(
        'SELECT id, name FROM categories ORDER BY name ASC, id ASC'
    );

    $categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);

    // Validate category filter against actual category IDs.
    if ($categoryFilter !== '') {
        if ($categoryFilter === 'none') {
            // Special filter for books without a category.
        } else {
            $parsedCategory = book_parse_id($categoryFilter);

            $knownCategoryIds = array_map(
                static fn(array $category): int => (int) $category['id'],
                $categories
            );

            if (
                $parsedCategory === null
                || !in_array($parsedCategory, $knownCategoryIds, true)
            ) {
                $categoryFilter = '';
                $filters['category'] = '';
            } else {
                $categoryFilter = (string) $parsedCategory;
                $filters['category'] = $categoryFilter;
            }
        }
    }

    $countStmt = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(status = 'active'), 0) AS active_count,
            COALESCE(SUM(status = 'archived'), 0) AS archived_count
         FROM books"
    );

    $countData = $countStmt->fetch(PDO::FETCH_ASSOC);

    $bookCounts = [
        'all' => (int) $countData['total'],
        'active' => (int) $countData['active_count'],
        'archived' => (int) $countData['archived_count'],
    ];

    $conditions = [];
    $params = [];

    if ($statusFilter !== '') {
        $conditions[] = 'b.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($categoryFilter === 'none') {
        $conditions[] = 'b.category_id IS NULL';
    } elseif ($categoryFilter !== '') {
        $conditions[] = 'b.category_id = :category_id';
        $params[':category_id'] = (int) $categoryFilter;
    }

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "(
            b.title LIKE :q_title ESCAPE '!'
            OR b.author LIKE :q_author ESCAPE '!'
            OR b.isbn LIKE :q_isbn ESCAPE '!'
            OR b.publisher LIKE :q_publisher ESCAPE '!'
        )";

        $params[':q_title'] = $like;
        $params[':q_author'] = $like;
        $params[':q_isbn'] = $like;
        $params[':q_publisher'] = $like;
    }

    $where = $conditions !== []
        ? 'WHERE ' . implode(' AND ', $conditions)
        : '';

    $filteredStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM books b $where"
    );

    foreach ($params as $name => $value) {
        $filteredStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $filteredStmt->execute();

    $filteredCount = (int) $filteredStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($filteredCount / BOOKS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * BOOKS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            b.id,
            b.isbn,
            b.title,
            b.author,
            b.publisher,
            b.publication_year,
            b.category_id,
            b.description,
            b.shelf_location,
            b.total_copies,
            b.available_copies,
            b.status,
            c.name AS category_name
         FROM books b
         LEFT JOIN categories c ON c.id = b.category_id
         $where
         ORDER BY b.created_at DESC, b.id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $listStmt->bindValue(':limit', BOOKS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $listStmt->execute();

    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($editId !== null) {
        $editStmt = $pdo->prepare(
            "SELECT
                id,
                isbn,
                title,
                author,
                publisher,
                publication_year,
                category_id,
                description,
                shelf_location,
                total_copies,
                available_copies,
                status
             FROM books
             WHERE id = :id
             LIMIT 1"
        );

        $editStmt->execute([':id' => $editId]);

        $editBook = $editStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($editBook === null) {
            book_set_flash('error', 'The selected book could not be found.');

            header(
                'Location: ' . book_url($filters, $page),
                true,
                303
            );
            exit;
        }
    }
} catch (Throwable $ex) {
    error_log(
        'Admin books list error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$hasFilters = (
    $search !== ''
    || $statusFilter !== ''
    || $categoryFilter !== ''
);

$firstShown = $filteredCount > 0
    ? (($page - 1) * BOOKS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

$formAction = $editBook !== null ? 'update' : 'add';

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Book Management | Library Management System</title>

    <style>
        :root {
            --bg: #f3f5f8;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --primary: #1d4e89;
            --border: #c9d1dc;
            --success: #18794e;
            --success-bg: #eaf7ef;
            --danger: #b42318;
            --danger-bg: #fdecea;
            --warning: #875400;
            --warning-bg: #fff4d6;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            line-height: 1.5;
        }

        header {
            background: var(--card);
            border-bottom: 1px solid var(--border);
        }

        .bar {
            max-width: 1250px;
            margin: 0 auto;
            padding: 12px 16px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .brand {
            font-weight: 700;
        }

        .who {
            display: flex;
            align-items: center;
            gap: 12px;
            font-size: 0.95rem;
        }

        .logout {
            padding: 8px 14px;
            font: inherit;
            font-weight: 600;
            color: var(--primary);
            background: #fff;
            border: 1px solid var(--primary);
            border-radius: 6px;
            cursor: pointer;
        }

        .logout:hover {
            background: var(--primary);
            color: #fff;
        }

        main {
            max-width: 1250px;
            margin: 0 auto;
            padding: 24px 16px 40px;
        }

        .back {
            display: inline-block;
            margin-bottom: 12px;
            color: var(--primary);
        }

        h1 {
            margin: 0 0 4px;
            font-size: 1.5rem;
        }

        h2 {
            margin: 0 0 14px;
            font-size: 1.2rem;
        }

        .sub {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .notice {
            padding: 12px 14px;
            margin: 14px 0;
            border-radius: 6px;
        }

        .success {
            color: var(--success);
            background: var(--success-bg);
            border: 1px solid var(--success);
        }

        .error {
            color: var(--danger);
            background: var(--danger-bg);
            border: 1px solid var(--danger);
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
            margin: 18px 0 24px;
        }

        .stat {
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .stat-label {
            display: block;
            color: var(--muted);
            font-size: 0.85rem;
        }

        .stat-value {
            display: block;
            margin-top: 4px;
            font-size: 1.5rem;
            font-weight: 750;
        }

        .panel {
            padding: 18px;
            margin-bottom: 22px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px;
        }

        .field {
            min-width: 0;
        }

        .field.full {
            grid-column: 1 / -1;
        }

        label {
            display: block;
            margin-bottom: 5px;
            font-size: 0.88rem;
            font-weight: 650;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 10px 11px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        textarea {
            min-height: 90px;
            resize: vertical;
        }

        input:focus,
        select:focus,
        textarea:focus {
            outline: 2px solid #9bbce0;
            outline-offset: 1px;
        }

        .help {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 0.8rem;
        }

        .form-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            margin-top: 16px;
        }

        .btn {
            display: inline-block;
            padding: 9px 14px;
            font: inherit;
            font-weight: 650;
            color: #fff;
            background: var(--primary);
            border: 0;
            border-radius: 6px;
            cursor: pointer;
            text-decoration: none;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .btn-secondary {
            color: var(--text);
            background: #e8edf3;
        }

        .btn-danger {
            background: var(--danger);
        }

        .btn-success {
            background: var(--success);
        }

        .filters {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
            gap: 12px;
            align-items: end;
            margin-bottom: 14px;
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .filter-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .clear {
            color: var(--primary);
            white-space: nowrap;
        }

        .table-wrap {
            overflow-x: auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 12px;
            text-align: left;
            vertical-align: top;
            font-size: 0.9rem;
        }

        thead th {
            color: var(--muted);
            background: #eaeff5;
            font-size: 0.8rem;
            white-space: nowrap;
        }

        tbody tr+tr td {
            border-top: 1px solid var(--border);
        }

        .book-title {
            font-weight: 700;
        }

        .detail {
            display: block;
            color: var(--muted);
            font-size: 0.82rem;
            overflow-wrap: anywhere;
        }

        .tag {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .tag-active {
            color: var(--success);
            background: var(--success-bg);
        }

        .tag-archived {
            color: var(--warning);
            background: var(--warning-bg);
        }

        .actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 7px;
            min-width: 150px;
        }

        .actions .btn {
            padding: 7px 10px;
            font-size: 0.82rem;
        }

        .actions form {
            margin: 0;
        }

        .empty {
            padding: 30px 16px;
            text-align: center;
            color: var(--muted);
        }

        .empty strong {
            display: block;
            margin-bottom: 4px;
            color: var(--text);
        }

        .range {
            color: var(--muted);
            font-size: 0.9rem;
        }

        .pager {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 16px;
        }

        .pages {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .pages a,
        .pages span {
            min-width: 36px;
            padding: 6px 10px;
            text-align: center;
            font-size: 0.9rem;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--card);
            color: var(--primary);
            text-decoration: none;
        }

        .pages .current {
            color: #fff;
            background: var(--primary);
            border-color: var(--primary);
            font-weight: 650;
        }

        .pages .disabled {
            color: var(--muted);
            background: transparent;
        }

        @media (max-width: 850px) {
            .filters {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .filters .search,
            .filter-actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 600px) {
            .stats {
                grid-template-columns: 1fr;
            }

            .form-grid,
            .filters {
                grid-template-columns: 1fr;
            }

            .field.full,
            .filters .search,
            .filter-actions {
                grid-column: auto;
            }
        }
    </style>
</head>

<body>
    <header>
        <div class="bar">
            <span class="brand">Library Management System</span>

            <div class="who">
                <span><?= book_e($admin['full_name'] ?? 'Administrator') ?> (Admin)</span>

                <form method="post" action="../logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= book_e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <a class="back" href="dashboard.php">&larr; Back to Dashboard</a>

        <h1>Book Management</h1>
        <p class="sub">
            Add, update, search, and archive library books.
        </p>

        <?php if (is_string($flashSuccess) && $flashSuccess !== ''): ?>
            <div class="notice success" role="status">
                <?= book_e($flashSuccess) ?>
            </div>
        <?php endif; ?>

        <?php if (is_string($flashError) && $flashError !== ''): ?>
            <div class="notice error" role="alert">
                <?= book_e($flashError) ?>
            </div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="notice error" role="alert">
                Some book-management data could not be loaded. Please try again later.
            </div>
        <?php endif; ?>

        <section class="stats" aria-label="Book statistics">
            <div class="stat">
                <span class="stat-label">Total Books</span>
                <span class="stat-value"><?= book_e($bookCounts['all']) ?></span>
            </div>

            <div class="stat">
                <span class="stat-label">Active Books</span>
                <span class="stat-value"><?= book_e($bookCounts['active']) ?></span>
            </div>

            <div class="stat">
                <span class="stat-label">Archived Books</span>
                <span class="stat-value"><?= book_e($bookCounts['archived']) ?></span>
            </div>
        </section>

        <section class="panel" id="book-form">
            <h2>
                <?= $editBook !== null ? 'Edit Book' : 'Add New Book' ?>
            </h2>

            <?php if ($editBook !== null): ?>
                <p class="help">
                    Editing book #<?= book_e($editBook['id']) ?>.
                    Total inventory changes preserve unavailable copies.
                </p>
            <?php endif; ?>

            <form method="post" action="<?= book_e(book_url($filters, $page)) ?>">
                <input type="hidden" name="csrf_token" value="<?= book_e($csrfToken) ?>">
                <input type="hidden" name="action" value="<?= book_e($formAction) ?>">

                <?php if ($editBook !== null): ?>
                    <input
                        type="hidden"
                        name="book_id"
                        value="<?= book_e($editBook['id']) ?>">
                <?php endif; ?>

                <input type="hidden" name="return_q" value="<?= book_e($search) ?>">
                <input type="hidden" name="return_status" value="<?= book_e($statusFilter) ?>">
                <input type="hidden" name="return_category" value="<?= book_e($categoryFilter) ?>">
                <input type="hidden" name="return_page" value="<?= book_e($page) ?>">

                <div class="form-grid">
                    <div class="field">
                        <label for="title">Book Title *</label>
                        <input
                            type="text"
                            id="title"
                            name="title"
                            maxlength="<?= BOOK_TITLE_MAX ?>"
                            required
                            value="<?= book_e($editBook['title'] ?? '') ?>">
                    </div>

                    <div class="field">
                        <label for="author">Author *</label>
                        <input
                            type="text"
                            id="author"
                            name="author"
                            maxlength="<?= BOOK_AUTHOR_MAX ?>"
                            required
                            value="<?= book_e($editBook['author'] ?? '') ?>">
                    </div>

                    <div class="field">
                        <label for="isbn">ISBN</label>
                        <input
                            type="text"
                            id="isbn"
                            name="isbn"
                            maxlength="<?= BOOK_ISBN_MAX ?>"
                            value="<?= book_e($editBook['isbn'] ?? '') ?>"
                            placeholder="Optional">
                    </div>

                    <div class="field">
                        <label for="publisher">Publisher</label>
                        <input
                            type="text"
                            id="publisher"
                            name="publisher"
                            maxlength="<?= BOOK_PUBLISHER_MAX ?>"
                            value="<?= book_e($editBook['publisher'] ?? '') ?>"
                            placeholder="Optional">
                    </div>

                    <div class="field">
                        <label for="publication_year">Publication Year</label>
                        <input
                            type="number"
                            id="publication_year"
                            name="publication_year"
                            min="1901"
                            max="2155"
                            value="<?= book_e($editBook['publication_year'] ?? '') ?>"
                            placeholder="Optional">
                    </div>

                    <div class="field">
                        <label for="category_id">Category</label>
                        <select id="category_id" name="category_id">
                            <option value="">No category</option>

                            <?php foreach ($categories as $category): ?>
                                <option
                                    value="<?= book_e($category['id']) ?>"
                                    <?= (
                                        $editBook !== null
                                        && (int) ($editBook['category_id'] ?? 0) === (int) $category['id']
                                    ) ? 'selected' : '' ?>>
                                    <?= book_e($category['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field">
                        <label for="total_copies">Total Copies *</label>
                        <input
                            type="number"
                            id="total_copies"
                            name="total_copies"
                            min="1"
                            max="<?= BOOK_MAX_COPIES ?>"
                            required
                            value="<?= book_e($editBook['total_copies'] ?? 1) ?>">

                        <?php if ($editBook !== null): ?>
                            <span class="help">
                                Current available:
                                <?= book_e($editBook['available_copies']) ?>.
                                Current unavailable:
                                <?= book_e(
                                    (int) $editBook['total_copies']
                                        - (int) $editBook['available_copies']
                                ) ?>.
                            </span>
                        <?php else: ?>
                            <span class="help">
                                New books start with all copies available.
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="field">
                        <label for="shelf_location">Shelf Location</label>
                        <input
                            type="text"
                            id="shelf_location"
                            name="shelf_location"
                            maxlength="<?= BOOK_SHELF_MAX ?>"
                            value="<?= book_e($editBook['shelf_location'] ?? '') ?>"
                            placeholder="Optional">
                    </div>

                    <div class="field full">
                        <label for="description">Description</label>
                        <textarea
                            id="description"
                            name="description"
                            maxlength="<?= BOOK_DESCRIPTION_MAX ?>"
                            placeholder="Optional book description..."><?= book_e($editBook['description'] ?? '') ?></textarea>
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn">
                        <?= $editBook !== null ? 'Save Changes' : 'Add Book' ?>
                    </button>

                    <?php if ($editBook !== null): ?>
                        <a
                            href="<?= book_e(book_url($filters, $page)) ?>"
                            class="btn btn-secondary">
                            Cancel Editing
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section>
            <h2>Book Inventory</h2>

            <form class="filters" method="get" action="books.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input
                        type="search"
                        id="q"
                        name="q"
                        maxlength="<?= BOOK_SEARCH_MAX ?>"
                        value="<?= book_e($search) ?>"
                        placeholder="Title, author, ISBN, or publisher">
                </div>

                <div>
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All statuses</option>

                        <?php foreach (BOOK_STATUS_LABELS as $value => $label): ?>
                            <option
                                value="<?= book_e($value) ?>"
                                <?= $statusFilter === $value ? 'selected' : '' ?>>
                                <?= book_e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label for="category">Category</label>
                    <select id="category" name="category">
                        <option value="">All categories</option>
                        <option
                            value="none"
                            <?= $categoryFilter === 'none' ? 'selected' : '' ?>>
                            No category
                        </option>

                        <?php foreach ($categories as $category): ?>
                            <option
                                value="<?= book_e($category['id']) ?>"
                                <?= $categoryFilter === (string) $category['id'] ? 'selected' : '' ?>>
                                <?= book_e($category['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn">Apply</button>

                    <?php if ($hasFilters): ?>
                        <a href="books.php" class="clear">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (!$loadError && $filteredCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No books match your search or filters.</strong>
                            Try different keywords or clear your filters.
                        <?php else: ?>
                            <strong>No books have been added yet.</strong>
                            Use the form above to add your first book.
                        <?php endif; ?>
                    </div>
                </div>

            <?php elseif (!$loadError): ?>
                <p class="range">
                    Showing <?= book_e($firstShown) ?>
                    &ndash;
                    <?= book_e($lastShown) ?>
                    of <?= book_e($filteredCount) ?> books
                </p>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Category</th>
                                <th>Location</th>
                                <th>Inventory</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($rows as $book): ?>
                                <?php
                                $status = (string) $book['status'];

                                $total = (int) $book['total_copies'];
                                $available = (int) $book['available_copies'];
                                $unavailable = $total - $available;

                                $tagClass = $status === 'active'
                                    ? 'tag-active'
                                    : 'tag-archived';
                                ?>

                                <tr>
                                    <td>
                                        <span class="book-title">
                                            <?= book_e($book['title']) ?>
                                        </span>

                                        <span class="detail">
                                            by <?= book_e($book['author']) ?>
                                        </span>

                                        <?php if ($book['isbn'] !== null && $book['isbn'] !== ''): ?>
                                            <span class="detail">
                                                ISBN: <?= book_e($book['isbn']) ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($book['publisher'] !== null && $book['publisher'] !== ''): ?>
                                            <span class="detail">
                                                <?= book_e($book['publisher']) ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($book['publication_year'] !== null): ?>
                                            <span class="detail">
                                                Published: <?= book_e($book['publication_year']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?= $book['category_name'] !== null
                                            ? book_e($book['category_name'])
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <?= $book['shelf_location'] !== null
                                            && $book['shelf_location'] !== ''
                                            ? book_e($book['shelf_location'])
                                            : '—' ?>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= book_e($available) ?>
                                            / <?= book_e($total) ?> available
                                        </strong>

                                        <span class="detail">
                                            <?= book_e($unavailable) ?> unavailable
                                        </span>
                                    </td>

                                    <td>
                                        <span class="tag <?= book_e($tagClass) ?>">
                                            <?= book_e(ucfirst($status)) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <div class="actions">
                                            <a
                                                class="btn"
                                                href="<?= book_e(book_url($filters, $page, (int) $book['id'])) ?>#book-form">
                                                Edit
                                            </a>

                                            <?php if ($status === 'active'): ?>
                                                <form
                                                    method="post"
                                                    action="<?= book_e(book_url($filters, $page)) ?>"
                                                    onsubmit="return confirm('Archive this book? It cannot be archived while it has active borrowings, open requests, or active reservations.');">
                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= book_e($csrfToken) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="archive">
                                                    <input
                                                        type="hidden"
                                                        name="book_id"
                                                        value="<?= book_e($book['id']) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_q"
                                                        value="<?= book_e($search) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_status"
                                                        value="<?= book_e($statusFilter) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_category"
                                                        value="<?= book_e($categoryFilter) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_page"
                                                        value="<?= book_e($page) ?>">

                                                    <button
                                                        type="submit"
                                                        class="btn btn-danger">
                                                        Archive
                                                    </button>
                                                </form>

                                            <?php else: ?>
                                                <form
                                                    method="post"
                                                    action="<?= book_e(book_url($filters, $page)) ?>"
                                                    onsubmit="return confirm('Restore this book to the active catalog?');">
                                                    <input
                                                        type="hidden"
                                                        name="csrf_token"
                                                        value="<?= book_e($csrfToken) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="action"
                                                        value="restore">
                                                    <input
                                                        type="hidden"
                                                        name="book_id"
                                                        value="<?= book_e($book['id']) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_q"
                                                        value="<?= book_e($search) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_status"
                                                        value="<?= book_e($statusFilter) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_category"
                                                        value="<?= book_e($categoryFilter) ?>">
                                                    <input
                                                        type="hidden"
                                                        name="return_page"
                                                        value="<?= book_e($page) ?>">

                                                    <button
                                                        type="submit"
                                                        class="btn btn-success">
                                                        Restore
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div class="pager">
                        <span class="range">
                            Page <?= book_e($page) ?>
                            of <?= book_e($totalPages) ?>
                        </span>

                        <nav class="pages" aria-label="Pagination">
                            <?php if ($page > 1): ?>
                                <a href="<?= book_e(book_url($filters, $page - 1)) ?>">
                                    Previous
                                </a>
                            <?php else: ?>
                                <span class="disabled">Previous</span>
                            <?php endif; ?>

                            <?php
                            $startPage = max(1, $page - 2);
                            $endPage = min($totalPages, $page + 2);
                            ?>

                            <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                                <?php if ($p === $page): ?>
                                    <span class="current" aria-current="page">
                                        <?= book_e($p) ?>
                                    </span>
                                <?php else: ?>
                                    <a href="<?= book_e(book_url($filters, $p)) ?>">
                                        <?= book_e($p) ?>
                                    </a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= book_e(book_url($filters, $page + 1)) ?>">
                                    Next
                                </a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </main>
</body>

</html>