<?php

declare(strict_types=1);

/**
 * Student borrow requests: the signed-in student's OWN requests, with status
 * filter, search by title/author, pagination, and cancellation of pending
 * requests.
 *
 * Cancelling uses POST with the session CSRF token (auth_csrf_token(),
 * compared with hash_equals()) and Post/Redirect/Get. A request can only be
 * cancelled by its owner and only while it is still 'pending'.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

// Only active users whose role (read from the database) is 'student'.
$user      = require_role('student');
$studentId = $user['id'];

const REQUESTS_PER_PAGE = 10;
const SEARCH_MAX_CHARS  = 100;

// borrow_requests.status values (ENUM) and how they are shown.
const STATUS_LABELS = [
    'pending'   => 'Pending review',
    'approved'  => 'Approved',
    'rejected'  => 'Rejected',
    'cancelled' => 'Cancelled',
];

const MSG_NOT_FOUND = 'That request could not be found.';
const MSG_CSRF      = 'Your form session is invalid or has expired. Please try again.';
const MSG_BUSY      = 'The library system is busy right now. Please try again.';
const MSG_FAIL      = 'We could not cancel the request. Please try again later.';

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

/** A positive borrow_requests.id (INT UNSIGNED) from text, or null. */
function parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }
    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

/** URL of this page for the given filters and page number. */
function requests_url(array $filters, int $page = 1): string
{
    $params = array_filter($filters, static fn(string $v): bool => $v !== '');
    if ($page > 1) {
        $params['page'] = $page;
    }
    $query = http_build_query($params);

    return 'requests.php' . ($query !== '' ? '?' . $query : '');
}

/** Hidden inputs that carry the current search / filter / page through a POST. */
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

function format_datetime(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value))->format('M j, Y g:i A');
    } catch (Throwable $ex) {
        return '—';
    }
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

/**
 * Cancel one of the student's own pending requests, in a transaction.
 *
 * The row is looked up by id AND borrower_id, so another student's request
 * looks exactly like a missing one. It is locked FOR UPDATE, so it cannot be
 * cancelled and approved/rejected at the same moment, and the final UPDATE
 * only matches rows that are still 'pending'.
 *
 * @return array{ok: bool, message: string}
 */
function cancel_request(PDO $pdo, int $studentId, int $requestId): array
{
    $pdo->beginTransaction();

    $lock = $pdo->prepare(
        'SELECT status FROM borrow_requests WHERE id = :id AND borrower_id = :student_id FOR UPDATE'
    );
    $lock->bindValue(':id', $requestId, PDO::PARAM_INT);
    $lock->bindValue(':student_id', $studentId, PDO::PARAM_INT);
    $lock->execute();
    $status = $lock->fetchColumn();

    if ($status === false) {
        $pdo->rollBack();

        return ['ok' => false, 'message' => MSG_NOT_FOUND];
    }
    if ($status !== 'pending') {
        $pdo->rollBack();
        $label = STATUS_LABELS[(string) $status] ?? 'not pending';

        return ['ok' => false, 'message' => 'Only pending requests can be cancelled. This request is ' . strtolower($label) . '.'];
    }

    $update = $pdo->prepare(
        "UPDATE borrow_requests SET status = 'cancelled'
          WHERE id = :id AND borrower_id = :student_id AND status = 'pending'"
    );
    $update->bindValue(':id', $requestId, PDO::PARAM_INT);
    $update->bindValue(':student_id', $studentId, PDO::PARAM_INT);
    $update->execute();

    if ($update->rowCount() !== 1) {
        $pdo->rollBack();

        return ['ok' => false, 'message' => 'The request could not be cancelled. Please refresh and try again.'];
    }

    $pdo->commit();

    return ['ok' => true, 'message' => 'Your request was cancelled.'];
}

/* ------------------------------------------------------------------
 * Request state
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();
$isPost    = ($_SERVER['REQUEST_METHOD'] === 'POST');
$source    = $isPost ? $_POST : $_GET;

// Messages left by the previous request (Post/Redirect/Get); shown once.
$flashSuccess = null;
$flashError   = null;
if (isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success'])) {
    $flashSuccess = $_SESSION['flash_success'];
}
if (isset($_SESSION['flash_error']) && is_string($_SESSION['flash_error'])) {
    $flashError = $_SESSION['flash_error'];
}
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

$notice = null; // immediate error (CSRF / bad request); no redirect

$search = trim(request_string($source, 'q'));
if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}
$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$statusFilter = request_string($source, 'status');
if (!array_key_exists($statusFilter, STATUS_LABELS)) {
    $statusFilter = '';
}

$pageInput = $source['page'] ?? '1';

$requestedPage = is_string($pageInput)
    ? filter_var($pageInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ])
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$filters = ['q' => $search, 'status' => $statusFilter];

/* ------------------------------------------------------------------
 * POST: cancel a pending request
 * ------------------------------------------------------------------ */

if ($isPost) {
    if (request_string($_POST, 'action') !== 'cancel') {
        http_response_code(400);
        $notice = 'Invalid request.';
    } elseif (!hash_equals($csrfToken, request_string($_POST, 'csrf_token'))) {
        http_response_code(403);
        $notice = MSG_CSRF;
    } else {
        $requestId = parse_id(request_string($_POST, 'request_id'));

        if ($requestId === null) {
            $_SESSION['flash_error'] = MSG_NOT_FOUND;
        } else {
            try {
                $result = cancel_request($pdo, $studentId, $requestId);
                $_SESSION[$result['ok'] ? 'flash_success' : 'flash_error'] = $result['message'];
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // 1213 = deadlock, 1205 = lock wait timeout: safe to retry.
                $driverCode = ($ex instanceof PDOException && isset($ex->errorInfo[1])) ? (int) $ex->errorInfo[1] : 0;
                $_SESSION['flash_error'] = ($driverCode === 1213 || $driverCode === 1205) ? MSG_BUSY : MSG_FAIL;
                error_log('Student cancel request error (user ' . $studentId . '): ' . $ex->getMessage());
            }
        }

        // Post/Redirect/Get: back to the same search / filter / page.
        header('Location: ' . requests_url($filters, $page));
        exit;
    }
}

/* ------------------------------------------------------------------
 * Load the list (own requests only)
 * ------------------------------------------------------------------ */

$totalRequests = 0;
$filteredCount = 0;
$totalPages    = 1;
$rows          = [];
$loadError     = false;

try {
    // All of this student's requests (unfiltered).
    $totalStmt = $pdo->prepare('SELECT COUNT(*) FROM borrow_requests WHERE borrower_id = :student_id');
    $totalStmt->bindValue(':student_id', $studentId, PDO::PARAM_INT);
    $totalStmt->execute();
    $totalRequests = (int) $totalStmt->fetchColumn();

    // Every query is limited to the signed-in student. Only fixed SQL
    // fragments are added; every value is bound as a parameter.
    $conditions = ['r.borrower_id = :student_id'];
    $params     = [':student_id' => $studentId];

    if ($search !== '') {
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

        $conditions[] = "(b.title LIKE :q_title ESCAPE '!' OR b.author LIKE :q_author ESCAPE '!')";
        $params[':q_title']  = $like;
        $params[':q_author'] = $like;
    }
    if ($statusFilter !== '') {
        $conditions[]      = 'r.status = :status';
        $params[':status'] = $statusFilter;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM borrow_requests r JOIN books b ON b.id = r.book_id $where"
    );
    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $filteredCount = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredCount / REQUESTS_PER_PAGE));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * REQUESTS_PER_PAGE;

    // The LEFT JOIN on borrowings shows whether an approved request has been
    // issued yet (borrowings.request_id is unique, so at most one row each).
    $listStmt = $pdo->prepare(
        "SELECT r.id, r.status, r.requested_at, r.reviewed_at, r.remarks,
                b.title, b.author,
                w.id AS borrowing_id, w.due_at, w.status AS borrowing_status
           FROM borrow_requests r
           JOIN books b ON b.id = r.book_id
           LEFT JOIN borrowings w ON w.request_id = r.id
           $where
          ORDER BY r.requested_at DESC, r.id DESC
          LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', REQUESTS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('Student requests list error (user ' . $studentId . '): ' . $ex->getMessage());
    $loadError = true;
}

$hasFilters = ($search !== '' || $statusFilter !== '');

// Range text such as "Showing 11–20 of 34".
$firstShown = $filteredCount > 0 ? (($page - 1) * REQUESTS_PER_PAGE) + 1 : 0;
$lastShown  = $firstShown > 0 ? $firstShown + count($rows) - 1 : 0;
ui_page_start([
    'title'    => 'My Requests',
    'subtitle' => 'Your borrow requests and their status.',
    'role'     => 'student',
    'active'   => 'requests',
    'user'     => $user,
]);
?>

        <?php if ($flashSuccess !== null): ?>
            <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
        <?php endif; ?>
        <?php if ($flashError !== null): ?>
            <div class="alert alert-error" role="alert"><?= e($flashError) ?></div>
        <?php endif; ?>
        <?php if ($notice !== null): ?>
            <div class="alert alert-error" role="alert"><?= e($notice) ?></div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="error" role="alert">
                We could not load your requests right now. Please try again later.
            </div>
        <?php else: ?>
            <p class="counts">
                Total requests: <strong><?= e((string) $totalRequests) ?></strong>
                &middot;
                Matching: <strong><?= e((string) $filteredCount) ?></strong>
            </p>

            <form class="filters" method="get" action="requests.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input type="search" id="q" name="q" value="<?= e($search) ?>"
                        maxlength="<?= SEARCH_MAX_CHARS ?>" placeholder="Book title or author">
                </div>
                <div>
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All</option>
                        <?php foreach (STATUS_LABELS as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $statusFilter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="actions">
                    <button type="submit" class="btn">Apply</button>
                    <?php if ($hasFilters): ?>
                        <a class="clear" href="requests.php">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($filteredCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No requests match your search or filters.</strong>
                            Try different keywords or <a href="requests.php">clear the filters</a>.
                        <?php else: ?>
                            <strong>You have not requested any books yet.</strong>
                            <a href="books.php">Browse the catalog</a> to request a book.
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Book</th>
                                <th>Author</th>
                                <th>Requested</th>
                                <th>Status</th>
                                <th>Admin remarks</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php $status = (string) $row['status']; ?>
                                <tr>
                                    <td data-label="Book" class="title"><?= e((string) $row['title']) ?></td>
                                    <td data-label="Author"><?= e((string) $row['author']) ?></td>
                                    <td data-label="Requested"><?= e(format_datetime($row['requested_at'] === null ? null : (string) $row['requested_at'])) ?></td>
                                    <td data-label="Status">
                                        <span class="tag <?= e($status) ?>"><?= e(STATUS_LABELS[$status] ?? ucfirst($status)) ?></span>
                                        <?php if ($status === 'approved'): ?>
                                            <?php if ($row['borrowing_id'] === null): ?>
                                                <span class="detail">Awaiting issue by the library</span>
                                            <?php elseif ($row['borrowing_status'] === 'borrowed'): ?>
                                                <span class="detail">Issued &middot; due <?= e(format_date($row['due_at'] === null ? null : (string) $row['due_at'])) ?></span>
                                            <?php elseif ($row['borrowing_status'] === 'returned'): ?>
                                                <span class="detail">Issued &middot; returned</span>
                                            <?php else: ?>
                                                <span class="detail">Issued</span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($row['reviewed_at'] !== null && $status !== 'pending'): ?>
                                            <span class="detail">Reviewed <?= e(format_date((string) $row['reviewed_at'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Admin remarks" class="remarks"><?php if ($row['remarks'] !== null && $row['remarks'] !== ''): ?><?= e((string) $row['remarks']) ?><?php else: ?><span class="none">—</span><?php endif; ?></td>
                                    <td class="cell-action">
                                        <?php if ($status === 'pending'): ?>
                                            <form method="post" action="requests.php" class="cancel-form" data-confirm="Cancel this request? You can submit a new one later." data-confirm-title="Cancel request" data-confirm-button="Cancel request">
                                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                <input type="hidden" name="action" value="cancel">
                                                <input type="hidden" name="request_id" value="<?= e((string) (int) $row['id']) ?>">
                                                <?= context_fields($filters, $page) ?>
                                                <button type="submit" class="btn-small">Cancel request</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="none">—</span>
                                        <?php endif; ?>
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
                                <a href="<?= e(requests_url($filters, $page - 1)) ?>" rel="prev">Previous</a>
                            <?php else: ?>
                                <span class="disabled">Previous</span>
                            <?php endif; ?>

                            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                                <?php if ($p === $page): ?>
                                    <span class="current" aria-current="page"><?= e((string) $p) ?></span>
                                <?php else: ?>
                                    <a href="<?= e(requests_url($filters, $p)) ?>"><?= e((string) $p) ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(requests_url($filters, $page + 1)) ?>" rel="next">Next</a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
<?php ui_page_end(); ?>
