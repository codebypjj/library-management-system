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
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Requests | Library Management System</title>
    <style>
        :root {
            --bg: #f3f5f8;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --primary: #1d4e89;
            --border: #c9d1dc;
            --error: #b42318;
            --error-bg: #fdecea;
            --success: #1a6b3a;
            --success-bg: #e8f5ec;
            --warn: #9a5b00;
            --warn-bg: #fff4e5;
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
            max-width: 1040px;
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
            max-width: 1040px;
            margin: 0 auto;
            padding: 24px 16px 40px;
        }

        .toplinks {
            display: flex;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }

        .toplinks a {
            color: var(--primary);
        }

        h1 {
            margin: 0 0 4px;
            font-size: 1.5rem;
        }

        .sub {
            margin: 0 0 8px;
            color: var(--muted);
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

        .filters {
            display: grid;
            grid-template-columns: 2fr 1fr auto;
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
            white-space: nowrap;
        }

        .btn-small:hover {
            background: var(--error);
            color: #fff;
        }

        .btn-small:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .clear {
            color: var(--primary);
            font-size: 0.95rem;
            white-space: nowrap;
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

        td.title {
            min-width: 160px;
            font-weight: 600;
            word-break: break-word;
        }

        td.remarks {
            white-space: pre-line;
            word-break: break-word;
            min-width: 140px;
        }

        td.cell-action form {
            margin: 0;
        }

        .tag {
            display: inline-block;
            padding: 1px 8px;
            font-size: 0.8rem;
            font-weight: 600;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: #f3f5f8;
            white-space: nowrap;
        }

        .tag.pending {
            border-color: var(--warn);
            color: var(--warn);
            background: var(--warn-bg);
        }

        .tag.approved {
            border-color: var(--success);
            color: var(--success);
            background: var(--success-bg);
        }

        .tag.rejected {
            border-color: var(--error);
            color: var(--error);
            background: var(--error-bg);
        }

        .tag.cancelled {
            border-color: var(--muted);
            color: var(--muted);
        }

        .detail {
            display: block;
            margin-top: 4px;
            font-size: 0.8rem;
            color: var(--muted);
        }

        .none {
            color: var(--muted);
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

        .error {
            padding: 12px 14px;
            border: 1px solid var(--error);
            border-radius: 6px;
            background: var(--error-bg);
            color: var(--error);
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

            td::before {
                content: attr(data-label) ": ";
                font-weight: 600;
                color: var(--muted);
            }

            td.cell-action::before {
                content: none;
            }
        }
    </style>
</head>

<body>
    <header>
        <div class="bar">
            <span class="brand">Library Management System</span>
            <div class="who">
                <span><?= e($user['full_name']) ?> (Student)</span>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <div class="toplinks">
            <a href="dashboard.php">&larr; Back to Dashboard</a>
            <a href="books.php">Browse books</a>
        </div>
        <h1>My Requests</h1>
        <p class="sub">Your borrow requests and their status.</p>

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
                                            <form method="post" action="requests.php" class="cancel-form">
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
    </main>

    <script>
        // Convenience only: the server enforces ownership, CSRF and the pending-only rule.
        document.querySelectorAll('form.cancel-form').forEach(function(form) {
            form.addEventListener('submit', function(event) {
                if (!window.confirm('Cancel this request?')) {
                    event.preventDefault();
                    return;
                }
                var button = form.querySelector('button');
                if (button) {
                    button.disabled = true;
                }
            });
        });
    </script>
</body>

</html>