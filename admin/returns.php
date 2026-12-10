<?php

declare(strict_types=1);

/**
 * Admin return management.
 *
 * - Lists currently borrowed books.
 * - Processes good or damaged returns.
 * - Updates borrowing status and inserts a return record atomically.
 * - Restocks only books returned in good condition.
 * - Displays recent return history.
 */

require_once __DIR__ . '/../includes/auth.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const RETURNS_PER_PAGE = 10;
const RETURN_SEARCH_MAX = 100;
const RETURN_REMARKS_MAX = 1000;

const RETURN_FILTERS = [
    'all' => 'All active borrowings',
    'overdue' => 'Overdue',
    'due_soon' => 'Due soon',
];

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

function parse_positive_id(mixed $value): ?int
{
    if (!is_string($value) || $value === '' || !ctype_digit($value)) {
        return null;
    }

    if (strlen($value) > 10) {
        return null;
    }

    $id = (int) $value;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

function returns_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'returns.php' . ($query !== '' ? '?' . $query : '');
}

function format_return_datetime(mixed $value): string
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

/**
 * Process one return.
 *
 * Good books are restored to available inventory.
 * Damaged books remain unavailable until an administrator adjusts
 * the book's inventory after assessing the damage.
 */
function process_book_return(
    PDO $pdo,
    int $borrowingId,
    int $adminId,
    string $condition,
    ?string $remarks
): array {
    if (!in_array($condition, ['good', 'damaged'], true)) {
        return [
            'success' => false,
            'message' => 'Select a valid book condition.'
        ];
    }

    try {
        $pdo->beginTransaction();

        // Lock the borrowing record to prevent duplicate returns.
        $borrowingStmt = $pdo->prepare(
            "SELECT id, borrower_id, book_id, status
               FROM borrowings
              WHERE id = :borrowing_id
              FOR UPDATE"
        );

        $borrowingStmt->execute([
            ':borrowing_id' => $borrowingId
        ]);

        $borrowing = $borrowingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$borrowing) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The borrowing record could not be found.'
            ];
        }

        if ($borrowing['status'] !== 'borrowed') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This borrowing has already been returned or is no longer active.'
            ];
        }

        // Lock the corresponding book before changing inventory.
        $bookStmt = $pdo->prepare(
            "SELECT id, title, total_copies, available_copies
               FROM books
              WHERE id = :book_id
              FOR UPDATE"
        );

        $bookStmt->execute([
            ':book_id' => (int) $borrowing['book_id']
        ]);

        $book = $bookStmt->fetch(PDO::FETCH_ASSOC);

        if (!$book) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The associated book record could not be found.'
            ];
        }

        /*
         * Only good-condition books return to available inventory.
         * The conditional update protects the available/total constraint.
         */
        if ($condition === 'good') {
            $inventoryStmt = $pdo->prepare(
                "UPDATE books
                    SET available_copies = available_copies + 1
                  WHERE id = :book_id
                    AND available_copies < total_copies"
            );

            $inventoryStmt->execute([
                ':book_id' => (int) $borrowing['book_id']
            ]);

            if ($inventoryStmt->rowCount() !== 1) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'Inventory could not be updated safely. Please review this book record before processing the return.'
                ];
            }
        }

        // Create the return record.
        $returnStmt = $pdo->prepare(
            "INSERT INTO returns (
                borrowing_id,
                received_by,
                returned_at,
                book_condition,
                remarks
            ) VALUES (
                :borrowing_id,
                :received_by,
                NOW(),
                :book_condition,
                :remarks
            )"
        );

        $returnStmt->execute([
            ':borrowing_id' => $borrowingId,
            ':received_by' => $adminId,
            ':book_condition' => $condition,
            ':remarks' => $remarks
        ]);

        // Mark the borrowing as returned.
        $updateStmt = $pdo->prepare(
            "UPDATE borrowings
                SET status = 'returned'
              WHERE id = :borrowing_id
                AND status = 'borrowed'"
        );

        $updateStmt->execute([
            ':borrowing_id' => $borrowingId
        ]);

        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException(
                'The borrowing status could not be updated.'
            );
        }

        $pdo->commit();

        if ($condition === 'good') {
            return [
                'success' => true,
                'message' => 'Return processed successfully. '
                    . (string) $book['title']
                    . ' has been restored to available inventory.'
            ];
        }

        return [
            'success' => true,
            'message' => 'Return processed successfully. '
                . (string) $book['title']
                . ' was recorded as damaged and was not added to available inventory.'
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

$search = mb_substr($search, 0, RETURN_SEARCH_MAX);

$filter = get_string('filter');

if (!array_key_exists($filter, RETURN_FILTERS)) {
    $filter = 'all';
}

$rawPage = $_GET['page'] ?? 1;

$validatedPage = (
    is_string($rawPage) || is_int($rawPage)
)
    ? filter_var(
        $rawPage,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$page = ($validatedPage === false) ? 1 : $validatedPage;

$filters = [
    'q' => $search,
    'filter' => $filter === 'all' ? '' : $filter
];

$hasFilters = ($search !== '' || $filter !== 'all');

$csrfToken = auth_csrf_token();

/* ------------------------------------------------------------------
 * Handle return submission
 * ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $rawBorrowingId = $_POST['borrowing_id'] ?? null;
    $condition = $_POST['book_condition'] ?? null;
    $rawRemarks = $_POST['remarks'] ?? '';

    $result = [
        'success' => false,
        'message' => 'Invalid return request.'
    ];

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $result['message'] = 'Your form session is invalid or has expired. Please try again.';
    } elseif (($borrowingId = parse_positive_id($rawBorrowingId)) === null) {
        $result['message'] = 'Invalid borrowing record.';
    } elseif (
        !is_string($condition)
        || !in_array($condition, ['good', 'damaged'], true)
    ) {
        $result['message'] = 'Select a valid book condition.';
    } elseif (!is_string($rawRemarks)) {
        $result['message'] = 'Invalid remarks.';
    } elseif (!mb_check_encoding($rawRemarks, 'UTF-8')) {
        $result['message'] = 'Remarks contain invalid text.';
    } elseif (mb_strlen($rawRemarks) > RETURN_REMARKS_MAX) {
        $result['message'] = 'Remarks must not exceed '
            . RETURN_REMARKS_MAX
            . ' characters.';
    } else {
        $remarks = trim($rawRemarks);
        $remarks = ($remarks === '') ? null : $remarks;

        try {
            $result = process_book_return(
                $pdo,
                $borrowingId,
                (int) $admin['id'],
                $condition,
                $remarks
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1213 || $driverCode === 1205) {
                $result['message'] = 'The system is busy processing another transaction. Please try again.';
            } elseif ($driverCode === 1062) {
                $result['message'] = 'This borrowing already has a return record.';
            } else {
                error_log(
                    'Return processing error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] = 'The return could not be processed. Please try again later.';
            }
        } catch (Throwable $ex) {
            error_log(
                'Return processing error (admin '
                    . $admin['id'] . '): ' . $ex->getMessage()
            );

            $result['message'] = 'The return could not be processed. Please try again later.';
        }
    }

    if ($result['success']) {
        $_SESSION['flash_success'] = $result['message'];
    } else {
        $_SESSION['flash_error'] = $result['message'];
    }

    header(
        'Location: ' . returns_url($filters, $page),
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
 * Load active borrowings
 * ------------------------------------------------------------------ */

$activeRows = [];
$activeCount = 0;
$activePages = 1;
$activeLoadError = false;

try {
    $conditions = ["bw.status = 'borrowed'"];
    $params = [];

    if ($filter === 'overdue') {
        $conditions[] = 'bw.due_at < NOW()';
    } elseif ($filter === 'due_soon') {
        $conditions[] = 'bw.due_at >= NOW()';
        $conditions[] = 'bw.due_at <= DATE_ADD(NOW(), INTERVAL 3 DAY)';
    }

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "(
            u.full_name LIKE :student_name
            OR u.student_number LIKE :student_number
            OR b.title LIKE :book_title
            OR b.author LIKE :book_author
            OR b.isbn LIKE :isbn
        )";

        $params = [
            ':student_name' => $like,
            ':student_number' => $like,
            ':book_title' => $like,
            ':book_author' => $like,
            ':isbn' => $like
        ];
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
    $activeCount = (int) $countStmt->fetchColumn();

    $activePages = max(
        1,
        (int) ceil($activeCount / RETURNS_PER_PAGE)
    );

    $page = min($page, $activePages);
    $offset = ($page - 1) * RETURNS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            bw.id,
            bw.borrower_id,
            bw.book_id,
            bw.issued_at,
            bw.due_at,
            u.full_name AS student_name,
            u.student_number,
            b.title AS book_title,
            b.author AS book_author
         FROM borrowings bw
         INNER JOIN users u ON u.id = bw.borrower_id
         INNER JOIN books b ON b.id = bw.book_id
         $where
         ORDER BY
            CASE WHEN bw.due_at < NOW() THEN 0 ELSE 1 END,
            bw.due_at ASC,
            bw.id ASC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(':limit', RETURNS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);

    $listStmt->execute();
    $activeRows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Active returns list error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $activeLoadError = true;
}

/* ------------------------------------------------------------------
 * Load recent return history
 * ------------------------------------------------------------------ */

$returnHistory = [];
$historyLoadError = false;

try {
    $historyStmt = $pdo->query(
        "SELECT
            r.id,
            r.borrowing_id,
            r.returned_at,
            r.book_condition,
            r.remarks,
            bw.borrower_id,
            bw.book_id,
            u.full_name AS student_name,
            u.student_number,
            b.title AS book_title,
            receiver.full_name AS received_by_name
         FROM returns r
         INNER JOIN borrowings bw ON bw.id = r.borrowing_id
         INNER JOIN users u ON u.id = bw.borrower_id
         INNER JOIN books b ON b.id = bw.book_id
         INNER JOIN users receiver ON receiver.id = r.received_by
         ORDER BY r.returned_at DESC, r.id DESC
         LIMIT 10"
    );

    $returnHistory = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Return history error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $historyLoadError = true;
}

$firstShown = $activeCount > 0
    ? (($page - 1) * RETURNS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($activeRows) - 1
    : 0;

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Returns | Library Management System</title>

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

        .filters label,
        .return-form label {
            display: block;
            margin-bottom: 4px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .filters input,
        .filters select,
        .return-form select,
        .return-form textarea {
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

        .btn-return {
            background: var(--success);
        }

        .clear {
            color: var(--primary);
            font-size: 0.95rem;
            white-space: nowrap;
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

        .status-overdue {
            color: #a12622;
            background: #fdecea;
        }

        .status-good {
            color: #17633f;
            background: #e4f5eb;
        }

        .status-damaged {
            color: #875400;
            background: #fff4d6;
        }

        .return-form {
            min-width: 210px;
            display: grid;
            gap: 8px;
        }

        .return-form textarea {
            min-height: 58px;
            resize: vertical;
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

        <h1>Book Returns</h1>
        <p class="sub">
            Process returned books and record their condition.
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

        <h2>Active Borrowings</h2>

        <p class="section-note">
            Select the book's condition when processing a return.
            Damaged books are recorded but are not restored to available stock.
        </p>

        <form class="filters" method="get" action="returns.php">
            <div class="search">
                <label for="q">Search active borrowings</label>
                <input
                    type="search"
                    id="q"
                    name="q"
                    maxlength="<?= RETURN_SEARCH_MAX ?>"
                    value="<?= e($search) ?>"
                    placeholder="Student, student number, book or ISBN">
            </div>

            <div>
                <label for="filter">Due status</label>
                <select id="filter" name="filter">
                    <?php foreach (RETURN_FILTERS as $value => $label): ?>
                        <option
                            value="<?= e($value) ?>"
                            <?= $filter === $value ? 'selected' : '' ?>>
                            <?= e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn">Apply</button>

                <?php if ($hasFilters): ?>
                    <a class="clear" href="returns.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($activeLoadError): ?>
            <div class="notice error" role="alert">
                We could not load active borrowing records. Please try again later.
            </div>

        <?php elseif (count($activeRows) === 0): ?>
            <div class="table-wrap">
                <div class="empty">
                    <?php if ($hasFilters): ?>
                        <strong>No matching active borrowings found.</strong>
                        Try changing your search or filter.
                    <?php else: ?>
                        <strong>No books are currently borrowed.</strong>
                        Active borrowings will appear here.
                    <?php endif; ?>
                </div>
            </div>

        <?php else: ?>
            <p class="range">
                Showing <?= e((string) $firstShown) ?>
                &ndash;
                <?= e((string) $lastShown) ?>
                of <?= e((string) $activeCount) ?> active borrowings
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Book</th>
                            <th>Issued Date</th>
                            <th>Due Date</th>
                            <th>Process Return</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($activeRows as $row): ?>
                            <?php
                            $isOverdue = (
                                strtotime((string) $row['due_at']) < time()
                            );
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
                                    <?= e(format_return_datetime($row['issued_at'])) ?>
                                </td>

                                <td>
                                    <?= e(format_return_datetime($row['due_at'])) ?>

                                    <?php if ($isOverdue): ?>
                                        <span class="status status-overdue">
                                            Overdue
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <form
                                        class="return-form"
                                        method="post"
                                        action="<?= e(returns_url($filters, $page)) ?>"
                                        onsubmit="return confirm('Confirm that you received this book and want to process the return?');">
                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= e($csrfToken) ?>">

                                        <input
                                            type="hidden"
                                            name="borrowing_id"
                                            value="<?= e((string) $row['id']) ?>">

                                        <div>
                                            <label for="condition-<?= e((string) $row['id']) ?>">
                                                Book condition
                                            </label>

                                            <select
                                                id="condition-<?= e((string) $row['id']) ?>"
                                                name="book_condition"
                                                required>
                                                <option value="good">
                                                    Good
                                                </option>
                                                <option value="damaged">
                                                    Damaged
                                                </option>
                                            </select>
                                        </div>

                                        <div>
                                            <label for="remarks-<?= e((string) $row['id']) ?>">
                                                Remarks (optional)
                                            </label>

                                            <textarea
                                                id="remarks-<?= e((string) $row['id']) ?>"
                                                name="remarks"
                                                maxlength="<?= RETURN_REMARKS_MAX ?>"
                                                placeholder="Condition notes..."></textarea>
                                        </div>

                                        <button
                                            type="submit"
                                            class="btn btn-return">
                                            Process Return
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($activePages > 1): ?>
                <div class="pager">
                    <span class="range">
                        Page <?= e((string) $page) ?>
                        of <?= e((string) $activePages) ?>
                    </span>

                    <nav class="pages" aria-label="Pagination">
                        <?php if ($page > 1): ?>
                            <a href="<?= e(returns_url($filters, $page - 1)) ?>">
                                Previous
                            </a>
                        <?php else: ?>
                            <span class="disabled">Previous</span>
                        <?php endif; ?>

                        <?php
                        $startPage = max(1, $page - 2);
                        $endPage = min($activePages, $page + 2);
                        ?>

                        <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                            <?php if ($p === $page): ?>
                                <span class="current" aria-current="page">
                                    <?= e((string) $p) ?>
                                </span>
                            <?php else: ?>
                                <a href="<?= e(returns_url($filters, $p)) ?>">
                                    <?= e((string) $p) ?>
                                </a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($page < $activePages): ?>
                            <a href="<?= e(returns_url($filters, $page + 1)) ?>">
                                Next
                            </a>
                        <?php else: ?>
                            <span class="disabled">Next</span>
                        <?php endif; ?>
                    </nav>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <h2>Recent Return History</h2>

        <p class="section-note">
            The ten most recently processed returns.
        </p>

        <?php if ($historyLoadError): ?>
            <div class="notice error" role="alert">
                We could not load return history. Please try again later.
            </div>

        <?php elseif (count($returnHistory) === 0): ?>
            <div class="table-wrap">
                <div class="empty">
                    <strong>No return records yet.</strong>
                    Processed returns will appear here.
                </div>
            </div>

        <?php else: ?>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Book</th>
                            <th>Returned At</th>
                            <th>Condition</th>
                            <th>Received By</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($returnHistory as $return): ?>
                            <?php
                            $condition = (string) $return['book_condition'];
                            $conditionClass = $condition === 'good'
                                ? 'status-good'
                                : 'status-damaged';
                            ?>

                            <tr>
                                <td>
                                    <span class="primary-text">
                                        <?= e((string) $return['student_name']) ?>
                                    </span>

                                    <span class="secondary-text">
                                        Student No:
                                        <?= $return['student_number'] !== null
                                            ? e((string) $return['student_number'])
                                            : '—' ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e((string) $return['book_title']) ?>
                                </td>

                                <td>
                                    <?= e(format_return_datetime($return['returned_at'])) ?>
                                </td>

                                <td>
                                    <span class="status <?= e($conditionClass) ?>">
                                        <?= e(ucfirst($condition)) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= e((string) $return['received_by_name']) ?>
                                </td>

                                <td>
                                    <?= $return['remarks'] !== null
                                        && $return['remarks'] !== ''
                                        ? e((string) $return['remarks'])
                                        : '—' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>