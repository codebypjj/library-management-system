<?php

declare(strict_types=1);

/**
 * Admin borrowing management.
 *
 * - Issues approved, unissued borrow requests.
 * - Rechecks student eligibility and borrowing limit.
 * - Deducts inventory only when issuance succeeds.
 * - Records due date using default_borrow_days.
 * - Displays borrowing history with search and filters.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const BORROWINGS_PER_PAGE = 10;
const SEARCH_MAX_CHARS = 100;

const BORROWING_FILTERS = [
    'borrowed' => 'Currently borrowed',
    'overdue' => 'Overdue',
    'returned' => 'Returned',
    'lost' => 'Lost',
];

const MSG_CSRF = 'Your form session is invalid or has expired. Please try again.';
const MSG_BUSY = 'The library system is busy right now. Please try again.';
const MSG_FAIL = 'We could not process the issuance. Please try again later.';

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

function borrowings_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'borrowings.php' . ($query !== '' ? '?' . $query : '');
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

function read_positive_setting(
    PDO $pdo,
    string $key,
    int $fallback,
    int $maximum
): int {
    $stmt = $pdo->prepare(
        "SELECT setting_value
           FROM system_settings
          WHERE setting_key = :setting_key
          LIMIT 1"
    );

    $stmt->execute([':setting_key' => $key]);
    $raw = $stmt->fetchColumn();

    if ($raw === false || !is_string($raw) || !ctype_digit($raw)) {
        return $fallback;
    }

    $value = (int) $raw;

    if ($value < 1 || $value > $maximum) {
        return $fallback;
    }

    return $value;
}

/**
 * Issue one approved request.
 *
 * Inventory is deducted and the borrowing record is inserted inside
 * the same transaction. If either operation fails, both are rolled back.
 */
function issue_approved_request(
    PDO $pdo,
    int $requestId,
    int $adminId
): array {
    try {
        /*
         * Get the borrower ID before the transaction so that we can
         * acquire locks in the agreed order.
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

        // 1. Lock the borrower account.
        $userStmt = $pdo->prepare(
            "SELECT id, role, status
               FROM users
              WHERE id = :borrower_id
              FOR UPDATE"
        );

        $userStmt->execute([':borrower_id' => $borrowerId]);
        $borrower = $userStmt->fetch(PDO::FETCH_ASSOC);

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

        // 2. Lock the approved request.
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

        if ($request['status'] !== 'approved') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'Only approved requests can be issued.'
            ];
        }

        // 3. Lock/check whether this request has already been issued.
        $existingStmt = $pdo->prepare(
            "SELECT id
               FROM borrowings
              WHERE request_id = :request_id
              FOR UPDATE"
        );

        $existingStmt->execute([':request_id' => $requestId]);

        if ($existingStmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This request has already been issued.'
            ];
        }

        // Lock the student's existing active borrowing records.
        $activeLoansStmt = $pdo->prepare(
            "SELECT id
               FROM borrowings
              WHERE borrower_id = :borrower_id
                AND status = 'borrowed'
              FOR UPDATE"
        );

        $activeLoansStmt->execute([':borrower_id' => $borrowerId]);
        $activeLoansStmt->fetchAll(PDO::FETCH_COLUMN);

        /*
         * Lock the student's other open requests as well.
         * Pending and approved-but-unissued requests count toward
         * the borrowing limit.
         */
        $openRequestsStmt = $pdo->prepare(
            "SELECT br.id
               FROM borrow_requests br
              WHERE br.borrower_id = :borrower_id
                AND br.status IN ('pending', 'approved')
                AND NOT EXISTS (
                    SELECT 1
                      FROM borrowings bw
                     WHERE bw.request_id = br.id
                )
              FOR UPDATE"
        );

        $openRequestsStmt->execute([':borrower_id' => $borrowerId]);
        $openRequestsStmt->fetchAll(PDO::FETCH_COLUMN);

        // 4. Lock the book.
        $bookStmt = $pdo->prepare(
            "SELECT id, title, status, available_copies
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
                'message' => 'The requested book could not be found.'
            ];
        }

        if ($book['status'] !== 'active') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This book is archived and cannot be issued.'
            ];
        }

        if ((int) $book['available_copies'] < 1) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'No copies of this book are currently available.'
            ];
        }

        // Prevent duplicate active loans of the same book.
        $duplicateStmt = $pdo->prepare(
            "SELECT id
               FROM borrowings
              WHERE borrower_id = :borrower_id
                AND book_id = :book_id
                AND status = 'borrowed'
              LIMIT 1"
        );

        $duplicateStmt->execute([
            ':borrower_id' => $borrowerId,
            ':book_id' => (int) $request['book_id']
        ]);

        if ($duplicateStmt->fetch(PDO::FETCH_ASSOC)) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This student already has an active borrowing for this book.'
            ];
        }

        // The current approved request is included in this count.
        $limitStmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM borrowings
              WHERE borrower_id = :borrower_id
                AND status = 'borrowed'"
        );

        $limitStmt->execute([':borrower_id' => $borrowerId]);
        $activeLoanCount = (int) $limitStmt->fetchColumn();

        $openCountStmt = $pdo->prepare(
            "SELECT COUNT(*)
               FROM borrow_requests br
              WHERE br.borrower_id = :borrower_id
                AND br.status IN ('pending', 'approved')
                AND NOT EXISTS (
                    SELECT 1
                      FROM borrowings bw
                     WHERE bw.request_id = br.id
                )"
        );

        $openCountStmt->execute([':borrower_id' => $borrowerId]);
        $openRequestCount = (int) $openCountStmt->fetchColumn();

        $maxBorrowLimit = read_positive_setting(
            $pdo,
            'max_borrow_limit',
            3,
            100
        );

        if (($activeLoanCount + $openRequestCount) > $maxBorrowLimit) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The student has reached the borrowing limit of '
                    . $maxBorrowLimit
                    . '. Resolve other open requests or return a book first.'
            ];
        }

        $borrowDays = read_positive_setting(
            $pdo,
            'default_borrow_days',
            7,
            365
        );

        /*
         * Deduct one copy conditionally. The book row is already locked,
         * but the condition provides an additional inventory safeguard.
         */
        $inventoryStmt = $pdo->prepare(
            "UPDATE books
                SET available_copies = available_copies - 1
              WHERE id = :book_id
                AND status = 'active'
                AND available_copies > 0"
        );

        $inventoryStmt->execute([
            ':book_id' => (int) $request['book_id']
        ]);

        if ($inventoryStmt->rowCount() !== 1) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The book is no longer available. Please refresh and try again.'
            ];
        }

        /*
         * borrowDays is validated as a positive integer from 1 to 365,
         * so inserting it into this SQL interval is safe.
         */
        $borrowingStmt = $pdo->prepare(
            "INSERT INTO borrowings (
                request_id,
                borrower_id,
                book_id,
                issued_by,
                issued_at,
                due_at,
                status
            ) VALUES (
                :request_id,
                :borrower_id,
                :book_id,
                :issued_by,
                NOW(),
                DATE_ADD(NOW(), INTERVAL $borrowDays DAY),
                'borrowed'
            )"
        );

        $borrowingStmt->execute([
            ':request_id' => $requestId,
            ':borrower_id' => $borrowerId,
            ':book_id' => (int) $request['book_id'],
            ':issued_by' => $adminId
        ]);

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Book issued successfully to '
                . (string) $book['title']
                . '. Due in '
                . $borrowDays
                . ' days.'
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ------------------------------------------------------------------
 * Filters and pagination
 * ------------------------------------------------------------------ */

$search = trim(get_string('q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$statusFilter = get_string('status');

if (!array_key_exists($statusFilter, BORROWING_FILTERS)) {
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
 * Handle issue action
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $rawRequestId = $_POST['request_id'] ?? null;
    $action = $_POST['action'] ?? null;

    $result = [
        'success' => false,
        'message' => 'Invalid request.'
    ];

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $result['message'] = MSG_CSRF;
    } elseif ($action !== 'issue') {
        $result['message'] = 'Invalid borrowing action.';
    } elseif (!is_string($rawRequestId)) {
        $result['message'] = 'Invalid request ID.';
    } elseif (($requestId = parse_id($rawRequestId)) === null) {
        $result['message'] = 'Invalid request ID.';
    } else {
        try {
            $result = issue_approved_request(
                $pdo,
                $requestId,
                (int) $admin['id']
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1213 || $driverCode === 1205) {
                $result['message'] = MSG_BUSY;
            } elseif ($driverCode === 1062) {
                $result['message'] = 'This request has already been issued.';
            } else {
                error_log(
                    'Admin issuance error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] = MSG_FAIL;
            }
        } catch (Throwable $ex) {
            error_log(
                'Admin issuance error (admin '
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
        'Location: ' . borrowings_url($filters, $page),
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
 * Load approved requests waiting for issuance
 * ------------------------------------------------------------------ */

$issueQueue = [];
$issueQueueCount = 0;
$loadError = false;

try {
    $queueCountStmt = $pdo->query(
        "SELECT COUNT(*)
           FROM borrow_requests br
          WHERE br.status = 'approved'
            AND NOT EXISTS (
                SELECT 1
                  FROM borrowings bw
                 WHERE bw.request_id = br.id
            )"
    );

    $issueQueueCount = (int) $queueCountStmt->fetchColumn();

    $queueStmt = $pdo->query(
        "SELECT
            br.id,
            br.borrower_id,
            br.book_id,
            br.requested_at,
            br.reviewed_at,
            br.remarks,
            u.full_name AS student_name,
            u.student_number,
            u.status AS student_status,
            b.title AS book_title,
            b.author AS book_author,
            b.available_copies,
            b.status AS book_status
         FROM borrow_requests br
         INNER JOIN users u ON u.id = br.borrower_id
         INNER JOIN books b ON b.id = br.book_id
         WHERE br.status = 'approved'
           AND NOT EXISTS (
                SELECT 1
                  FROM borrowings bw
                 WHERE bw.request_id = br.id
           )
         ORDER BY br.reviewed_at ASC, br.requested_at ASC, br.id ASC"
    );

    $issueQueue = $queueStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Borrowing issuance queue error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

/* ------------------------------------------------------------------
 * Load borrowing history
 * ------------------------------------------------------------------ */

$rows = [];
$totalCount = 0;
$totalPages = 1;

$borrowedCount = 0;
$overdueCount = 0;
$returnedCount = 0;
$lostCount = 0;

try {
    $summaryStmt = $pdo->query(
        "SELECT
            SUM(status = 'borrowed') AS borrowed_count,
            SUM(status = 'borrowed' AND due_at < NOW()) AS overdue_count,
            SUM(status = 'returned') AS returned_count,
            SUM(status = 'lost') AS lost_count
         FROM borrowings"
    );

    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $borrowedCount = (int) ($summary['borrowed_count'] ?? 0);
    $overdueCount = (int) ($summary['overdue_count'] ?? 0);
    $returnedCount = (int) ($summary['returned_count'] ?? 0);
    $lostCount = (int) ($summary['lost_count'] ?? 0);

    $conditions = ['1 = 1'];
    $params = [];

    if ($statusFilter === 'overdue') {
        $conditions[] = "bw.status = 'borrowed' AND bw.due_at < NOW()";
    } elseif ($statusFilter !== '') {
        $conditions[] = 'bw.status = :status';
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

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
           FROM borrowings bw
           INNER JOIN users u ON u.id = bw.borrower_id
           INNER JOIN books b ON b.id = bw.book_id
           $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $countStmt->execute();
    $totalCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalCount / BORROWINGS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * BORROWINGS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            bw.id,
            bw.request_id,
            bw.borrower_id,
            bw.book_id,
            bw.issued_at,
            bw.due_at,
            bw.status,
            u.full_name AS student_name,
            u.student_number,
            b.title AS book_title,
            b.author AS book_author,
            issuer.full_name AS issuer_name,
            r.returned_at,
            r.book_condition
         FROM borrowings bw
         INNER JOIN users u ON u.id = bw.borrower_id
         INNER JOIN books b ON b.id = bw.book_id
         INNER JOIN users issuer ON issuer.id = bw.issued_by
         LEFT JOIN returns r ON r.borrowing_id = bw.id
         $where
         ORDER BY
            CASE
                WHEN bw.status = 'borrowed' AND bw.due_at < NOW() THEN 1
                WHEN bw.status = 'borrowed' THEN 2
                WHEN bw.status = 'lost' THEN 3
                ELSE 4
            END,
            bw.issued_at DESC,
            bw.id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(':limit', BORROWINGS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Borrowing history error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $totalCount > 0
    ? (($page - 1) * BORROWINGS_PER_PAGE) + 1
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

    <title>Borrowings | Library Management System</title>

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

        h2 {
            margin: 28px 0 6px;
            font-size: 1.2rem;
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
            margin-bottom: 16px;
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

        .btn-issue {
            background: #18794e;
        }

        .btn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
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

        .section-note {
            margin: 0 0 12px;
            color: var(--muted);
            font-size: 0.9rem;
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

        .status-borrowed {
            color: #875400;
            background: #fff4d6;
        }

        .status-overdue {
            color: #a12622;
            background: #fdecea;
        }

        .status-returned {
            color: #17633f;
            background: #e4f5eb;
        }

        .status-lost {
            color: #4b5563;
            background: #edf0f3;
        }

        .issue-form {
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

            .filters .search,
            .filter-actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 600px) {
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

        <h1>Borrowings</h1>
        <p class="sub">
            Issue approved requests and monitor borrowed books.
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
                We could not load borrowing information. Please try again later.
            </div>
        <?php endif; ?>

        <section class="summary" aria-label="Borrowing summary">
            <div class="summary-card">
                <span>Currently borrowed</span>
                <strong><?= e((string) $borrowedCount) ?></strong>
            </div>

            <div class="summary-card">
                <span>Overdue</span>
                <strong><?= e((string) $overdueCount) ?></strong>
            </div>

            <div class="summary-card">
                <span>Returned</span>
                <strong><?= e((string) $returnedCount) ?></strong>
            </div>

            <div class="summary-card">
                <span>Lost</span>
                <strong><?= e((string) $lostCount) ?></strong>
            </div>
        </section>

        <h2>Approved Requests Awaiting Issuance</h2>

        <p class="section-note">
            Issuing a request creates the borrowing record and deducts one available copy.
        </p>

        <?php if (!$loadError && count($issueQueue) === 0): ?>
            <div class="table-wrap">
                <div class="empty">
                    <strong>No approved requests are waiting for issuance.</strong>
                    Approved requests will appear here.
                </div>
            </div>

        <?php elseif (!$loadError): ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Book</th>
                            <th>Approved</th>
                            <th>Availability</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($issueQueue as $request): ?>
                            <tr>
                                <td>
                                    <span class="primary-text">
                                        <?= e((string) $request['student_name']) ?>
                                    </span>

                                    <span class="secondary-text">
                                        Student No:
                                        <?= $request['student_number'] !== null
                                            ? e((string) $request['student_number'])
                                            : '—' ?>
                                    </span>

                                    <?php if ($request['student_status'] !== 'active'): ?>
                                        <span class="secondary-text">
                                            Account inactive
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="primary-text">
                                        <?= e((string) $request['book_title']) ?>
                                    </span>

                                    <span class="secondary-text">
                                        <?= e((string) $request['book_author']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e(format_datetime($request['reviewed_at'])) ?>
                                </td>

                                <td>
                                    <?php if ($request['book_status'] !== 'active'): ?>
                                        <span class="status status-lost">Archived</span>
                                    <?php elseif ((int) $request['available_copies'] > 0): ?>
                                        <?= e((string) $request['available_copies']) ?>
                                        available
                                    <?php else: ?>
                                        <span class="status status-overdue">
                                            No copies available
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if (
                                        $request['student_status'] === 'active'
                                        && $request['book_status'] === 'active'
                                        && (int) $request['available_copies'] > 0
                                    ): ?>
                                        <form
                                            class="issue-form"
                                            method="post"
                                            action="<?= e(borrowings_url($filters, $page)) ?>"
                                            onsubmit="return confirm('Confirm that this book is being issued to this student?');">
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>">

                                            <input
                                                type="hidden"
                                                name="request_id"
                                                value="<?= e((string) $request['id']) ?>">

                                            <button
                                                type="submit"
                                                name="action"
                                                value="issue"
                                                class="btn btn-issue">
                                                Issue Book
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="secondary-text">
                                            Cannot issue
                                        </span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <p class="range">
                <?= e((string) count($issueQueue)) ?>
                of <?= e((string) $issueQueueCount) ?>
                approved requests displayed.
            </p>
        <?php endif; ?>

        <h2>Borrowing History</h2>

        <form class="filters" method="get" action="borrowings.php">
            <div class="search">
                <label for="q">Search borrowings</label>
                <input
                    type="search"
                    id="q"
                    name="q"
                    maxlength="<?= SEARCH_MAX_CHARS ?>"
                    value="<?= e($search) ?>"
                    placeholder="Student, student number, book or ISBN">
            </div>

            <div>
                <label for="status">Borrowing status</label>
                <select id="status" name="status">
                    <option value="">All statuses</option>

                    <?php foreach (BORROWING_FILTERS as $value => $label): ?>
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
                    <a class="clear" href="borrowings.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if (!$loadError): ?>
            <p class="range">
                Showing <?= e((string) $firstShown) ?>
                &ndash;
                <?= e((string) $lastShown) ?>
                of <?= e((string) $totalCount) ?> borrowing records
            </p>

            <?php if ($totalCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No matching borrowing records found.</strong>
                            Try changing the search keywords or filters.
                        <?php else: ?>
                            <strong>No borrowing records yet.</strong>
                            Issued books will appear here.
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
                                <th>Issued By</th>
                                <th>Issued Date</th>
                                <th>Due Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <?php
                                $status = (string) $row['status'];
                                $isOverdue = (
                                    $status === 'borrowed'
                                    && strtotime((string) $row['due_at']) < time()
                                );

                                $statusClass = $isOverdue
                                    ? 'status-overdue'
                                    : 'status-' . $status;

                                $statusText = $isOverdue
                                    ? 'Overdue'
                                    : ucfirst($status);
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
                                    </td>

                                    <td>
                                        <span class="primary-text">
                                            <?= e((string) $row['book_title']) ?>
                                        </span>

                                        <span class="secondary-text">
                                            <?= e((string) $row['book_author']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e((string) $row['issuer_name']) ?>
                                    </td>

                                    <td>
                                        <?= e(format_datetime($row['issued_at'])) ?>
                                    </td>

                                    <td>
                                        <?= e(format_datetime($row['due_at'])) ?>

                                        <?php if ($isOverdue): ?>
                                            <span class="secondary-text">
                                                Past due date
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($row['returned_at'] !== null): ?>
                                            <span class="secondary-text">
                                                Returned:
                                                <?= e(format_datetime($row['returned_at'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <span class="status <?= e($statusClass) ?>">
                                            <?= e($statusText) ?>
                                        </span>

                                        <?php if ($row['book_condition'] !== null): ?>
                                            <span class="secondary-text">
                                                Condition:
                                                <?= e(ucfirst((string) $row['book_condition'])) ?>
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
                                <a href="<?= e(borrowings_url($filters, $page - 1)) ?>">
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
                                    <a href="<?= e(borrowings_url($filters, $p)) ?>">
                                        <?= e((string) $p) ?>
                                    </a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(borrowings_url($filters, $page + 1)) ?>">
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