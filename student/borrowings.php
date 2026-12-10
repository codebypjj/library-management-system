<?php

declare(strict_types=1);

/**
 * Student borrowing history.
 *
 * Displays only the authenticated student's borrowing records:
 * - Currently borrowed books
 * - Overdue books
 * - Returned books
 * - Lost books
 *
 * Read-only. Students cannot modify borrowing or return records here.
 */

require_once __DIR__ . '/../includes/auth.php';

$user = require_role('student');
$studentId = (int) $user['id'];
$pdo = auth_pdo();

const BORROWINGS_PER_PAGE = 10;
const BORROWINGS_SEARCH_MAX = 100;

const BORROWING_FILTERS = [
    'all' => 'All borrowings',
    'borrowed' => 'Currently borrowed',
    'overdue' => 'Overdue',
    'returned' => 'Returned',
    'lost' => 'Lost',
];

function borrowing_e(mixed $value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function borrowing_get_string(string $key): string
{
    return isset($_GET[$key]) && is_string($_GET[$key])
        ? $_GET[$key]
        : '';
}

function borrowing_url(array $filters, int $page = 1): string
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

function borrowing_format_date(mixed $value, bool $includeTime = false): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    try {
        $date = new DateTimeImmutable((string) $value);

        return $date->format(
            $includeTime ? 'M j, Y g:i A' : 'M j, Y'
        );
    } catch (Throwable) {
        return '—';
    }
}

/* ------------------------------------------------------------------
 * Read and validate filters
 * ------------------------------------------------------------------ */

$search = trim(borrowing_get_string('q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, BORROWINGS_SEARCH_MAX);

$filter = borrowing_get_string('filter');

if (!array_key_exists($filter, BORROWING_FILTERS)) {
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

$page = $validatedPage === false ? 1 : $validatedPage;

$filters = [
    'q' => $search,
    'filter' => $filter === 'all' ? '' : $filter,
];

$hasFilters = $search !== '' || $filter !== 'all';

/* ------------------------------------------------------------------
 * Summary statistics
 * ------------------------------------------------------------------ */

$stats = [
    'borrowed' => 0,
    'overdue' => 0,
    'returned' => 0,
    'lost' => 0,
];

$rows = [];
$totalRecords = 0;
$totalPages = 1;
$loadError = false;

try {
    $statsStmt = $pdo->prepare(
        "SELECT
            COALESCE(SUM(status = 'borrowed'), 0) AS borrowed_count,
            COALESCE(SUM(status = 'borrowed' AND due_at < NOW()), 0) AS overdue_count,
            COALESCE(SUM(status = 'returned'), 0) AS returned_count,
            COALESCE(SUM(status = 'lost'), 0) AS lost_count
         FROM borrowings
         WHERE borrower_id = :student_id"
    );

    $statsStmt->execute([
        ':student_id' => $studentId,
    ]);

    $statsRow = $statsStmt->fetch(PDO::FETCH_ASSOC);

    if ($statsRow) {
        $stats = [
            'borrowed' => (int) $statsRow['borrowed_count'],
            'overdue' => (int) $statsRow['overdue_count'],
            'returned' => (int) $statsRow['returned_count'],
            'lost' => (int) $statsRow['lost_count'],
        ];
    }

    /* --------------------------------------------------------------
     * Build the student's own borrowing query
     * -------------------------------------------------------------- */

    $conditions = [
        'bw.borrower_id = :student_id',
    ];

    $params = [
        ':student_id' => $studentId,
    ];

    if ($filter === 'borrowed') {
        $conditions[] = "bw.status = 'borrowed'";
    } elseif ($filter === 'overdue') {
        $conditions[] = "bw.status = 'borrowed'";
        $conditions[] = 'bw.due_at < NOW()';
    } elseif ($filter === 'returned') {
        $conditions[] = "bw.status = 'returned'";
    } elseif ($filter === 'lost') {
        $conditions[] = "bw.status = 'lost'";
    }

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "(
            b.title LIKE :title ESCAPE '!'
            OR b.author LIKE :author ESCAPE '!'
            OR b.isbn LIKE :isbn ESCAPE '!'
        )";

        $params[':title'] = $like;
        $params[':author'] = $like;
        $params[':isbn'] = $like;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
           FROM borrowings bw
           INNER JOIN books b ON b.id = bw.book_id
           $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $countStmt->execute();

    $totalRecords = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalRecords / BORROWINGS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * BORROWINGS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            bw.id,
            bw.request_id,
            bw.book_id,
            bw.issued_at,
            bw.due_at,
            bw.status,
            b.title AS book_title,
            b.author AS book_author,
            b.isbn,
            r.returned_at,
            r.book_condition,
            r.remarks AS return_remarks,
            receiver.full_name AS received_by_name
         FROM borrowings bw
         INNER JOIN books b ON b.id = bw.book_id
         LEFT JOIN returns r ON r.borrowing_id = bw.id
         LEFT JOIN users receiver ON receiver.id = r.received_by
         $where
         ORDER BY
            CASE
                WHEN bw.status = 'borrowed' AND bw.due_at < NOW() THEN 0
                WHEN bw.status = 'borrowed' THEN 1
                WHEN bw.status = 'returned' THEN 2
                ELSE 3
            END,
            bw.issued_at DESC,
            bw.id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $listStmt->bindValue(
        ':limit',
        BORROWINGS_PER_PAGE,
        PDO::PARAM_INT
    );

    $listStmt->bindValue(
        ':offset',
        $offset,
        PDO::PARAM_INT
    );

    $listStmt->execute();

    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Student borrowing history error (student '
            . $studentId . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $totalRecords > 0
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

    <title>My Borrowings | Library Management System</title>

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
            max-width: 1150px;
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
            max-width: 1150px;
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
            margin: 24px 0 12px;
            font-size: 1.2rem;
        }

        .sub {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin: 20px 0 26px;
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

        label {
            display: block;
            margin-bottom: 5px;
            font-size: 0.88rem;
            font-weight: 650;
        }

        input,
        select {
            width: 100%;
            padding: 10px 11px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        .filter-actions {
            display: flex;
            align-items: center;
            gap: 10px;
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

        .status {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 650;
            white-space: nowrap;
        }

        .status-borrowed {
            color: var(--primary);
            background: #e8f0fb;
        }

        .status-overdue {
            color: var(--danger);
            background: var(--danger-bg);
        }

        .status-returned {
            color: var(--success);
            background: var(--success-bg);
        }

        .status-lost {
            color: var(--warning);
            background: var(--warning-bg);
        }

        .empty {
            padding: 34px 16px;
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

        .notice {
            padding: 12px 14px;
            margin: 14px 0;
            color: var(--danger);
            background: var(--danger-bg);
            border: 1px solid var(--danger);
            border-radius: 6px;
        }

        @media (max-width: 750px) {
            .stats {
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

        @media (max-width: 500px) {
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
                <span><?= borrowing_e($user['full_name'] ?? 'Student') ?> (Student)</span>

                <form method="post" action="../logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= borrowing_e(auth_csrf_token()) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <a class="back" href="dashboard.php">&larr; Back to Dashboard</a>

        <h1>My Borrowings</h1>
        <p class="sub">
            Track your borrowed books, due dates, and return history.
        </p>

        <section class="stats" aria-label="Borrowing statistics">
            <div class="stat">
                <span class="stat-label">Currently Borrowed</span>
                <span class="stat-value">
                    <?= borrowing_e($stats['borrowed']) ?>
                </span>
            </div>

            <div class="stat">
                <span class="stat-label">Overdue</span>
                <span class="stat-value">
                    <?= borrowing_e($stats['overdue']) ?>
                </span>
            </div>

            <div class="stat">
                <span class="stat-label">Returned</span>
                <span class="stat-value">
                    <?= borrowing_e($stats['returned']) ?>
                </span>
            </div>

            <div class="stat">
                <span class="stat-label">Lost</span>
                <span class="stat-value">
                    <?= borrowing_e($stats['lost']) ?>
                </span>
            </div>
        </section>

        <h2>Borrowing Records</h2>

        <form class="filters" method="get" action="borrowings.php">
            <div class="search">
                <label for="q">Search books</label>
                <input
                    type="search"
                    id="q"
                    name="q"
                    maxlength="<?= BORROWINGS_SEARCH_MAX ?>"
                    value="<?= borrowing_e($search) ?>"
                    placeholder="Book title, author, or ISBN">
            </div>

            <div>
                <label for="filter">Status</label>
                <select id="filter" name="filter">
                    <?php foreach (BORROWING_FILTERS as $value => $label): ?>
                        <option
                            value="<?= borrowing_e($value) ?>"
                            <?= $filter === $value ? 'selected' : '' ?>>
                            <?= borrowing_e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn">Apply</button>

                <?php if ($hasFilters): ?>
                    <a href="borrowings.php" class="clear">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($loadError): ?>
            <div class="notice" role="alert">
                We could not load your borrowing records. Please try again later.
            </div>

        <?php elseif (count($rows) === 0): ?>
            <div class="table-wrap">
                <div class="empty">
                    <?php if ($hasFilters): ?>
                        <strong>No matching borrowing records found.</strong>
                        Try changing your search or status filter.
                    <?php else: ?>
                        <strong>You do not have any borrowing records yet.</strong>
                        Approved and issued book requests will appear here.
                    <?php endif; ?>
                </div>
            </div>

        <?php else: ?>
            <p class="range">
                Showing <?= borrowing_e($firstShown) ?>
                &ndash;
                <?= borrowing_e($lastShown) ?>
                of <?= borrowing_e($totalRecords) ?> records
            </p>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Book</th>
                            <th>Issued Date</th>
                            <th>Due Date</th>
                            <th>Status</th>
                            <th>Return Details</th>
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

                            if ($isOverdue) {
                                $statusLabel = 'Overdue';
                                $statusClass = 'status-overdue';
                            } elseif ($status === 'borrowed') {
                                $statusLabel = 'Borrowed';
                                $statusClass = 'status-borrowed';
                            } elseif ($status === 'returned') {
                                $statusLabel = 'Returned';
                                $statusClass = 'status-returned';
                            } else {
                                $statusLabel = 'Lost';
                                $statusClass = 'status-lost';
                            }
                            ?>

                            <tr>
                                <td>
                                    <span class="book-title">
                                        <?= borrowing_e($row['book_title']) ?>
                                    </span>

                                    <span class="detail">
                                        by <?= borrowing_e($row['book_author']) ?>
                                    </span>

                                    <?php if ($row['isbn'] !== null && $row['isbn'] !== ''): ?>
                                        <span class="detail">
                                            ISBN: <?= borrowing_e($row['isbn']) ?>
                                        </span>
                                    <?php endif; ?>

                                    <span class="detail">
                                        Borrowing #<?= borrowing_e($row['id']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= borrowing_e(
                                        borrowing_format_date($row['issued_at'])
                                    ) ?>
                                </td>

                                <td>
                                    <?= borrowing_e(
                                        borrowing_format_date($row['due_at'])
                                    ) ?>

                                    <?php if ($isOverdue): ?>
                                        <span class="detail">
                                            Please return this book as soon as possible.
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="status <?= borrowing_e($statusClass) ?>">
                                        <?= borrowing_e($statusLabel) ?>
                                    </span>
                                </td>

                                <td>
                                    <?php if ($status === 'returned'): ?>
                                        <span class="detail">
                                            Returned:
                                            <?= borrowing_e(
                                                borrowing_format_date(
                                                    $row['returned_at'],
                                                    true
                                                )
                                            ) ?>
                                        </span>

                                        <span class="detail">
                                            Condition:
                                            <?= borrowing_e(
                                                ucfirst((string) ($row['book_condition'] ?? 'Not recorded'))
                                            ) ?>
                                        </span>

                                        <?php if ($row['received_by_name'] !== null): ?>
                                            <span class="detail">
                                                Received by:
                                                <?= borrowing_e($row['received_by_name']) ?>
                                            </span>
                                        <?php endif; ?>

                                        <?php if ($row['return_remarks'] !== null && $row['return_remarks'] !== ''): ?>
                                            <span class="detail">
                                                Remarks:
                                                <?= borrowing_e($row['return_remarks']) ?>
                                            </span>
                                        <?php endif; ?>

                                    <?php elseif ($status === 'lost'): ?>
                                        <span class="detail">
                                            Contact the library for assistance.
                                        </span>

                                    <?php else: ?>
                                        <span class="detail">
                                            Awaiting return.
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
                        Page <?= borrowing_e($page) ?>
                        of <?= borrowing_e($totalPages) ?>
                    </span>

                    <nav class="pages" aria-label="Pagination">
                        <?php if ($page > 1): ?>
                            <a
                                href="<?= borrowing_e(borrowing_url($filters, $page - 1)) ?>"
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
                                    <?= borrowing_e($p) ?>
                                </span>
                            <?php else: ?>
                                <a href="<?= borrowing_e(borrowing_url($filters, $p)) ?>">
                                    <?= borrowing_e($p) ?>
                                </a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>
                            <a
                                href="<?= borrowing_e(borrowing_url($filters, $page + 1)) ?>"
                                rel="next">
                                Next
                            </a>
                        <?php else: ?>
                            <span class="disabled">Next</span>
                        <?php endif; ?>
                    </nav>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>

</html>