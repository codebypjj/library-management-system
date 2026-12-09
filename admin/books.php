<?php

declare(strict_types=1);

/**
 * Admin book management: searchable, filterable, paginated list with
 * add, edit and archive. There is deliberately no delete.
 *
 * Writes use POST with the session CSRF token (auth_csrf_token(), compared
 * with hash_equals() as in logout.php and categories.php) and
 * Post/Redirect/Get on success.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'admin'.
$user = require_role('admin');

const BOOKS_PER_PAGE   = 10;
const SEARCH_MAX_CHARS = 100;

// Allowed status filter values (books.status ENUM); anything else is ignored.
const STATUS_OPTIONS = ['active' => 'Active', 'archived' => 'Archived'];

// Special category filter value for books whose category_id is NULL.
const CATEGORY_NONE = 'none';

// Field limits (books table column sizes, plus application limits).
const TITLE_MAX       = 200;
const AUTHOR_MAX      = 150;
const PUBLISHER_MAX   = 150;
const SHELF_MAX       = 100;
const ISBN_MAX        = 20;
const DESCRIPTION_MAX = 2000;
const COPIES_MAX      = 10000;
const YEAR_MIN        = 1901;  // MySQL YEAR type range is 1901-2155
const YEAR_MAX_DB     = 2155;

const MSG_NOT_FOUND = 'That book could not be found.';
const MSG_SAVE_FAIL = 'We could not save the book. Please try again later.';
const MSG_ISBN_DUP  = 'A book with this ISBN already exists.';
const MSG_CSRF      = 'Your form session is invalid or has expired. Please try again.';

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A request parameter as a string ('' if missing or not a plain string). */
function request_string(array $source, string $key): string
{
    return (isset($source[$key]) && is_string($source[$key])) ? $source[$key] : '';
}

function post_string(string $key): string
{
    return request_string($_POST, $key);
}

/** A positive books.id (INT UNSIGNED) from text, or null. */
function parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }
    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

/** URL of this page for the given filters, page number and optional edit id. */
function books_url(array $filters, int $page = 1, ?int $editId = null): string
{
    $params = array_filter($filters, static fn(string $v): bool => $v !== '');
    if ($page > 1) {
        $params['page'] = $page;
    }
    if ($editId !== null) {
        $params['edit'] = $editId;
    }
    $query = http_build_query($params);

    return 'books.php' . ($query !== '' ? '?' . $query : '');
}

/** Hidden inputs that carry the current search / filters / page through a POST. */
function context_fields(array $filters, int $page): string
{
    $html = '';
    foreach ($filters as $name => $value) {
        if ($value !== '') {
            $html .= '<input type="hidden" name="' . e((string) $name) . '" value="' . e($value) . '">';
        }
    }
    if ($page > 1) {
        $html .= '<input type="hidden" name="page" value="' . e((string) $page) . '">';
    }

    return $html;
}

function format_date(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $ex) {
        return '—';
    }
}

/** Escaped value, or an em dash when the value is NULL or empty. */
function cell(mixed $value): string
{
    return ($value === null || $value === '') ? '—' : e((string) $value);
}

/** "1 copy" / "3 copies". */
function count_label(int $count, string $singular, string $plural): string
{
    return $count . ' ' . ($count === 1 ? $singular : $plural);
}

/* ------------------------------------------------------------------
 * Validation
 * ------------------------------------------------------------------ */

/**
 * Single-line text: trim, collapse whitespace, length limit, no control
 * characters. Returns the cleaned value ('' when empty or invalid).
 */
function clean_text_field(string $raw, string $key, string $label, int $max, bool $required, array &$errors): string
{
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $errors[$key] = $label . ' contains invalid characters.';

        return '';
    }

    $collapsed = preg_replace('/\s+/u', ' ', trim($raw));
    $value     = is_string($collapsed) ? $collapsed : '';

    if ($value === '') {
        if ($required) {
            $errors[$key] = $label . ' is required.';
        }
    } elseif (mb_strlen($value) > $max) {
        $errors[$key] = $label . ' must not exceed ' . $max . ' characters.';
    } elseif (preg_match('/\p{C}/u', $value)) {
        $errors[$key] = $label . ' contains invalid characters.';
    }

    return $value;
}

/** ISBN-10 or ISBN-13 without hyphens/spaces (uppercase), or null if invalid. */
function normalize_isbn(string $raw): ?string
{
    $compact = strtoupper(str_replace([' ', '-'], '', trim($raw)));

    if (preg_match('/^\d{13}$/', $compact) === 1 || preg_match('/^\d{9}[\dX]$/', $compact) === 1) {
        return $compact;
    }

    return null;
}

/**
 * Validate the book form fields from $source.
 *
 * $existingIsbn is the stored ISBN when editing: an ISBN that is submitted
 * exactly as stored is kept even if it predates the format rule.
 *
 * @param array<int, string> $categories id => name
 * @return array{values: array<string, string>, data: array<string, mixed>, errors: array<string, string>}
 */
function validate_book_input(array $source, array $categories, ?string $existingIsbn): array
{
    $errors = [];

    $title     = clean_text_field(request_string($source, 'title'), 'title', 'Title', TITLE_MAX, true, $errors);
    $author    = clean_text_field(request_string($source, 'author'), 'author', 'Author', AUTHOR_MAX, true, $errors);
    $publisher = clean_text_field(request_string($source, 'publisher'), 'publisher', 'Publisher', PUBLISHER_MAX, false, $errors);
    $shelf     = clean_text_field(request_string($source, 'shelf_location'), 'shelf_location', 'Shelf location', SHELF_MAX, false, $errors);

    // --- ISBN (optional). Stored without hyphens/spaces so that the UNIQUE
    //     index treats "978-0-..." and "9780..." as the same ISBN.
    $rawIsbn     = trim(request_string($source, 'isbn'));
    $isbn        = null;
    $isbnDisplay = $rawIsbn;
    if ($rawIsbn !== '') {
        if ($existingIsbn !== null && $rawIsbn === $existingIsbn) {
            $isbn = $existingIsbn;
        } else {
            $normalized = normalize_isbn($rawIsbn);
            if ($normalized === null) {
                $errors['isbn'] = 'ISBN must be a valid ISBN-10 or ISBN-13 (hyphens and spaces are allowed).';
            } else {
                $isbn        = $normalized;
                $isbnDisplay = $normalized;
            }
        }
    }

    // --- Publication year (optional; the YEAR column only holds 1901-2155)
    $rawYear = trim(request_string($source, 'publication_year'));
    $year    = null;
    $maxYear = min(YEAR_MAX_DB, (int) date('Y') + 1);
    if ($rawYear !== '') {
        if (
            !ctype_digit($rawYear) || strlen($rawYear) !== 4
            || (int) $rawYear < YEAR_MIN || (int) $rawYear > $maxYear
        ) {
            $errors['publication_year'] = 'Publication year must be a four-digit year from ' . YEAR_MIN . ' to ' . $maxYear . '.';
        } else {
            $year = (int) $rawYear;
        }
    }

    // --- Category (optional; must be an existing category)
    $rawCategory = trim(request_string($source, 'category_id'));
    $categoryId  = null;
    if ($rawCategory !== '') {
        if (ctype_digit($rawCategory) && strlen($rawCategory) <= 10 && array_key_exists((int) $rawCategory, $categories)) {
            $categoryId = (int) $rawCategory;
        } else {
            $errors['category_id'] = 'Please choose a category from the list.';
        }
    }

    // --- Description (optional; newlines and tabs allowed)
    $rawDescription = request_string($source, 'description');
    $description    = '';
    if (!mb_check_encoding($rawDescription, 'UTF-8')) {
        $errors['description'] = 'Description contains invalid characters.';
    } else {
        $description = trim(str_replace(["\r\n", "\r"], "\n", $rawDescription));
        if (mb_strlen($description) > DESCRIPTION_MAX) {
            $errors['description'] = 'Description must not exceed ' . DESCRIPTION_MAX . ' characters.';
        } elseif (preg_match('/[^\P{C}\n\t]/u', $description)) {
            $errors['description'] = 'Description contains invalid characters.';
        }
    }

    // --- Total copies (required, whole number 0..COPIES_MAX)
    $rawTotal = trim(request_string($source, 'total_copies'));
    $total    = null;
    if ($rawTotal === '') {
        $errors['total_copies'] = 'Total copies is required.';
    } elseif (!ctype_digit($rawTotal) || strlen($rawTotal) > 5 || (int) $rawTotal > COPIES_MAX) {
        $errors['total_copies'] = 'Total copies must be a whole number from 0 to ' . COPIES_MAX . '.';
    } else {
        $total = (int) $rawTotal;
    }

    return [
        'values' => [
            'title'            => $title,
            'author'           => $author,
            'isbn'             => $isbnDisplay,
            'publisher'        => $publisher,
            'publication_year' => $rawYear,
            'category_id'      => $rawCategory,
            'description'      => $description,
            'shelf_location'   => $shelf,
            'total_copies'     => $rawTotal,
        ],
        'data' => [
            'title'            => $title,
            'author'           => $author,
            'isbn'             => $isbn,
            'publisher'        => $publisher === '' ? null : $publisher,
            'publication_year' => $year,
            'category_id'      => $categoryId,
            'description'      => $description === '' ? null : $description,
            'shelf_location'   => $shelf === '' ? null : $shelf,
            'total_copies'     => $total,
        ],
        'errors' => $errors,
    ];
}

/* ------------------------------------------------------------------
 * Database operations (all prepared statements)
 * ------------------------------------------------------------------ */

function find_book(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT id, title, author, isbn, publisher, publication_year, category_id,
                description, shelf_location, total_copies, available_copies, status
           FROM books
          WHERE id = :id'
    );
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/** Is the ISBN used by another book? (Same collation as the UNIQUE index.) */
function isbn_taken(PDO $pdo, string $isbn, ?int $excludeId): bool
{
    $sql = 'SELECT id FROM books WHERE isbn = :isbn';
    if ($excludeId !== null) {
        $sql .= ' AND id <> :id';
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->bindValue(':isbn', $isbn, PDO::PARAM_STR);
    if ($excludeId !== null) {
        $stmt->bindValue(':id', $excludeId, PDO::PARAM_INT);
    }
    $stmt->execute();

    return $stmt->fetchColumn() !== false;
}

/** COUNT(*) for a query that takes only :book_id. */
function count_for_book(PDO $pdo, string $sql, int $bookId): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':book_id', $bookId, PDO::PARAM_INT);
    $stmt->execute();

    return (int) $stmt->fetchColumn();
}

function bind_nullable(PDOStatement $stmt, string $name, mixed $value, int $type): void
{
    $stmt->bindValue($name, $value, $value === null ? PDO::PARAM_NULL : $type);
}

/** New books are always 'active' with available_copies = total_copies. */
function insert_book(PDO $pdo, array $d): void
{
    $stmt = $pdo->prepare(
        "INSERT INTO books
            (title, author, isbn, publisher, publication_year, category_id,
             description, shelf_location, total_copies, available_copies, status)
         VALUES
            (:title, :author, :isbn, :publisher, :publication_year, :category_id,
             :description, :shelf_location, :total_copies, :available_copies, 'active')"
    );
    $stmt->bindValue(':title', $d['title'], PDO::PARAM_STR);
    $stmt->bindValue(':author', $d['author'], PDO::PARAM_STR);
    bind_nullable($stmt, ':isbn', $d['isbn'], PDO::PARAM_STR);
    bind_nullable($stmt, ':publisher', $d['publisher'], PDO::PARAM_STR);
    bind_nullable($stmt, ':publication_year', $d['publication_year'], PDO::PARAM_INT);
    bind_nullable($stmt, ':category_id', $d['category_id'], PDO::PARAM_INT);
    bind_nullable($stmt, ':description', $d['description'], PDO::PARAM_STR);
    bind_nullable($stmt, ':shelf_location', $d['shelf_location'], PDO::PARAM_STR);
    $stmt->bindValue(':total_copies', $d['total_copies'], PDO::PARAM_INT);
    $stmt->bindValue(':available_copies', $d['total_copies'], PDO::PARAM_INT);
    $stmt->execute();
}

/**
 * Update a book's details inside a transaction (row locked with FOR UPDATE).
 *
 * available_copies is never written unless total_copies changes. When it
 * does, available_copies moves by the same amount, so the number of copies
 * out on loan (total - available) stays exactly what it was. The change is
 * refused if it would drop the total below the copies on loan.
 *
 * @return array{ok: bool, notfound: bool, errors: array<string, string>, message: string}
 */
function update_book(PDO $pdo, int $id, array $d): array
{
    $fail = static fn(array $errors, bool $notFound = false): array
    => ['ok' => false, 'notfound' => $notFound, 'errors' => $errors, 'message' => ''];

    $pdo->beginTransaction();

    $lock = $pdo->prepare('SELECT total_copies, available_copies FROM books WHERE id = :id FOR UPDATE');
    $lock->bindValue(':id', $id, PDO::PARAM_INT);
    $lock->execute();
    $current = $lock->fetch(PDO::FETCH_ASSOC);

    if ($current === false) {
        $pdo->rollBack();

        return $fail([], true);
    }

    $oldTotal     = (int) $current['total_copies'];
    $oldAvailable = (int) $current['available_copies'];
    $newTotal     = (int) $d['total_copies'];
    $onLoan       = max(0, $oldTotal - $oldAvailable);
    $totalChanged = ($newTotal !== $oldTotal);
    $newAvailable = $oldAvailable + ($newTotal - $oldTotal);

    if ($totalChanged) {
        $borrowed = count_for_book(
            $pdo,
            "SELECT COUNT(*) FROM borrowings WHERE book_id = :book_id AND status = 'borrowed'",
            $id
        );
        $minTotal = max($onLoan, $borrowed);

        if ($newTotal < $minTotal) {
            $pdo->rollBack();

            return $fail(['total_copies' =>
            'Total copies cannot be lower than the ' . count_label($minTotal, 'copy', 'copies') . ' currently on loan.']);
        }
        if ($newAvailable < 0 || $newAvailable > $newTotal) {
            $pdo->rollBack();

            return $fail(['total_copies' => 'Total copies conflicts with the current inventory. Please check the book\'s copy counts.']);
        }
    }

    if ($d['isbn'] !== null && isbn_taken($pdo, (string) $d['isbn'], $id)) {
        $pdo->rollBack();

        return $fail(['isbn' => MSG_ISBN_DUP]);
    }

    $sql = 'UPDATE books SET title = :title, author = :author, isbn = :isbn, publisher = :publisher,
                   publication_year = :publication_year, category_id = :category_id,
                   description = :description, shelf_location = :shelf_location,
                   total_copies = :total_copies';
    if ($totalChanged) {
        $sql .= ', available_copies = :available_copies';
    }
    $stmt = $pdo->prepare($sql . ' WHERE id = :id');

    $stmt->bindValue(':title', $d['title'], PDO::PARAM_STR);
    $stmt->bindValue(':author', $d['author'], PDO::PARAM_STR);
    bind_nullable($stmt, ':isbn', $d['isbn'], PDO::PARAM_STR);
    bind_nullable($stmt, ':publisher', $d['publisher'], PDO::PARAM_STR);
    bind_nullable($stmt, ':publication_year', $d['publication_year'], PDO::PARAM_INT);
    bind_nullable($stmt, ':category_id', $d['category_id'], PDO::PARAM_INT);
    bind_nullable($stmt, ':description', $d['description'], PDO::PARAM_STR);
    bind_nullable($stmt, ':shelf_location', $d['shelf_location'], PDO::PARAM_STR);
    $stmt->bindValue(':total_copies', $newTotal, PDO::PARAM_INT);
    if ($totalChanged) {
        $stmt->bindValue(':available_copies', $newAvailable, PDO::PARAM_INT);
    }
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();

    $pdo->commit();

    $message = 'Book updated.';
    if ($totalChanged) {
        $message .= " Total copies changed from $oldTotal to $newTotal; available copies adjusted from $oldAvailable to $newAvailable.";
    }

    return ['ok' => true, 'notfound' => false, 'errors' => [], 'message' => $message];
}

/**
 * Archive an active book (status -> 'archived'). Never deletes anything and
 * never reactivates: only an 'active' book can be archived.
 *
 * Refused while the book has copies on loan, pending borrow requests or
 * active reservations, so existing transaction records are not stranded.
 *
 * @return array{ok: bool, message: string}
 */
function archive_book(PDO $pdo, int $id): array
{
    $pdo->beginTransaction();

    $lock = $pdo->prepare('SELECT status FROM books WHERE id = :id FOR UPDATE');
    $lock->bindValue(':id', $id, PDO::PARAM_INT);
    $lock->execute();
    $status = $lock->fetchColumn();

    if ($status === false) {
        $pdo->rollBack();

        return ['ok' => false, 'message' => MSG_NOT_FOUND];
    }
    if ($status !== 'active') {
        $pdo->rollBack();

        return ['ok' => false, 'message' => 'This book is already archived.'];
    }

    $onLoan = count_for_book(
        $pdo,
        "SELECT COUNT(*) FROM borrowings WHERE book_id = :book_id AND status = 'borrowed'",
        $id
    );
    $pendingRequests = count_for_book(
        $pdo,
        "SELECT COUNT(*) FROM borrow_requests WHERE book_id = :book_id AND status = 'pending'",
        $id
    );
    $activeReservations = count_for_book(
        $pdo,
        "SELECT COUNT(*) FROM reservations WHERE book_id = :book_id AND status IN ('pending', 'ready')",
        $id
    );

    $blockers = [];
    if ($onLoan > 0) {
        $blockers[] = count_label($onLoan, 'copy is', 'copies are') . ' currently on loan';
    }
    if ($pendingRequests > 0) {
        $blockers[] = count_label($pendingRequests, 'pending borrow request', 'pending borrow requests');
    }
    if ($activeReservations > 0) {
        $blockers[] = count_label($activeReservations, 'active reservation', 'active reservations');
    }

    if ($blockers) {
        $pdo->rollBack();

        return ['ok' => false, 'message' =>
        'This book cannot be archived yet: ' . implode('; ', $blockers) . '. Resolve these first.'];
    }

    $stmt = $pdo->prepare("UPDATE books SET status = 'archived' WHERE id = :id AND status = 'active'");
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $pdo->commit();

    return ['ok' => true, 'message' => 'Book archived.'];
}

/**
 * Map a database exception to form errors. 1062 = duplicate key (the only
 * UNIQUE index on books besides the primary key is isbn); 1452 = the chosen
 * category no longer exists. Anything else is logged, not shown.
 *
 * @return array<string, string>
 */
function errors_from_exception(PDOException $ex, int $userId): array
{
    $driverCode = isset($ex->errorInfo[1]) ? (int) $ex->errorInfo[1] : 0;

    if ($driverCode === 1062) {
        return ['isbn' => MSG_ISBN_DUP];
    }
    if ($driverCode === 1452) {
        return ['category_id' => 'The selected category is no longer available.'];
    }

    error_log('Admin books save error (user ' . $userId . '): ' . $ex->getMessage());

    return ['form' => MSG_SAVE_FAIL];
}

/* ------------------------------------------------------------------
 * Request state
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();
$isPost    = ($_SERVER['REQUEST_METHOD'] === 'POST');
$source    = $isPost ? $_POST : $_GET;

// Success message left by a previous request (Post/Redirect/Get); shown once.
$flashSuccess = null;
if (isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success'])) {
    $flashSuccess = $_SESSION['flash_success'];
}
unset($_SESSION['flash_success']);

$categories    = []; // id => name
$totalBooks    = 0;
$filteredCount = 0;
$totalPages    = 1;
$rows          = [];
$loadError     = false;

$search = trim(request_string($source, 'q'));
if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}
$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$statusFilter = request_string($source, 'status');
if (!array_key_exists($statusFilter, STATUS_OPTIONS)) {
    $statusFilter = '';
}

$pageInput = $source['page'] ?? '1';

$requestedPage = is_string($pageInput)
    ? filter_var($pageInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ])
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$categoryFilter = '';

try {
    $catStmt = $pdo->prepare('SELECT id, name FROM categories ORDER BY name ASC, id ASC');
    $catStmt->execute();
    foreach ($catStmt->fetchAll(PDO::FETCH_ASSOC) as $cat) {
        $categories[(int) $cat['id']] = (string) $cat['name'];
    }

    // Category filter: "none", or the id of a category that actually exists.
    $rawCategory = request_string($source, 'category');
    if ($rawCategory === CATEGORY_NONE) {
        $categoryFilter = CATEGORY_NONE;
    } elseif (
        ctype_digit($rawCategory) && strlen($rawCategory) <= 10
        && array_key_exists((int) $rawCategory, $categories)
    ) {
        $categoryFilter = (string) (int) $rawCategory;
    }
} catch (Throwable $ex) {
    error_log('Admin books categories error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $loadError = true;
}

$filters = ['q' => $search, 'category' => $categoryFilter, 'status' => $statusFilter];

/* ------------------------------------------------------------------
 * Add / edit / archive state
 * ------------------------------------------------------------------ */

$emptyForm  = [
    'title' => '',
    'author' => '',
    'isbn' => '',
    'publisher' => '',
    'publication_year' => '',
    'category_id' => '',
    'description' => '',
    'shelf_location' => '',
    'total_copies' => '1',
];
$formValues = $emptyForm;
$formErrors = [];     // field keys plus 'form'
$formOpen   = false;  // keep the "Add book" panel open (errors)
$notice     = null;   // page-level error message
$editId     = null;   // set when the form is in edit mode
$editBook   = null;   // the stored row being edited (for the inventory note)

if (!$loadError && $isPost) {
    $action = post_string('action');

    if (!in_array($action, ['create', 'update', 'archive'], true)) {
        http_response_code(400);
        $notice = 'Invalid request.';
    } else {
        $postedId = ($action === 'create') ? null : parse_id(post_string('id'));

        if ($action !== 'archive') {
            // Parsed first so typed values survive an error. The ISBN rule for
            // unchanged legacy values is applied again below once the stored
            // book is known.
            $input      = validate_book_input($_POST, $categories, null);
            $formValues = $input['values'];
            $formErrors = $input['errors'];
            $editId     = ($action === 'update') ? $postedId : null;
        }

        if (!hash_equals($csrfToken, post_string('csrf_token'))) {
            http_response_code(403);
            if ($action === 'archive') {
                $notice = MSG_CSRF;
            } else {
                $formErrors = ['form' => MSG_CSRF];
                $formOpen   = true;
            }
        } elseif ($action !== 'create' && $postedId === null) {
            $notice     = MSG_NOT_FOUND;
            $editId     = null;
            $formErrors = [];
            $formValues = $emptyForm;
        } else {
            try {
                if ($action === 'create') {
                    $formOpen = true;
                    if (!$formErrors) {
                        $data = $input['data'];
                        if ($data['isbn'] !== null && isbn_taken($pdo, (string) $data['isbn'], null)) {
                            $formErrors['isbn'] = MSG_ISBN_DUP;
                        } else {
                            insert_book($pdo, $data);
                            $_SESSION['flash_success'] = 'Book added.';
                            header('Location: books.php');
                            exit;
                        }
                    }
                } elseif ($action === 'update') {
                    $existing = find_book($pdo, (int) $postedId);
                    if ($existing === null) {
                        $notice     = MSG_NOT_FOUND;
                        $editId     = null;
                        $formErrors = [];
                        $formValues = $emptyForm;
                    } else {
                        $input      = validate_book_input($_POST, $categories, $existing['isbn'] === null ? null : (string) $existing['isbn']);
                        $formValues = $input['values'];
                        $formErrors = $input['errors'];

                        if (!$formErrors) {
                            $result = update_book($pdo, (int) $postedId, $input['data']);
                            if ($result['ok']) {
                                $_SESSION['flash_success'] = $result['message'];
                                header('Location: ' . books_url($filters, $page));
                                exit;
                            }
                            if ($result['notfound']) {
                                $notice     = MSG_NOT_FOUND;
                                $editId     = null;
                                $formErrors = [];
                                $formValues = $emptyForm;
                            } else {
                                $formErrors = $result['errors'];
                            }
                        }
                    }
                } else { // archive
                    $result = archive_book($pdo, (int) $postedId);
                    if ($result['ok']) {
                        $_SESSION['flash_success'] = $result['message'];
                        header('Location: ' . books_url($filters, $page));
                        exit;
                    }
                    $notice = $result['message'];
                }
            } catch (PDOException $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $mapped = errors_from_exception($ex, (int) $user['id']);
                if ($action === 'archive') {
                    $notice = MSG_SAVE_FAIL;
                } else {
                    $formErrors = $mapped;
                    $formOpen   = ($action === 'create');
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Admin books write error (user ' . $user['id'] . '): ' . $ex->getMessage());
                if ($action === 'archive') {
                    $notice = MSG_SAVE_FAIL;
                } else {
                    $formErrors = ['form' => MSG_SAVE_FAIL];
                    $formOpen   = ($action === 'create');
                }
            }
        }
    }
} elseif (!$loadError && isset($_GET['edit'])) {
    // GET ?edit=ID: open the edit form for an existing book.
    $requestedId = is_string($_GET['edit']) ? parse_id($_GET['edit']) : null;

    if ($requestedId === null) {
        $notice = MSG_NOT_FOUND;
    } else {
        try {
            $book = find_book($pdo, $requestedId);
            if ($book === null) {
                $notice = MSG_NOT_FOUND;
            } else {
                $editId     = (int) $book['id'];
                $editBook   = $book;
                $formValues = [
                    'title'            => (string) $book['title'],
                    'author'           => (string) $book['author'],
                    'isbn'             => (string) ($book['isbn'] ?? ''),
                    'publisher'        => (string) ($book['publisher'] ?? ''),
                    'publication_year' => (string) ($book['publication_year'] ?? ''),
                    'category_id'      => (string) ($book['category_id'] ?? ''),
                    'description'      => (string) ($book['description'] ?? ''),
                    'shelf_location'   => (string) ($book['shelf_location'] ?? ''),
                    'total_copies'     => (string) $book['total_copies'],
                ];
            }
        } catch (Throwable $ex) {
            error_log('Admin books edit load error (user ' . $user['id'] . '): ' . $ex->getMessage());
            $loadError = true;
        }
    }
}

// Edit mode after a failed update: load the stored row for the inventory note.
if (!$loadError && $editId !== null && $editBook === null) {
    try {
        $editBook = find_book($pdo, $editId);
        if ($editBook === null) {
            $editId     = null;
            $notice     = MSG_NOT_FOUND;
            $formErrors = [];
            $formValues = $emptyForm;
        }
    } catch (Throwable $ex) {
        error_log('Admin books edit load error (user ' . $user['id'] . '): ' . $ex->getMessage());
        $loadError = true;
    }
}

/* ------------------------------------------------------------------
 * Load the list (unchanged behaviour: search, filters, pagination)
 * ------------------------------------------------------------------ */

if (!$loadError) {
    try {
        // Total number of book records (unfiltered).
        $totalBooks = (int) $pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();

        // Build the WHERE clause. Only fixed SQL fragments are added here;
        // every value is bound as a parameter.
        $conditions = [];
        $params     = [];

        if ($search !== '') {
            // Escape LIKE wildcards so "%" and "_" are searched literally.
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

            $conditions[] = "(b.title LIKE :q_title ESCAPE '!'
                              OR b.author LIKE :q_author ESCAPE '!'
                              OR b.isbn LIKE :q_isbn ESCAPE '!')";
            $params[':q_title']  = $like;
            $params[':q_author'] = $like;
            $params[':q_isbn']   = $like;
        }
        if ($categoryFilter === CATEGORY_NONE) {
            $conditions[] = 'b.category_id IS NULL';
        } elseif ($categoryFilter !== '') {
            $conditions[]           = 'b.category_id = :category_id';
            $params[':category_id'] = (int) $categoryFilter;
        }
        if ($statusFilter !== '') {
            $conditions[]      = 'b.status = :status';
            $params[':status'] = $statusFilter;
        }

        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

        // Number of books matching the filters.
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM books b $where");
        foreach ($params as $name => $value) {
            $countStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $countStmt->execute();
        $filteredCount = (int) $countStmt->fetchColumn();

        $totalPages = max(1, (int) ceil($filteredCount / BOOKS_PER_PAGE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * BOOKS_PER_PAGE;

        // One page of results. LEFT JOIN keeps books whose category_id is NULL.
        $listStmt = $pdo->prepare(
            "SELECT b.id, b.title, b.isbn, b.author, b.publisher, b.publication_year,
                    b.shelf_location, b.total_copies, b.available_copies,
                    b.status, b.created_at, c.name AS category_name
               FROM books b
               LEFT JOIN categories c ON c.id = b.category_id
               $where
              ORDER BY b.title ASC, b.id ASC
              LIMIT :limit OFFSET :offset"
        );
        foreach ($params as $name => $value) {
            $listStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $listStmt->bindValue(':limit', BOOKS_PER_PAGE, PDO::PARAM_INT);
        $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $listStmt->execute();
        $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        error_log('Admin books list error (user ' . $user['id'] . '): ' . $ex->getMessage());
        $loadError = true;
    }
}

$hasFilters = ($search !== '' || $categoryFilter !== '' || $statusFilter !== '');

// Range text such as "Showing 11–20 of 34".
$firstShown = $filteredCount > 0 ? (($page - 1) * BOOKS_PER_PAGE) + 1 : 0;
$lastShown  = $firstShown > 0 ? $firstShown + count($rows) - 1 : 0;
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
            --header: #14304f;
            --border: #c9d1dc;
            --error: #b42318;
            --error-bg: #fdecea;
            --success: #1a6b3a;
            --success-bg: #e8f5ec;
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
            background: var(--header);
            color: #fff;
        }

        .bar {
            max-width: 1200px;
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

        .badge-admin {
            margin-left: 8px;
            padding: 2px 8px;
            font-size: 0.75rem;
            font-weight: 600;
            border: 1px solid rgba(255, 255, 255, 0.6);
            border-radius: 4px;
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
            color: #fff;
            background: transparent;
            border: 1px solid #fff;
            border-radius: 6px;
            cursor: pointer;
        }

        .logout:hover {
            background: #fff;
            color: var(--header);
        }

        main {
            max-width: 1200px;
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
            margin: 0 0 12px;
            font-size: 1.1rem;
        }

        .counts {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .counts strong {
            color: var(--text);
        }

        .alert {
            margin-bottom: 20px;
            padding: 10px 12px;
            border: 1px solid;
            border-radius: 6px;
            font-size: 0.95rem;
        }

        .alert-error {
            border-color: var(--error);
            background: var(--error-bg);
            color: var(--error);
        }

        .alert-success {
            border-color: var(--success);
            background: var(--success-bg);
            color: var(--success);
        }

        .panel {
            margin-bottom: 20px;
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        details.panel>summary {
            cursor: pointer;
            font-weight: 600;
            font-size: 1.05rem;
        }

        details.panel[open]>summary {
            margin-bottom: 14px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 12px 16px;
        }

        .span2 {
            grid-column: 1 / -1;
        }

        .field label {
            display: block;
            margin-bottom: 4px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .hint {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--muted);
        }

        .field-error {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--error);
        }

        .field input[type="text"],
        .field input[type="number"],
        .field select,
        .field textarea {
            width: 100%;
            padding: 9px 10px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        .field textarea {
            resize: vertical;
            min-height: 80px;
        }

        .field input:focus,
        .field select:focus,
        .field textarea:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
        }

        [aria-invalid="true"] {
            border-color: var(--error) !important;
        }

        .form-actions {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-top: 16px;
            flex-wrap: wrap;
        }

        .filters {
            display: grid;
            grid-template-columns: 2fr 1.4fr 1fr auto;
            gap: 12px;
            align-items: end;
            margin-bottom: 20px;
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .filters label {
            display: block;
            margin-bottom: 4px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .filters input,
        .filters select {
            width: 100%;
            padding: 9px 10px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        .filters input:focus,
        .filters select:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
        }

        .actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .btn {
            padding: 9px 16px;
            font: inherit;
            font-weight: 600;
            color: #fff;
            background: var(--primary);
            border: 0;
            border-radius: 6px;
            cursor: pointer;
        }

        .btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .btn-small {
            padding: 4px 10px;
            font: inherit;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--error);
            background: #fff;
            border: 1px solid var(--error);
            border-radius: 6px;
            cursor: pointer;
        }

        .btn-small:hover {
            background: var(--error);
            color: #fff;
        }

        .clear,
        .link {
            color: var(--primary);
            font-size: 0.95rem;
            white-space: nowrap;
        }

        .row-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }

        .row-actions form {
            margin: 0;
        }

        .table-wrap {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 10px 12px;
            text-align: left;
            font-size: 0.9rem;
            vertical-align: top;
        }

        thead th {
            background: #eaeff5;
            font-size: 0.8rem;
            color: var(--muted);
            white-space: nowrap;
        }

        tbody tr+tr td {
            border-top: 1px solid var(--border);
        }

        tr.editing td {
            background: #eef4fb;
        }

        td.title {
            min-width: 180px;
            font-weight: 600;
            word-break: break-word;
        }

        td.num {
            text-align: right;
        }

        th.num {
            text-align: right;
        }

        .tag {
            display: inline-block;
            padding: 1px 8px;
            font-size: 0.8rem;
            font-weight: 600;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: #f3f5f8;
        }

        .tag.active {
            border-color: #1a6b3a;
            color: #1a6b3a;
            background: #e8f5ec;
        }

        .tag.archived {
            border-color: var(--muted);
            color: var(--muted);
        }

        .none {
            color: var(--muted);
            font-style: italic;
        }

        .empty {
            padding: 32px 16px;
            text-align: center;
            color: var(--muted);
        }

        .empty strong {
            display: block;
            margin-bottom: 4px;
            color: var(--text);
        }

        .pager {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 16px;
        }

        .pager .range {
            color: var(--muted);
            font-size: 0.9rem;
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
            background: var(--primary);
            border-color: var(--primary);
            color: #fff;
            font-weight: 600;
        }

        .pages .disabled {
            color: var(--muted);
            background: transparent;
        }

        @media (max-width: 800px) {
            .filters {
                grid-template-columns: 1fr 1fr;
            }

            .filters .search {
                grid-column: 1 / -1;
            }

            .actions {
                grid-column: 1 / -1;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 900px) {
            .table-wrap {
                overflow: hidden;
            }

            thead {
                position: absolute;
                left: -9999px;
            }

            table,
            tbody,
            tr,
            td {
                display: block;
                width: 100%;
            }

            tbody tr {
                padding: 10px 14px;
            }

            tbody tr+tr {
                border-top: 1px solid var(--border);
            }

            tbody tr+tr td {
                border-top: 0;
            }

            td {
                padding: 3px 0;
            }

            td.num {
                text-align: left;
            }

            td::before {
                content: attr(data-label) ": ";
                font-weight: 600;
                color: var(--muted);
            }

            td.cell-actions::before {
                content: none;
            }
        }
    </style>
</head>

<body>
    <header>
        <div class="bar">
            <span class="brand">Library Management System<span class="badge-admin">Administration</span></span>
            <div class="who">
                <span><?= e($user['full_name']) ?> (Administrator)</span>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <a class="back" href="dashboard.php">&larr; Back to Dashboard</a>
        <h1>Book Management</h1>

        <?php if ($flashSuccess !== null): ?>
            <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
        <?php endif; ?>

        <?php if ($notice !== null): ?>
            <div class="alert alert-error" role="alert"><?= e($notice) ?></div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="alert alert-error" role="alert">
                We could not load the book list right now. Please try again later.
            </div>
        <?php else: ?>
            <p class="counts">
                Total books: <strong><?= e((string) $totalBooks) ?></strong>
                &middot;
                Matching: <strong><?= e((string) $filteredCount) ?></strong>
            </p>

            <?php if ($editId === null): ?>
                <details class="panel" id="book-form" <?= $formOpen ? ' open' : '' ?>>
                    <summary>Add book</summary>
                <?php else: ?>
                    <section class="panel" id="book-form">
                        <h2>Edit book</h2>
                    <?php endif; ?>

                    <?php if (isset($formErrors['form'])): ?>
                        <div class="alert alert-error" role="alert"><?= e($formErrors['form']) ?></div>
                    <?php endif; ?>

                    <form method="post" action="books.php" id="book-edit-form" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="action" value="<?= $editId !== null ? 'update' : 'create' ?>">
                        <?php if ($editId !== null): ?>
                            <input type="hidden" name="id" value="<?= e((string) $editId) ?>">
                        <?php endif; ?>
                        <?= context_fields($filters, $page) ?>

                        <div class="form-grid">
                            <div class="field span2">
                                <label for="title">Title</label>
                                <input type="text" id="title" name="title" value="<?= e($formValues['title']) ?>"
                                    maxlength="<?= TITLE_MAX ?>" required
                                    <?= isset($formErrors['title']) ? 'aria-invalid="true" aria-describedby="title_error"' : '' ?>>
                                <?php if (isset($formErrors['title'])): ?><p class="field-error" id="title_error"><?= e($formErrors['title']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="author">Author</label>
                                <input type="text" id="author" name="author" value="<?= e($formValues['author']) ?>"
                                    maxlength="<?= AUTHOR_MAX ?>" required
                                    <?= isset($formErrors['author']) ? 'aria-invalid="true" aria-describedby="author_error"' : '' ?>>
                                <?php if (isset($formErrors['author'])): ?><p class="field-error" id="author_error"><?= e($formErrors['author']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="isbn">ISBN (optional)</label>
                                <input type="text" id="isbn" name="isbn" value="<?= e($formValues['isbn']) ?>"
                                    maxlength="<?= ISBN_MAX + 6 ?>" autocomplete="off"
                                    <?= isset($formErrors['isbn']) ? 'aria-invalid="true" aria-describedby="isbn_error"' : '' ?>>
                                <?php if (isset($formErrors['isbn'])): ?>
                                    <p class="field-error" id="isbn_error"><?= e($formErrors['isbn']) ?></p>
                                <?php else: ?>
                                    <p class="hint">ISBN-10 or ISBN-13. Hyphens are removed when saved.</p>
                                <?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="publisher">Publisher (optional)</label>
                                <input type="text" id="publisher" name="publisher" value="<?= e($formValues['publisher']) ?>"
                                    maxlength="<?= PUBLISHER_MAX ?>"
                                    <?= isset($formErrors['publisher']) ? 'aria-invalid="true" aria-describedby="publisher_error"' : '' ?>>
                                <?php if (isset($formErrors['publisher'])): ?><p class="field-error" id="publisher_error"><?= e($formErrors['publisher']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="publication_year">Publication year (optional)</label>
                                <input type="number" id="publication_year" name="publication_year" value="<?= e($formValues['publication_year']) ?>"
                                    min="<?= YEAR_MIN ?>" max="<?= min(YEAR_MAX_DB, (int) date('Y') + 1) ?>"
                                    <?= isset($formErrors['publication_year']) ? 'aria-invalid="true" aria-describedby="publication_year_error"' : '' ?>>
                                <?php if (isset($formErrors['publication_year'])): ?><p class="field-error" id="publication_year_error"><?= e($formErrors['publication_year']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="category_id">Category (optional)</label>
                                <select id="category_id" name="category_id"
                                    <?= isset($formErrors['category_id']) ? 'aria-invalid="true" aria-describedby="category_id_error"' : '' ?>>
                                    <option value="">Uncategorized</option>
                                    <?php foreach ($categories as $catId => $catName): ?>
                                        <option value="<?= e((string) $catId) ?>" <?= $formValues['category_id'] === (string) $catId ? ' selected' : '' ?>><?= e($catName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (isset($formErrors['category_id'])): ?><p class="field-error" id="category_id_error"><?= e($formErrors['category_id']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="shelf_location">Shelf location (optional)</label>
                                <input type="text" id="shelf_location" name="shelf_location" value="<?= e($formValues['shelf_location']) ?>"
                                    maxlength="<?= SHELF_MAX ?>"
                                    <?= isset($formErrors['shelf_location']) ? 'aria-invalid="true" aria-describedby="shelf_location_error"' : '' ?>>
                                <?php if (isset($formErrors['shelf_location'])): ?><p class="field-error" id="shelf_location_error"><?= e($formErrors['shelf_location']) ?></p><?php endif; ?>
                            </div>

                            <div class="field">
                                <label for="total_copies">Total copies</label>
                                <input type="number" id="total_copies" name="total_copies" value="<?= e($formValues['total_copies']) ?>"
                                    min="0" max="<?= COPIES_MAX ?>" required
                                    <?= isset($formErrors['total_copies']) ? 'aria-invalid="true" aria-describedby="total_copies_error"' : '' ?>>
                                <?php if (isset($formErrors['total_copies'])): ?>
                                    <p class="field-error" id="total_copies_error"><?= e($formErrors['total_copies']) ?></p>
                                <?php elseif ($editBook !== null): ?>
                                    <?php $onLoanNow = max(0, (int) $editBook['total_copies'] - (int) $editBook['available_copies']); ?>
                                    <p class="hint">
                                        Currently <?= e((string) (int) $editBook['available_copies']) ?> of
                                        <?= e((string) (int) $editBook['total_copies']) ?> copies are available
                                        (<?= e((string) $onLoanNow) ?> on loan). Changing the total changes available copies
                                        by the same amount, and it cannot go below the copies on loan.
                                    </p>
                                <?php else: ?>
                                    <p class="hint">Available copies start equal to the total. New books are active.</p>
                                <?php endif; ?>
                            </div>

                            <div class="field span2">
                                <label for="description">Description (optional)</label>
                                <textarea id="description" name="description" rows="3"
                                    maxlength="<?= DESCRIPTION_MAX ?>"
                                    <?= isset($formErrors['description']) ? 'aria-invalid="true" aria-describedby="description_error"' : '' ?>><?= e($formValues['description']) ?></textarea>
                                <?php if (isset($formErrors['description'])): ?><p class="field-error" id="description_error"><?= e($formErrors['description']) ?></p><?php endif; ?>
                            </div>
                        </div>

                        <div class="form-actions">
                            <button type="submit" class="btn" id="save-btn"><?= $editId !== null ? 'Save changes' : 'Add book' ?></button>
                            <?php if ($editId !== null): ?>
                                <a class="link" href="<?= e(books_url($filters, $page)) ?>">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>

                    <?php if ($editId === null): ?>
                </details>
            <?php else: ?>
                </section>
            <?php endif; ?>

            <form class="filters" method="get" action="books.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input type="search" id="q" name="q" value="<?= e($search) ?>"
                        maxlength="<?= SEARCH_MAX_CHARS ?>"
                        placeholder="Title, author or ISBN">
                </div>
                <div>
                    <label for="category">Category</label>
                    <select id="category" name="category">
                        <option value="">All</option>
                        <option value="<?= e(CATEGORY_NONE) ?>" <?= $categoryFilter === CATEGORY_NONE ? ' selected' : '' ?>>Uncategorized</option>
                        <?php foreach ($categories as $catId => $catName): ?>
                            <option value="<?= e((string) $catId) ?>" <?= $categoryFilter === (string) $catId ? ' selected' : '' ?>><?= e($catName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All</option>
                        <?php foreach (STATUS_OPTIONS as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $statusFilter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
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
                            Try different keywords or <a href="books.php">clear the filters</a>.
                        <?php else: ?>
                            <strong>No books have been added yet.</strong>
                            Use "Add book" above to add the first one.
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>ISBN</th>
                                <th>Author</th>
                                <th>Category</th>
                                <th>Publisher</th>
                                <th>Year</th>
                                <th>Shelf</th>
                                <th class="num">Total</th>
                                <th class="num">Available</th>
                                <th>Status</th>
                                <th>Date added</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr<?= $editId !== null && (int) $row['id'] === $editId ? ' class="editing"' : '' ?>>
                                    <td data-label="Title" class="title"><?= e((string) $row['title']) ?></td>
                                    <td data-label="ISBN"><?= cell($row['isbn']) ?></td>
                                    <td data-label="Author"><?= e((string) $row['author']) ?></td>
                                    <td data-label="Category"><?php if ($row['category_name'] !== null): ?><?= e((string) $row['category_name']) ?><?php else: ?><span class="none">Uncategorized</span><?php endif; ?></td>
                                    <td data-label="Publisher"><?= cell($row['publisher']) ?></td>
                                    <td data-label="Year"><?= cell($row['publication_year']) ?></td>
                                    <td data-label="Shelf"><?= cell($row['shelf_location']) ?></td>
                                    <td data-label="Total copies" class="num"><?= e((string) $row['total_copies']) ?></td>
                                    <td data-label="Available" class="num"><?= e((string) $row['available_copies']) ?></td>
                                    <td data-label="Status"><span class="tag <?= e((string) $row['status']) ?>"><?= e(ucfirst((string) $row['status'])) ?></span></td>
                                    <td data-label="Date added"><?= e(format_date($row['created_at'] === null ? null : (string) $row['created_at'])) ?></td>
                                    <td class="cell-actions">
                                        <div class="row-actions">
                                            <a class="link" href="<?= e(books_url($filters, $page, (int) $row['id'])) ?>#book-form">Edit</a>
                                            <?php if ($row['status'] === 'active'): ?>
                                                <form method="post" action="books.php" class="archive-form">
                                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                    <input type="hidden" name="action" value="archive">
                                                    <input type="hidden" name="id" value="<?= e((string) (int) $row['id']) ?>">
                                                    <?= context_fields($filters, $page) ?>
                                                    <button type="submit" class="btn-small">Archive</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    </tr>
                                <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="pager">
                    <span class="range">Showing <?= e((string) $firstShown) ?>&ndash;<?= e((string) $lastShown) ?> of <?= e((string) $filteredCount) ?></span>

                    <?php if ($totalPages > 1): ?>
                        <nav class="pages" aria-label="Pagination">
                            <?php if ($page > 1): ?>
                                <a href="<?= e(books_url($filters, $page - 1)) ?>" rel="prev">Previous</a>
                            <?php else: ?>
                                <span class="disabled">Previous</span>
                            <?php endif; ?>

                            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                                <?php if ($p === $page): ?>
                                    <span class="current" aria-current="page"><?= e((string) $p) ?></span>
                                <?php else: ?>
                                    <a href="<?= e(books_url($filters, $p)) ?>"><?= e((string) $p) ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(books_url($filters, $page + 1)) ?>" rel="next">Next</a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <script>
        // Convenience only: the server enforces POST, CSRF and the archive rules.
        var saveForm = document.getElementById('book-edit-form');
        if (saveForm) {
            saveForm.addEventListener('submit', function() {
                document.getElementById('save-btn').disabled = true;
            });
        }
        document.querySelectorAll('form.archive-form').forEach(function(form) {
            form.addEventListener('submit', function(event) {
                if (!window.confirm('Archive this book? This page has no option to reactivate it.')) {
                    event.preventDefault();
                }
            });
        });
    </script>
</body>

</html>