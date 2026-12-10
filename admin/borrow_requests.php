<?php

declare(strict_types=1);

/**
 * Admin borrow request management.
 *
 * Supports:
 * - Search and status filtering
 * - Pagination
 * - Approve/reject pending requests
 * - Cancel approved but unissued requests
 *
 * Approval does not change book inventory.
 * Inventory is deducted only when a book is issued.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const REQUESTS_PER_PAGE = 10;
const SEARCH_MAX_CHARS = 100;

const REQUEST_STATUSES = [
    'pending' => 'Pending review',
    'approved' => 'Approved',
    'rejected' => 'Rejected',
    'cancelled' => 'Cancelled',
];

const MSG_CSRF = 'Your form session is invalid or has expired. Please try again.';
const MSG_BUSY = 'The library system is busy right now. Please try again.';
const MSG_FAIL = 'We could not process that request. Please try again later.';

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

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

function parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }

    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

function requests_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'borrow_requests.php' . ($query !== '' ? '?' . $query : '');
}

function format_datetime(mixed $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    try {
        return (new DateTimeImmutable((string) $value))
            ->format('M j, Y g:i A');
    } catch (Throwable) {
        return '—';
    }
}

function status_label(string $status): string
{
    return REQUEST_STATUSES[$status] ?? ucfirst($status);
}

/**
 * Process one admin decision.
 *
 * Lock order:
 * 1. Borrower account
 * 2. Borrow request
 * 3. Borrowing record
 * 4. Book
 *
 * Approval/rejection applies only to pending requests.
 * Cancellation applies only to approved, unissued requests.
 */
function process_request_decision(
    PDO $pdo,
    int $requestId,
    int $adminId,
    string $action,
    string $remarks
): array {
    if (!in_array($action, ['approve', 'reject', 'cancel'], true)) {
        return [
            'success' => false,
            'message' => 'Invalid request action.'
        ];
    }

    try {
        /*
         * Read the borrower ID before starting the transaction so we can
         * acquire locks in the agreed user -> request -> borrowing -> book
         * order. borrower_id is not editable through this workflow.
         */
        $lookupStmt = $pdo->prepare(
            "SELECT borrower_id
               FROM borrow_requests
              WHERE id = :request_id
              LIMIT 1"
        );

        $lookupStmt->execute([':request_id' => $requestId]);
        $borrowerId = $lookupStmt->fetchColumn();

        if ($borrowerId === false) {
            return [
                'success' => false,
                'message' => 'That borrow request could not be found.'
            ];
        }

        $borrowerId = (int) $borrowerId;

        $pdo->beginTransaction();

        // Lock the borrower account first.
        $userStmt = $pdo->prepare(
            "SELECT id, role, status
               FROM users
              WHERE id = :borrower_id
              FOR UPDATE"
        );

        $userStmt->execute([':borrower_id' => $borrowerId]);
        $borrower = $userStmt->fetch(PDO::FETCH_ASSOC);

        // Lock and reload the request.
        $requestStmt = $pdo->prepare(
            "SELECT id, borrower_id, book_id, status
               FROM borrow_requests
              WHERE id = :request_id
              FOR UPDATE"
        );

        $requestStmt->execute([':request_id' => $requestId]);
        $request = $requestStmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$request
            || (int) $request['borrower_id'] !== $borrowerId
        ) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'That borrow request could not be found.'
            ];
        }

        // Lock any borrowing already created from this request.
        $borrowingStmt = $pdo->prepare(
            "SELECT id
               FROM borrowings
              WHERE request_id = :request_id
              FOR UPDATE"
        );

        $borrowingStmt->execute([':request_id' => $requestId]);
        $existingBorrowing = $borrowingStmt->fetch(PDO::FETCH_ASSOC);

        // Lock the book record.
        $bookStmt = $pdo->prepare(
            "SELECT id, status
               FROM books
              WHERE id = :book_id
              FOR UPDATE"
        );

        $bookStmt->execute([':book_id' => (int) $request['book_id']]);
        $book = $bookStmt->fetch(PDO::FETCH_ASSOC);

        if (!$book) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The book associated with this request no longer exists.'
            ];
        }

        if ($action === 'approve' || $action === 'reject') {
            if ($request['status'] !== 'pending') {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'Only pending requests can be approved or rejected.'
                ];
            }

            if ($existingBorrowing) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'This request already has a borrowing record.'
                ];
            }

            if ($action === 'approve') {
                if (
                    !$borrower
                    || $borrower['role'] !== 'student'
                    || $borrower['status'] !== 'active'
                ) {
                    $pdo->rollBack();

                    return [
                        'success' => false,
                        'message' => 'This student account is inactive or is no longer eligible for borrowing.'
                    ];
                }

                if ($book['status'] !== 'active') {
                    $pdo->rollBack();

                    return [
                        'success' => false,
                        'message' => 'This book has been archived and cannot be approved.'
                    ];
                }

                $newStatus = 'approved';
                $successMessage = 'Borrow request approved successfully.';
            } else {
                $newStatus = 'rejected';
                $successMessage = 'Borrow request rejected successfully.';
            }

            $updateStmt = $pdo->prepare(
                "UPDATE borrow_requests
                    SET status = :status,
                        reviewed_by = :admin_id,
                        reviewed_at = NOW(),
                        remarks = :remarks
                  WHERE id = :request_id
                    AND status = 'pending'"
            );

            $updateStmt->execute([
                ':status' => $newStatus,
                ':admin_id' => $adminId,
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':request_id' => $requestId
            ]);

            if ($updateStmt->rowCount() !== 1) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'The request status changed before your decision could be saved. Refresh the page and try again.'
                ];
            }
        } elseif ($action === 'cancel') {
            if ($request['status'] !== 'approved') {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'Only approved, unissued requests can be cancelled by an administrator.'
                ];
            }

            if ($existingBorrowing) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'This request has already been issued and cannot be cancelled.'
                ];
            }

            $updateStmt = $pdo->prepare(
                "UPDATE borrow_requests
                    SET status = 'cancelled',
                        reviewed_by = :admin_id,
                        reviewed_at = NOW(),
                        remarks = :remarks
                  WHERE id = :request_id
                    AND status = 'approved'"
            );

            $updateStmt->execute([
                ':admin_id' => $adminId,
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':request_id' => $requestId
            ]);

            if ($updateStmt->rowCount() !== 1) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'The request status changed before cancellation could be saved.'
                ];
            }

            $successMessage = 'Approved borrow request cancelled successfully.';
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => $successMessage
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ------------------------------------------------------------------
 * Read and validate filters
 * ------------------------------------------------------------------ */

$search = trim(get_string('q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$statusFilter = get_string('status');

if (!array_key_exists($statusFilter, REQUEST_STATUSES)) {
    $statusFilter = '';
}

$rawPage = $_GET['page'] ?? 1;

$requestedPage = (is_string($rawPage) || is_int($rawPage))
    ? filter_var(
        $rawPage,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$filters = [
    'q' => $search,
    'status' => $statusFilter
];

$hasFilters = ($search !== '' || $statusFilter !== '');

/* ------------------------------------------------------------------
 * Handle admin actions
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $rawRequestId = $_POST['request_id'] ?? null;
    $action = $_POST['action'] ?? null;
    $rawRemarks = $_POST['remarks'] ?? '';

    $result = [
        'success' => false,
        'message' => 'Invalid request.'
    ];

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $result['message'] = MSG_CSRF;
    } elseif (!is_string($action)) {
        $result['message'] = 'Invalid request action.';
    } elseif (!is_string($rawRequestId)) {
        $result['message'] = 'Invalid request ID.';
    } elseif (($requestId = parse_id($rawRequestId)) === null) {
        $result['message'] = 'Invalid request ID.';
    } elseif (!is_string($rawRemarks)) {
        $result['message'] = 'Invalid remarks.';
    } elseif (mb_strlen($rawRemarks, 'UTF-8') > 1000) {
        $result['message'] = 'Remarks must not exceed 1,000 characters.';
    } else {
        $remarks = trim($rawRemarks);

        try {
            $result = process_request_decision(
                $pdo,
                $requestId,
                (int) $admin['id'],
                $action,
                $remarks
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1213 || $driverCode === 1205) {
                $result['message'] = MSG_BUSY;
            } else {
                error_log(
                    'Admin borrow request error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] = MSG_FAIL;
            }
        } catch (Throwable $ex) {
            error_log(
                'Admin borrow request error (admin '
                    . $admin['id'] . '): ' . $ex->getMessage()
            );

            $result['message'] = MSG_FAIL;
        }
    }

    if ($result['success']) {
        $_SESSION['flash_success'] = $result['message'];
    } else {
        $_SESSION['flash_error'] = $result['message'];
    }

    header(
        'Location: ' . requests_url($filters, $page),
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

/* ------------------------------------------------------------------
 * Load request list
 * ------------------------------------------------------------------ */

$rows = [];
$totalCount = 0;
$totalPages = 1;
$pendingCount = 0;
$approvedCount = 0;
$rejectedCount = 0;
$cancelledCount = 0;
$loadError = false;

try {
    $conditions = ['1 = 1'];
    $params = [];

    if ($statusFilter !== '') {
        $conditions[] = 'br.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "(
            u.full_name LIKE :name
            OR u.email LIKE :email
            OR u.student_number LIKE :student_number
            OR b.title LIKE :title
            OR b.author LIKE :author
            OR b.isbn LIKE :isbn
        )";

        $params[':name'] = $like;
        $params[':email'] = $like;
        $params[':student_number'] = $like;
        $params[':title'] = $like;
        $params[':author'] = $like;
        $params[':isbn'] = $like;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    // Summary counts across all requests.
    $summaryStmt = $pdo->query(
        "SELECT
            SUM(status = 'pending') AS pending_count,
            SUM(status = 'approved') AS approved_count,
            SUM(status = 'rejected') AS rejected_count,
            SUM(status = 'cancelled') AS cancelled_count
         FROM borrow_requests"
    );

    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $pendingCount = (int) ($summary['pending_count'] ?? 0);
    $approvedCount = (int) ($summary['approved_count'] ?? 0);
    $rejectedCount = (int) ($summary['rejected_count'] ?? 0);
    $cancelledCount = (int) ($summary['cancelled_count'] ?? 0);

    // Count matching requests.
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
           FROM borrow_requests br
           INNER JOIN users u ON u.id = br.borrower_id
           INNER JOIN books b ON b.id = br.book_id
           $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $countStmt->execute();
    $totalCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalCount / REQUESTS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * REQUESTS_PER_PAGE;

    // Issued is derived from the existence of a borrowing record.
    $listStmt = $pdo->prepare(
        "SELECT
            br.id,
            br.borrower_id,
            br.book_id,
            br.status,
            br.requested_at,
            br.reviewed_at,
            br.remarks,
            u.full_name AS student_name,
            u.student_number,
            u.email AS student_email,
            u.status AS student_status,
            b.title AS book_title,
            b.author AS book_author,
            b.isbn,
            b.status AS book_status,
            bw.id AS borrowing_id,
            bw.issued_at,
            bw.due_at,
            reviewer.full_name AS reviewer_name
         FROM borrow_requests br
         INNER JOIN users u ON u.id = br.borrower_id
         INNER JOIN books b ON b.id = br.book_id
         LEFT JOIN borrowings bw ON bw.request_id = br.id
         LEFT JOIN users reviewer ON reviewer.id = br.reviewed_by
         $where
         ORDER BY
            CASE br.status
                WHEN 'pending' THEN 1
                WHEN 'approved' THEN 2
                WHEN 'rejected' THEN 3
                ELSE 4
            END,
            br.requested_at DESC,
            br.id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(':limit', REQUESTS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Admin borrow request list error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $totalCount > 0
    ? (($page - 1) * REQUESTS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Borrow Requests | Library Management System</title>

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
            --success: #18794e;
            --success-bg: #eaf7ef;
            --warn: #9a5b00;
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

        .sub {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .summary {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 20px;
        }

        .summary-card {
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .summary-card span {
            display: block;
            color: var(--muted);
            font-size: 0.85rem;
        }

        .summary-card strong {
            display: block;
            margin-top: 4px;
            font-size: 1.5rem;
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
        .filters select,
        .decision-form textarea {
            width: 100%;
            padding: 9px 10px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        .filters input:focus,
        .filters select:focus,
        .decision-form textarea:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
        }

        .filter-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .btn {
            padding: 9px 14px;
            font: inherit;
            font-weight: 600;
            color: #fff;
            background: var(--primary);
            border: 0;
            border-radius: 6px;
            cursor: pointer;
        }

        .btn:hover {
            opacity: 0.9;
        }

        .btn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }

        .btn-approve {
            background: #18794e;
        }

        .btn-reject {
            background: #b42318;
        }

        .btn-cancel {
            background: #6b7280;
        }

        .clear {
            color: var(--primary);
            font-size: 0.95rem;
            white-space: nowrap;
        }

        .notice {
            padding: 12px 14px;
            margin: 14px 0;
            border-radius: 6px;
        }

        .error {
            border: 1px solid var(--error);
            background: var(--error-bg);
            color: var(--error);
        }

        .success {
            border: 1px solid var(--success);
            background: var(--success-bg);
            color: var(--success);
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
            background: #eaeff5;
            color: var(--muted);
            font-size: 0.8rem;
            white-space: nowrap;
        }

        tbody tr+tr td {
            border-top: 1px solid var(--border);
        }

        .primary-text {
            font-weight: 650;
        }

        .secondary-text {
            display: block;
            color: var(--muted);
            font-size: 0.82rem;
            overflow-wrap: anywhere;
        }

        .status {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .status-pending {
            color: #875400;
            background: #fff4d6;
        }

        .status-approved {
            color: #17633f;
            background: #e4f5eb;
        }

        .status-rejected {
            color: #a12622;
            background: #fdecea;
        }

        .status-cancelled {
            color: #4b5563;
            background: #edf0f3;
        }

        .remarks {
            max-width: 220px;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }

        .decision-form {
            min-width: 210px;
            margin: 0;
        }

        .decision-form textarea {
            min-height: 64px;
            resize: vertical;
            font-size: 0.85rem;
        }

        .decision-buttons {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 8px;
        }

        .decision-buttons .btn {
            padding: 7px 10px;
            font-size: 0.82rem;
        }

        .no-action {
            color: var(--muted);
            font-size: 0.85rem;
        }

        .empty {
            padding: 36px 16px;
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

        .range {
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

        @media (max-width: 900px) {
            .summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .filters {
                grid-template-columns: 1fr 1fr;
            }

            .filters .search {
                grid-column: 1 / -1;
            }

            .filter-actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 600px) {
            .summary {
                grid-template-columns: 1fr 1fr;
            }

            .filters {
                grid-template-columns: 1fr;
            }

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
                <span><?= e((string) $admin['full_name']) ?> (Admin)</span>

                <form method="post" action="../logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <a class="back" href="dashboard.php">&larr; Back to Dashboard</a>

        <h1>Borrow Requests</h1>
        <p class="sub">
            Review student requests and manage their approval status.
        </p>

        <?php if ($flashSuccess !== ''): ?>
            <div class="notice success" role="status">
                <?= e((string) $flashSuccess) ?>
            </div>
        <?php endif; ?>

        <?php if ($flashError !== ''): ?>
            <div class="notice error" role="alert">
                <?= e((string) $flashError) ?>
            </div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="notice error" role="alert">
                We could not load borrow requests right now. Please try again later.
            </div>
        <?php else: ?>

            <section class="summary" aria-label="Request summary">
                <div class="summary-card">
                    <span>Pending</span>
                    <strong><?= e((string) $pendingCount) ?></strong>
                </div>

                <div class="summary-card">
                    <span>Approved</span>
                    <strong><?= e((string) $approvedCount) ?></strong>
                </div>

                <div class="summary-card">
                    <span>Rejected</span>
                    <strong><?= e((string) $rejectedCount) ?></strong>
                </div>

                <div class="summary-card">
                    <span>Cancelled</span>
                    <strong><?= e((string) $cancelledCount) ?></strong>
                </div>
            </section>

            <form class="filters" method="get" action="borrow_requests.php">
                <div class="search">
                    <label for="q">Search requests</label>
                    <input
                        type="search"
                        id="q"
                        name="q"
                        maxlength="<?= SEARCH_MAX_CHARS ?>"
                        value="<?= e($search) ?>"
                        placeholder="Student, student number, email, book or ISBN">
                </div>

                <div>
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All statuses</option>

                        <?php foreach (REQUEST_STATUSES as $value => $label): ?>
                            <option
                                value="<?= e($value) ?>"
                                <?= $statusFilter === $value ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="filter-actions">
                    <button type="submit" class="btn">Apply</button>

                    <?php if ($hasFilters): ?>
                        <a class="clear" href="borrow_requests.php">Clear</a>
                    <?php endif; ?>
                </div>
            </form>

            <p class="range">
                Showing <?= e((string) $firstShown) ?>
                &ndash;
                <?= e((string) $lastShown) ?>
                of <?= e((string) $totalCount) ?> requests
            </p>

            <?php if ($totalCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No matching borrow requests found.</strong>
                            Try changing the search keywords or status filter.
                        <?php else: ?>
                            <strong>No borrow requests yet.</strong>
                            Student requests will appear here.
                        <?php endif; ?>
                    </div>
                </div>

            <?php else: ?>

                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Student</th>
                                <th>Book</th>
                                <th>Requested</th>
                                <th>Status</th>
                                <th>Review details</th>
                                <th>Admin action</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $status = (string) $row['status'];
                                $statusClass = 'status-' . $status;
                                $isIssued = $row['borrowing_id'] !== null;

                                $canReview = $status === 'pending' && !$isIssued;
                                $canCancel = $status === 'approved' && !$isIssued;
                                ?>

                                <tr>
                                    <td>
                                        <span class="primary-text">
                                            <?= e((string) $row['student_name']) ?>
                                        </span>

                                        <span class="secondary-text">
                                            Student No:
                                            <?= $row['student_number'] !== null
                                                ? e((string) $row['student_number'])
                                                : '—' ?>
                                        </span>

                                        <span class="secondary-text">
                                            <?= e((string) $row['student_email']) ?>
                                        </span>

                                        <?php if ($row['student_status'] !== 'active'): ?>
                                            <span class="secondary-text">
                                                Account inactive
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="primary-text">
                                            <?= e((string) $row['book_title']) ?>
                                        </span>

                                        <span class="secondary-text">
                                            <?= e((string) $row['book_author']) ?>
                                        </span>

                                        <span class="secondary-text">
                                            ISBN: <?= $row['isbn'] !== null
                                                        ? e((string) $row['isbn'])
                                                        : '—' ?>
                                        </span>

                                        <?php if ($row['book_status'] !== 'active'): ?>
                                            <span class="secondary-text">
                                                Book archived
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?= e(format_datetime($row['requested_at'])) ?>
                                    </td>

                                    <td>
                                        <span class="status <?= e($statusClass) ?>">
                                            <?= e(status_label($status)) ?>
                                        </span>

                                        <?php if ($isIssued): ?>
                                            <span class="secondary-text">
                                                Issued
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($row['reviewer_name'] !== null): ?>
                                            <span class="secondary-text">
                                                Reviewed by:
                                                <?= e((string) $row['reviewer_name']) ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($row['reviewed_at'] !== null): ?>
                                            <span class="secondary-text">
                                                <?= e(format_datetime($row['reviewed_at'])) ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($row['remarks'] !== null && $row['remarks'] !== ''): ?>
                                            <div class="remarks">
                                                <?= e((string) $row['remarks']) ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="secondary-text">No remarks</span>
                                        <?php endif; ?>

                                        <?php if ($isIssued): ?>
                                            <span class="secondary-text">
                                                Due:
                                                <?= e(format_datetime($row['due_at'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($canReview): ?>
                                            <form
                                                class="decision-form"
                                                method="post"
                                                action="<?= e(requests_url($filters, $page)) ?>">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>">

                                                <input
                                                    type="hidden"
                                                    name="request_id"
                                                    value="<?= e((string) $row['id']) ?>">

                                                <label>
                                                    <span class="secondary-text">
                                                        Optional remarks
                                                    </span>

                                                    <textarea
                                                        name="remarks"
                                                        maxlength="1000"
                                                        placeholder="Add a note for the student..."></textarea>
                                                </label>

                                                <div class="decision-buttons">
                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="approve"
                                                        class="btn btn-approve">
                                                        Approve
                                                    </button>

                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="reject"
                                                        class="btn btn-reject">
                                                        Reject
                                                    </button>
                                                </div>
                                            </form>

                                        <?php elseif ($canCancel): ?>
                                            <form
                                                class="decision-form"
                                                method="post"
                                                action="<?= e(requests_url($filters, $page)) ?>">
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e($csrfToken) ?>">

                                                <input
                                                    type="hidden"
                                                    name="request_id"
                                                    value="<?= e((string) $row['id']) ?>">

                                                <label>
                                                    <span class="secondary-text">
                                                        Cancellation remarks
                                                    </span>

                                                    <textarea
                                                        name="remarks"
                                                        maxlength="1000"
                                                        placeholder="Reason for cancellation..."></textarea>
                                                </label>

                                                <div class="decision-buttons">
                                                    <button
                                                        type="submit"
                                                        name="action"
                                                        value="cancel"
                                                        class="btn btn-cancel">
                                                        Cancel approval
                                                    </button>
                                                </div>
                                            </form>

                                        <?php else: ?>
                                            <span class="no-action">
                                                No action available
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPages > 1): ?>
                    <div class="pager">
                        <span class="range">
                            Page <?= e((string) $page) ?>
                            of <?= e((string) $totalPages) ?>
                        </span>

                        <nav class="pages" aria-label="Pagination">
                            <?php if ($page > 1): ?>
                                <a href="<?= e(requests_url($filters, $page - 1)) ?>">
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
                                    <a href="<?= e(requests_url($filters, $p)) ?>">
                                        <?= e((string) $p) ?>
                                    </a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(requests_url($filters, $page + 1)) ?>">
                                    Next
                                </a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>
                        </nav>
                    </div>
                <?php endif; ?>

            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>

</html>