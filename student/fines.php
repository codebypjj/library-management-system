<?php

declare(strict_types=1);

/**
 * Student fines page.
 *
 * Students can view only their own fine records.
 * This page is read-only. Payments and waivers are handled by administrators.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_role('student');
$studentId = (int) $user['id'];
$pdo = auth_pdo();

const STUDENT_FINES_PER_PAGE = 10;

const STUDENT_FINE_STATUSES = [
    'unpaid' => 'Unpaid',
    'paid' => 'Paid',
    'waived' => 'Waived',
];

const STUDENT_FINE_REASONS = [
    'overdue' => 'Overdue',
    'damaged' => 'Damaged',
    'lost' => 'Lost',
    'other' => 'Other',
];

function student_fines_e(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function student_fines_datetime(mixed $value): string
{
    if (!is_string($value) || $value === '') {
        return '—';
    }

    try {
        return (new DateTimeImmutable($value))->format('M j, Y g:i A');
    } catch (Throwable $ex) {
        return '—';
    }
}

function student_fines_amount(mixed $amount): string
{
    return 'PHP ' . number_format((float) $amount, 2);
}

function student_fines_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'fines.php' . ($query !== '' ? '?' . $query : '');
}

/* ---------------------------------------------------------------
 * Read filters
 * --------------------------------------------------------------- */

$search = isset($_GET['q']) && is_string($_GET['q'])
    ? trim($_GET['q'])
    : '';

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, 100);

$statusFilter = isset($_GET['status']) && is_string($_GET['status'])
    ? $_GET['status']
    : '';

if (!array_key_exists($statusFilter, STUDENT_FINE_STATUSES)) {
    $statusFilter = '';
}

$reasonFilter = isset($_GET['reason']) && is_string($_GET['reason'])
    ? $_GET['reason']
    : '';

if (!array_key_exists($reasonFilter, STUDENT_FINE_REASONS)) {
    $reasonFilter = '';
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
    'status' => $statusFilter,
    'reason' => $reasonFilter,
];

$hasFilters = (
    $search !== ''
    || $statusFilter !== ''
    || $reasonFilter !== ''
);

/* ---------------------------------------------------------------
 * Load summary and fine records
 * --------------------------------------------------------------- */

$summary = [
    'unpaid' => ['count' => 0, 'total' => '0.00'],
    'paid' => ['count' => 0, 'total' => '0.00'],
    'waived' => ['count' => 0, 'total' => '0.00'],
];

$rows = [];
$matchingCount = 0;
$totalPages = 1;
$loadError = false;

try {
    // Summary includes all of the signed-in student's fines.
    $summaryStmt = $pdo->prepare(
        "SELECT
            status,
            COUNT(*) AS fine_count,
            COALESCE(SUM(amount), 0) AS amount_total
         FROM fines
         WHERE borrower_id = :student_id
         GROUP BY status"
    );

    $summaryStmt->execute([':student_id' => $studentId]);

    foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($summary[$row['status']])) {
            $summary[$row['status']] = [
                'count' => (int) $row['fine_count'],
                'total' => (string) $row['amount_total'],
            ];
        }
    }

    // Every list query is restricted to the signed-in student.
    $conditions = ['f.borrower_id = :student_id'];

    $params = [
        ':student_id' => $studentId,
    ];

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "b.title LIKE :q ESCAPE '!'";
        $params[':q'] = $like;
    }

    if ($statusFilter !== '') {
        $conditions[] = 'f.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($reasonFilter !== '') {
        $conditions[] = 'f.reason = :reason';
        $params[':reason'] = $reasonFilter;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $from = "
        FROM fines f
        INNER JOIN borrowings bw ON bw.id = f.borrowing_id
        INNER JOIN books b ON b.id = bw.book_id
    ";

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) $from $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue(
            $name,
            $value,
            is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR
        );
    }

    $countStmt->execute();

    $matchingCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($matchingCount / STUDENT_FINES_PER_PAGE)
    );

    $page = min($page, $totalPages);

    $offset = ($page - 1) * STUDENT_FINES_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            f.id,
            f.reason,
            f.amount,
            f.status,
            f.assessed_at,
            f.paid_at,
            f.remarks,
            b.title AS book_title,
            bw.issued_at,
            bw.due_at
         $from
         $where
         ORDER BY
            (f.status = 'unpaid') DESC,
            f.assessed_at DESC,
            f.id DESC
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
        STUDENT_FINES_PER_PAGE,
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
        'Student fines error (user '
            . $studentId
            . '): '
            . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $matchingCount > 0
    ? (($page - 1) * STUDENT_FINES_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

/* ---------------------------------------------------------------
 * Render page
 * --------------------------------------------------------------- */

ui_page_start([
    'title' => 'My Fines',
    'subtitle' => 'View your library fines and outstanding balances.',
    'role' => 'student',
    'active' => 'fines',
    'user' => $user,
    'extra_css' => '
        .fine-remarks {
            white-space: pre-line;
            word-break: break-word;
            min-width: 160px;
        }

        .fine-amount {
            white-space: nowrap;
            font-weight: 600;
        }

        .fine-note {
            margin-bottom: 18px;
        }
    ',
]);

?>

<?php if ($loadError): ?>

    <div class="notice error" role="alert">
        We could not load your fines right now. Please try again later.
    </div>

<?php else: ?>

    <div class="stats-grid cols-4">

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Fines</span>
                <span class="stat-icon tone-blue">
                    <?= ui_icon('coins') ?>
                </span>
            </div>

            <p class="stat-value">
                <?= student_fines_e(
                    (string) array_sum(
                        array_column($summary, 'count')
                    )
                ) ?>
            </p>

            <p class="stat-note">
                All recorded fines
            </p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Unpaid</span>
                <span class="stat-icon tone-red">
                    <?= ui_icon('alert') ?>
                </span>
            </div>

            <p class="stat-value">
                <?= student_fines_e(
                    (string) $summary['unpaid']['count']
                ) ?>
            </p>

            <p class="stat-note">
                Outstanding:
                <?= student_fines_e(
                    student_fines_amount($summary['unpaid']['total'])
                ) ?>
            </p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Paid</span>
                <span class="stat-icon tone-green">
                    <?= ui_icon('check') ?>
                </span>
            </div>

            <p class="stat-value">
                <?= student_fines_e(
                    (string) $summary['paid']['count']
                ) ?>
            </p>

            <p class="stat-note">
                Paid:
                <?= student_fines_e(
                    student_fines_amount($summary['paid']['total'])
                ) ?>
            </p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Waived</span>
                <span class="stat-icon tone-purple">
                    <?= ui_icon('x') ?>
                </span>
            </div>

            <p class="stat-value">
                <?= student_fines_e(
                    (string) $summary['waived']['count']
                ) ?>
            </p>

            <p class="stat-note">
                Waived:
                <?= student_fines_e(
                    student_fines_amount($summary['waived']['total'])
                ) ?>
            </p>
        </article>

    </div>

    <div class="section-heading">
        <h2>Fine Records</h2>
    </div>

    <p class="section-note fine-note">
        Unpaid fines are outstanding balances. Contact the library
        administrator for payment or waiver assistance.
    </p>

    <form class="filters" method="get" action="fines.php">

        <div class="search">
            <label for="q">Search by book</label>

            <input
                type="search"
                id="q"
                name="q"
                maxlength="100"
                value="<?= student_fines_e($search) ?>"
                placeholder="Enter book title">
        </div>

        <div>
            <label for="status">Status</label>

            <select id="status" name="status">
                <option value="">All statuses</option>

                <?php foreach (STUDENT_FINE_STATUSES as $value => $label): ?>
                    <option
                        value="<?= student_fines_e($value) ?>"
                        <?= $statusFilter === $value ? 'selected' : '' ?>>
                        <?= student_fines_e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <label for="reason">Reason</label>

            <select id="reason" name="reason">
                <option value="">All reasons</option>

                <?php foreach (STUDENT_FINE_REASONS as $value => $label): ?>
                    <option
                        value="<?= student_fines_e($value) ?>"
                        <?= $reasonFilter === $value ? 'selected' : '' ?>>
                        <?= student_fines_e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="actions">
            <button type="submit" class="btn">
                Apply Filters
            </button>

            <?php if ($hasFilters): ?>
                <a class="clear" href="fines.php">
                    Clear
                </a>
            <?php endif; ?>
        </div>

    </form>

    <p class="counts">
        Matching fines:
        <strong><?= student_fines_e((string) $matchingCount) ?></strong>
    </p>

    <?php if ($matchingCount === 0): ?>

        <div class="table-wrap">
            <div class="empty">
                <strong>
                    <?= $hasFilters
                        ? 'No fines match your filters.'
                        : 'You currently have no recorded fines.' ?>
                </strong>

                <p>
                    <?= $hasFilters
                        ? 'Try changing your search or filters.'
                        : 'Any fines issued by the library will appear here.' ?>
                </p>
            </div>
        </div>

    <?php else: ?>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Book</th>
                        <th>Reason</th>
                        <th>Amount</th>
                        <th>Assessed</th>
                        <th>Status</th>
                        <th>Payment Date</th>
                        <th>Remarks</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($rows as $row): ?>

                        <?php
                        $reasonLabel = STUDENT_FINE_REASONS[$row['reason']] ?? ucfirst((string) $row['reason']);
                        ?>

                        <tr>
                            <td data-label="Book" class="title">
                                <?= student_fines_e($row['book_title']) ?>
                            </td>

                            <td data-label="Reason">
                                <?= student_fines_e($reasonLabel) ?>
                            </td>

                            <td data-label="Amount" class="fine-amount">
                                <?= student_fines_e(
                                    student_fines_amount($row['amount'])
                                ) ?>
                            </td>

                            <td data-label="Assessed">
                                <?= student_fines_e(
                                    student_fines_datetime($row['assessed_at'])
                                ) ?>
                            </td>

                            <td data-label="Status">
                                <?= ui_badge((string) $row['status']) ?>
                            </td>

                            <td data-label="Payment Date">
                                <?= student_fines_e(
                                    student_fines_datetime($row['paid_at'])
                                ) ?>
                            </td>

                            <td data-label="Remarks" class="fine-remarks">
                                <?php if (
                                    $row['remarks'] !== null
                                    && $row['remarks'] !== ''
                                ): ?>
                                    <?= student_fines_e($row['remarks']) ?>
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

            <span class="range">
                Showing
                <?= student_fines_e((string) $firstShown) ?>&ndash;<?= student_fines_e((string) $lastShown) ?>
                of
                <?= student_fines_e((string) $matchingCount) ?>
            </span>

            <?php if ($totalPages > 1): ?>

                <nav class="pages" aria-label="Fine records pagination">

                    <?php if ($page > 1): ?>
                        <a href="<?= student_fines_e(
                                        student_fines_url($filters, $page - 1)
                                    ) ?>" rel="prev">
                            Previous
                        </a>
                    <?php else: ?>
                        <span class="disabled">Previous</span>
                    <?php endif; ?>

                    <?php for (
                        $p = max(1, $page - 2);
                        $p <= min($totalPages, $page + 2);
                        $p++
                    ): ?>

                        <?php if ($p === $page): ?>
                            <span class="current" aria-current="page">
                                <?= student_fines_e((string) $p) ?>
                            </span>
                        <?php else: ?>
                            <a href="<?= student_fines_e(
                                            student_fines_url($filters, $p)
                                        ) ?>">
                                <?= student_fines_e((string) $p) ?>
                            </a>
                        <?php endif; ?>

                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="<?= student_fines_e(
                                        student_fines_url($filters, $page + 1)
                                    ) ?>" rel="next">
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