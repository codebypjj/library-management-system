<?php

declare(strict_types=1);

/**
 * Student book catalog:
 * - Active books only
 * - Search, category filter, pagination
 * - Submit borrow requests
 *
 * Borrow requests do not deduct inventory.
 * Inventory is deducted only when an admin issues the book.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_role('student');
$pdo = auth_pdo();

const BOOKS_PER_PAGE = 10;
const SEARCH_MAX_CHARS = 100;
const CATEGORY_NONE = 'none';

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function get_string(string $key): string
{
    return (isset($_GET[$key]) && is_string($_GET[$key]))
        ? $_GET[$key]
        : '';
}

function catalog_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'books.php' . ($query !== '' ? '?' . $query : '');
}

function cell(mixed $value): string
{
    return ($value === null || $value === '')
        ? '—'
        : e((string) $value);
}

/**
 * Submit a borrow request safely.
 *
 * Lock order:
 * 1. Student account
 * 2. Existing borrow requests
 * 3. Existing borrowings
 * 4. Requested book
 *
 * This serializes submissions from the same student and prevents
 * duplicate open requests and borrowing-limit bypasses.
 */
function create_book_request(
    PDO $pdo,
    int $studentId,
    int $bookId
): array {
    try {
        $pdo->beginTransaction();

        // Recheck that the student account is still active.
        $userStmt = $pdo->prepare(
            "SELECT id, role, status
               FROM users
              WHERE id = :student_id
              FOR UPDATE"
        );
        $userStmt->execute([':student_id' => $studentId]);
        $student = $userStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$student
            || $student['role'] !== 'student'
            || $student['status'] !== 'active'
        ) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'Your account is not eligible to submit borrow requests.'
            ];
        }

        // Lock this student's pending and approved requests.
        $requestStmt = $pdo->prepare(
            "SELECT id, book_id, status
               FROM borrow_requests
              WHERE borrower_id = :student_id
                AND status IN ('pending', 'approved')
              ORDER BY id ASC
              FOR UPDATE"
        );
        $requestStmt->execute([':student_id' => $studentId]);
        $requests = $requestStmt->fetchAll(PDO::FETCH_ASSOC);

        // Lock this student's borrowing records.
        $borrowingStmt = $pdo->prepare(
            "SELECT request_id, book_id, status
               FROM borrowings
              WHERE borrower_id = :student_id
              ORDER BY id ASC
              FOR UPDATE"
        );
        $borrowingStmt->execute([':student_id' => $studentId]);
        $borrowings = $borrowingStmt->fetchAll(PDO::FETCH_ASSOC);

        $issuedRequestIds = [];
        $activeBorrowingCount = 0;
        $hasActiveBorrowingForBook = false;

        foreach ($borrowings as $borrowing) {
            $issuedRequestIds[(int) $borrowing['request_id']] = true;

            if ($borrowing['status'] === 'borrowed') {
                $activeBorrowingCount++;

                if ((int) $borrowing['book_id'] === $bookId) {
                    $hasActiveBorrowingForBook = true;
                }
            }
        }

        $openRequestCount = 0;
        $hasOpenRequestForBook = false;

        foreach ($requests as $request) {
            $requestId = (int) $request['id'];

            // An approved request with an existing borrowing has
            // already been issued and must not count as an open request.
            if (isset($issuedRequestIds[$requestId])) {
                continue;
            }

            $openRequestCount++;

            if ((int) $request['book_id'] === $bookId) {
                $hasOpenRequestForBook = true;
            }
        }

        if ($hasActiveBorrowingForBook) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'You already have an active borrowing for this book.'
            ];
        }

        if ($hasOpenRequestForBook) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'You already have a pending or approved request for this book.'
            ];
        }

        // Lock the book so its status and availability cannot change
        // while this request is being validated.
        $bookStmt = $pdo->prepare(
            "SELECT id, status, available_copies
               FROM books
              WHERE id = :book_id
              FOR UPDATE"
        );
        $bookStmt->execute([':book_id' => $bookId]);
        $book = $bookStmt->fetch(PDO::FETCH_ASSOC);

        if (!$book || $book['status'] !== 'active') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This book is no longer available in the catalog.'
            ];
        }

        if ((int) $book['available_copies'] < 1) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'There are currently no available copies of this book.'
            ];
        }

        // Read the configured borrowing limit.
        $settingStmt = $pdo->prepare(
            "SELECT setting_value
               FROM system_settings
              WHERE setting_key = 'max_borrow_limit'
              LIMIT 1"
        );
        $settingStmt->execute();

        $rawLimit = $settingStmt->fetchColumn();
        $borrowLimit = filter_var(
            $rawLimit,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 100]]
        );

        if ($borrowLimit === false) {
            $borrowLimit = 3;
        }

        $currentCommitments = $activeBorrowingCount + $openRequestCount;

        if ($currentCommitments >= $borrowLimit) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'You have reached your borrowing limit. Please wait until a request is completed or a book is returned.'
            ];
        }

        // Create the request. Do NOT deduct available_copies here.
        $insertStmt = $pdo->prepare(
            "INSERT INTO borrow_requests
                (borrower_id, book_id, status)
             VALUES
                (:student_id, :book_id, 'pending')"
        );

        $insertStmt->execute([
            ':student_id' => $studentId,
            ':book_id' => $bookId
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Your borrow request has been submitted successfully.'
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ------------------------------------------------------------------
 * Read and validate GET input
 * ------------------------------------------------------------------ */

$search = trim(get_string('q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$rawPage = $_GET['page'] ?? 1;

$requestedPage = is_string($rawPage) || is_int($rawPage)
    ? filter_var(
        $rawPage,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$categories = [];
$categoryFilter = '';
$totalBooks = 0;
$filteredCount = 0;
$totalPages = 1;
$rows = [];
$loadError = false;

/* ------------------------------------------------------------------
 * Load catalog data
 * ------------------------------------------------------------------ */

try {
    $catStmt = $pdo->prepare(
        "SELECT c.id, c.name
           FROM categories c
          WHERE EXISTS (
                SELECT 1
                  FROM books b
                 WHERE b.category_id = c.id
                   AND b.status = 'active'
          )
          ORDER BY c.name ASC, c.id ASC"
    );

    $catStmt->execute();

    foreach ($catStmt->fetchAll(PDO::FETCH_ASSOC) as $cat) {
        $categories[(int) $cat['id']] = (string) $cat['name'];
    }

    $rawCategory = get_string('category');

    if ($rawCategory === CATEGORY_NONE) {
        $categoryFilter = CATEGORY_NONE;
    } elseif (
        ctype_digit($rawCategory)
        && strlen($rawCategory) <= 10
        && array_key_exists((int) $rawCategory, $categories)
    ) {
        $categoryFilter = (string) (int) $rawCategory;
    }

    $totalBooks = (int) $pdo
        ->query("SELECT COUNT(*) FROM books WHERE status = 'active'")
        ->fetchColumn();

    $conditions = ["b.status = 'active'"];
    $params = [];

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "
            (
                b.title LIKE :q_title ESCAPE '!'
                OR b.author LIKE :q_author ESCAPE '!'
                OR b.isbn LIKE :q_isbn ESCAPE '!'
            )
        ";

        $params[':q_title'] = $like;
        $params[':q_author'] = $like;
        $params[':q_isbn'] = $like;
    }

    if ($categoryFilter === CATEGORY_NONE) {
        $conditions[] = 'b.category_id IS NULL';
    } elseif ($categoryFilter !== '') {
        $conditions[] = 'b.category_id = :category_id';
        $params[':category_id'] = (int) $categoryFilter;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM books b $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $countStmt->execute();
    $filteredCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($filteredCount / BOOKS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * BOOKS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            b.id,
            b.title,
            b.author,
            b.isbn,
            b.publisher,
            b.shelf_location,
            b.available_copies,
            b.total_copies,
            c.name AS category_name
         FROM books b
         LEFT JOIN categories c ON c.id = b.category_id
         $where
         ORDER BY b.title ASC, b.id ASC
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
} catch (Throwable $ex) {
    error_log(
        'Student catalog error (user ' . $user['id'] . '): '
            . $ex->getMessage()
    );

    $loadError = true;
}

/* ------------------------------------------------------------------
 * Handle borrow-request submission
 * ------------------------------------------------------------------ */

$filters = [
    'q' => $search,
    'category' => $categoryFilter
];

$hasFilters = ($search !== '' || $categoryFilter !== '');
$csrfToken = auth_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $result = [
        'success' => false,
        'message' => 'Invalid request.'
    ];

    $postedToken = $_POST['csrf_token'] ?? null;
    $action = $_POST['action'] ?? null;
    $rawBookId = $_POST['book_id'] ?? null;

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $result['message'] = 'Your session token is invalid. Please try again.';
    } elseif ($action !== 'request') {
        $result['message'] = 'Invalid action.';
    } elseif (
        !is_string($rawBookId)
        || !ctype_digit($rawBookId)
        || strlen($rawBookId) > 10
        || (int) $rawBookId < 1
        || (int) $rawBookId > 4294967295
    ) {
        $result['message'] = 'Invalid book selection.';
    } else {
        try {
            $result = create_book_request(
                $pdo,
                (int) $user['id'],
                (int) $rawBookId
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1213 || $driverCode === 1205) {
                $result['message'] =
                    'The request could not be processed because of a temporary database conflict. Please try again.';
            } else {
                error_log(
                    'Student borrow request error (user '
                        . $user['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] =
                    'We could not submit your request right now. Please try again later.';
            }
        } catch (Throwable $ex) {
            error_log(
                'Student borrow request error (user '
                    . $user['id'] . '): ' . $ex->getMessage()
            );

            $result['message'] =
                'We could not submit your request right now. Please try again later.';
        }
    }

    if ($result['success']) {
        $_SESSION['flash_success'] = $result['message'];
    } else {
        $_SESSION['flash_error'] = $result['message'];
    }

    header(
        'Location: ' . catalog_url($filters, $page),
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

unset(
    $_SESSION['flash_success'],
    $_SESSION['flash_error']
);

$firstShown = $filteredCount > 0
    ? (($page - 1) * BOOKS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;
ui_page_start([
    'title'    => 'Book Catalog',
    'subtitle' => 'Browse the books currently in the library.',
    'role'     => 'student',
    'active'   => 'books',
    'user'     => $user,
]);
?>

        <?php if ($flashSuccess !== ''): ?>
            <div class="success" role="status">
                <?= e((string) $flashSuccess) ?>
            </div>
        <?php endif; ?>

        <?php if ($flashError !== ''): ?>
            <div class="error" role="alert">
                <?= e((string) $flashError) ?>
            </div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="error" role="alert">
                We could not load the catalog right now. Please try again later.
            </div>
        <?php else: ?>

            <p class="counts">
                Books in catalog:
                <strong><?= e((string) $totalBooks) ?></strong>
                &middot;
                Matching:
                <strong><?= e((string) $filteredCount) ?></strong>
            </p>

            <form class="filters" method="get" action="books.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input
                        type="search"
                        id="q"
                        name="q"
                        value="<?= e($search) ?>"
                        maxlength="<?= SEARCH_MAX_CHARS ?>"
                        placeholder="Title, author or ISBN">
                </div>

                <div>
                    <label for="category">Category</label>
                    <select id="category" name="category">
                        <option value="">All</option>

                        <option
                            value="<?= e(CATEGORY_NONE) ?>"
                            <?= $categoryFilter === CATEGORY_NONE ? 'selected' : '' ?>>
                            Uncategorized
                        </option>

                        <?php foreach ($categories as $catId => $catName): ?>
                            <option
                                value="<?= e((string) $catId) ?>"
                                <?= $categoryFilter === (string) $catId ? 'selected' : '' ?>>
                                <?= e($catName) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="actions">
                    <button type="submit" class="btn">Apply</button>

                    <?php if ($hasFilters): ?>
                        <a class="clear" href="books.php">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($filteredCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No books match your search or filters.</strong>
                            Try different keywords or
                            <a href="books.php">clear the filters</a>.
                        <?php else: ?>
                            <strong>There are no books in the catalog yet.</strong>
                            Please check back later.
                        <?php endif; ?>
                    </div>
                </div>

            <?php else: ?>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>Author</th>
                                <th>ISBN</th>
                                <th>Category</th>
                                <th>Publisher</th>
                                <th>Shelf</th>
                                <th class="num">Available copies</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php $available = (int) $row['available_copies']; ?>

                                <tr>
                                    <td data-label="Title" class="title">
                                        <?= e((string) $row['title']) ?>
                                    </td>

                                    <td data-label="Author">
                                        <?= e((string) $row['author']) ?>
                                    </td>

                                    <td data-label="ISBN">
                                        <?= cell($row['isbn']) ?>
                                    </td>

                                    <td data-label="Category">
                                        <?php if ($row['category_name'] !== null): ?>
                                            <?= e((string) $row['category_name']) ?>
                                        <?php else: ?>
                                            <span class="none">Uncategorized</span>
                                        <?php endif; ?>
                                    </td>

                                    <td data-label="Publisher">
                                        <?= cell($row['publisher']) ?>
                                    </td>

                                    <td data-label="Shelf">
                                        <?= cell($row['shelf_location']) ?>
                                    </td>

                                    <td data-label="Available copies" class="num">
                                        <?= ui_stock($available, max($available, (int) $row['total_copies'])) ?>
                                    </td>

                                    <td data-label="Action">
                                        <?php if ($available > 0): ?>
                                            <form
                                                class="request-form"
                                                method="post"
                                                action="<?= e(catalog_url($filters, $page)) ?>">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>">

                                                <input
                                                    type="hidden"
                                                    name="action"
                                                    value="request">

                                                <input
                                                    type="hidden"
                                                    name="book_id"
                                                    value="<?= e((string) $row['id']) ?>">

                                                <button
                                                    type="submit"
                                                    class="btn request-btn">
                                                    Request
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="unavailable">Unavailable</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="pager">
                    <span class="range">
                        Showing <?= e((string) $firstShown) ?>
                        &ndash;
                        <?= e((string) $lastShown) ?>
                        of <?= e((string) $filteredCount) ?>
                    </span>

                    <?php if ($totalPages > 1): ?>
                        <nav class="pages" aria-label="Pagination">

                            <?php if ($page > 1): ?>
                                <a
                                    href="<?= e(catalog_url($filters, $page - 1)) ?>"
                                    rel="prev">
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
                                        <?= e((string) $p) ?>
                                    </span>
                                <?php else: ?>
                                    <a href="<?= e(catalog_url($filters, $p)) ?>">
                                        <?= e((string) $p) ?>
                                    </a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a
                                    href="<?= e(catalog_url($filters, $page + 1)) ?>"
                                    rel="next">
                                    Next
                                </a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>

                        </nav>
                    <?php endif; ?>
                </div>

            <?php endif; ?>
        <?php endif; ?>

<?php ui_page_end(); ?>
