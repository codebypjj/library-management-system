<?php

declare(strict_types=1);

/**
 * Admin fine management.
 *
 * - Lists fines with search, status/reason filters and pagination.
 * - Marks an unpaid fine as paid (records paid_at).
 * - Waives an unpaid fine (a reason is required and appended to the
 *   existing remarks; existing remarks are never overwritten).
 * - Paid and waived fines are final and cannot be changed again.
 *
 * Fines are not issued from this page yet. Nothing here calculates amounts.
 *
 * Every state change is a POST with the session CSRF token, runs in a
 * transaction on a row locked with FOR UPDATE, updates only rows that are
 * still 'unpaid', and ends with Post/Redirect/Get.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const FINES_PER_PAGE = 10;
const FINE_SEARCH_MAX = 100;
const FINE_REASON_MAX = 1000;   // same limit returns.php uses for remarks

// fines.status and fines.reason ENUM values and how they are shown.
const FINE_STATUSES = [
    'unpaid' => 'Unpaid',
    'paid' => 'Paid',
    'waived' => 'Waived',
];

const FINE_REASONS = [
    'overdue' => 'Overdue',
    'damaged' => 'Damaged',
    'lost' => 'Lost',
    'other' => 'Other',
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

function fines_url(array $filters, int $page = 1): string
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

/** fines.amount is DECIMAL(10,2): display only, never used for arithmetic here. */
function format_fine_amount(mixed $amount): string
{
    return 'PHP ' . number_format((float) $amount, 2);
}

function format_fine_datetime(mixed $value): string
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

/**
 * Validate a waiver reason. Returns [cleaned reason, error message].
 *
 * @return array{0: string, 1: string}
 */
function validate_waiver_reason(mixed $raw): array
{
    if (!is_string($raw)) {
        return ['', 'Please enter a reason for waiving this fine.'];
    }

    if (!mb_check_encoding($raw, 'UTF-8')) {
        return ['', 'The reason contains invalid characters.'];
    }

    $reason = trim($raw);

    if ($reason === '') {
        return ['', 'Please enter a reason for waiving this fine.'];
    }

    if (mb_strlen($reason) > FINE_REASON_MAX) {
        return ['', 'The reason must not exceed ' . FINE_REASON_MAX . ' characters.'];
    }

    if (preg_match('/\p{C}/u', $reason) === 1) {
        return ['', 'The reason contains invalid characters.'];
    }

    return [$reason, ''];
}

/**
 * Mark one unpaid fine as paid.
 *
 * The row is locked FOR UPDATE, so two admins cannot settle it at once, and
 * the UPDATE only matches a row that is still 'unpaid'.
 *
 * @return array{success: bool, message: string}
 */
function mark_fine_paid(PDO $pdo, int $fineId): array
{
    try {
        $pdo->beginTransaction();

        $lock = $pdo->prepare(
            "SELECT status, amount
               FROM fines
              WHERE id = :fine_id
              FOR UPDATE"
        );
        $lock->execute([':fine_id' => $fineId]);
        $fine = $lock->fetch(PDO::FETCH_ASSOC);

        if (!$fine) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The fine record could not be found.',
            ];
        }

        if ($fine['status'] !== 'unpaid') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This fine is already ' . (string) $fine['status']
                    . ' and cannot be changed.',
            ];
        }

        $update = $pdo->prepare(
            "UPDATE fines
                SET status = 'paid',
                    paid_at = NOW()
              WHERE id = :fine_id
                AND status = 'unpaid'"
        );
        $update->execute([':fine_id' => $fineId]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The fine status could not be updated.');
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Fine of ' . format_fine_amount($fine['amount'])
                . ' was marked as paid.',
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/**
 * Waive one unpaid fine.
 *
 * The reason is appended to the existing remarks on a new line (CONCAT_WS
 * skips empty remarks), so earlier remarks are preserved. paid_at stays NULL:
 * the table has no waived timestamp, so the waive date is recorded in the
 * remarks text instead.
 *
 * @return array{success: bool, message: string}
 */
function waive_fine(PDO $pdo, int $fineId, string $reason): array
{
    try {
        $pdo->beginTransaction();

        $lock = $pdo->prepare(
            "SELECT status, amount
               FROM fines
              WHERE id = :fine_id
              FOR UPDATE"
        );
        $lock->execute([':fine_id' => $fineId]);
        $fine = $lock->fetch(PDO::FETCH_ASSOC);

        if (!$fine) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The fine record could not be found.',
            ];
        }

        if ($fine['status'] !== 'unpaid') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'This fine is already ' . (string) $fine['status']
                    . ' and cannot be changed.',
            ];
        }

        $update = $pdo->prepare(
            "UPDATE fines
                SET status = 'waived',
                    remarks = CONCAT_WS(
                        CHAR(10),
                        NULLIF(remarks, ''),
                        CONCAT('Waived on ', DATE_FORMAT(NOW(), '%Y-%m-%d'), ': ', :reason)
                    )
              WHERE id = :fine_id
                AND status = 'unpaid'"
        );
        $update->execute([
            ':reason' => $reason,
            ':fine_id' => $fineId,
        ]);

        if ($update->rowCount() !== 1) {
            throw new RuntimeException('The fine status could not be updated.');
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Fine of ' . format_fine_amount($fine['amount'])
                . ' was waived.',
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

$search = mb_substr($search, 0, FINE_SEARCH_MAX);

$statusFilter = get_string('status');

if (!array_key_exists($statusFilter, FINE_STATUSES)) {
    $statusFilter = '';
}

$reasonFilter = get_string('reason');

if (!array_key_exists($reasonFilter, FINE_REASONS)) {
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

$page = ($validatedPage === false) ? 1 : $validatedPage;

$filters = [
    'q' => $search,
    'status' => $statusFilter,
    'reason' => $reasonFilter,
];

$hasFilters = ($search !== '' || $statusFilter !== '' || $reasonFilter !== '');

$csrfToken = auth_csrf_token();

/* ------------------------------------------------------------------
 * Handle mark-paid / waive submissions
 * ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $action = $_POST['action'] ?? null;

    $result = [
        'success' => false,
        'message' => 'Invalid fine request.',
    ];

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $result['message'] = 'Your form session is invalid or has expired. Please try again.';
    } elseif (!is_string($action) || !in_array($action, ['pay', 'waive'], true)) {
        $result['message'] = 'Invalid fine request.';
    } elseif (($fineId = parse_positive_id($_POST['fine_id'] ?? null)) === null) {
        $result['message'] = 'Invalid fine record.';
    } else {
        $reason = '';
        $reasonError = '';

        if ($action === 'waive') {
            [$reason, $reasonError] = validate_waiver_reason($_POST['reason'] ?? null);
        }

        if ($reasonError !== '') {
            $result['message'] = $reasonError;
        } else {
            try {
                $result = ($action === 'pay')
                    ? mark_fine_paid($pdo, $fineId)
                    : waive_fine($pdo, $fineId, $reason);
            } catch (PDOException $ex) {
                $driverCode = isset($ex->errorInfo[1])
                    ? (int) $ex->errorInfo[1]
                    : 0;

                if ($driverCode === 1213 || $driverCode === 1205) {
                    $result['message'] = 'The system is busy processing another transaction. Please try again.';
                } else {
                    error_log(
                        'Fine update error (admin '
                            . $admin['id'] . '): ' . $ex->getMessage()
                    );

                    $result['message'] = 'The fine could not be updated. Please try again later.';
                }
            } catch (Throwable $ex) {
                error_log(
                    'Fine update error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] = 'The fine could not be updated. Please try again later.';
            }
        }
    }

    if ($result['success']) {
        $_SESSION['flash_success'] = $result['message'];
    } else {
        $_SESSION['flash_error'] = $result['message'];
    }

    header(
        'Location: ' . fines_url($filters, $page),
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
 * Summary by status (all fines, unfiltered)
 * ------------------------------------------------------------------ */

$summary = [];

foreach (array_keys(FINE_STATUSES) as $statusKey) {
    $summary[$statusKey] = ['count' => 0, 'total' => '0.00'];
}

$summaryLoadError = false;

try {
    $summaryStmt = $pdo->query(
        "SELECT status,
                COUNT(*) AS fine_count,
                COALESCE(SUM(amount), 0) AS amount_total
           FROM fines
          GROUP BY status"
    );

    foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset($summary[$row['status']])) {
            $summary[$row['status']] = [
                'count' => (int) $row['fine_count'],
                'total' => (string) $row['amount_total'],
            ];
        }
    }
} catch (Throwable $ex) {
    error_log(
        'Fine summary error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $summaryLoadError = true;
}

$allFinesCount = 0;
$allFinesTotal = 0.0;

foreach ($summary as $bucket) {
    $allFinesCount += $bucket['count'];
    $allFinesTotal += (float) $bucket['total'];
}

/* ------------------------------------------------------------------
 * Load fines
 * ------------------------------------------------------------------ */

$rows = [];
$matchingCount = 0;
$totalPages = 1;
$loadError = false;

try {
    // Only fixed SQL fragments are added; every value is bound.
    $conditions = [];
    $params = [];

    if ($search !== '') {
        $like = '%' . str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            $search
        ) . '%';

        $conditions[] = "(u.full_name LIKE :q_name ESCAPE '!'
                          OR u.student_number LIKE :q_number ESCAPE '!'
                          OR b.title LIKE :q_title ESCAPE '!')";
        $params[':q_name'] = $like;
        $params[':q_number'] = $like;
        $params[':q_title'] = $like;
    }

    if ($statusFilter !== '') {
        $conditions[] = 'f.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($reasonFilter !== '') {
        $conditions[] = 'f.reason = :reason';
        $params[':reason'] = $reasonFilter;
    }

    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    $from = "FROM fines f
             JOIN users u ON u.id = f.borrower_id
             JOIN borrowings bw ON bw.id = f.borrowing_id
             JOIN books b ON b.id = bw.book_id";

    $countStmt = $pdo->prepare("SELECT COUNT(*) $from $where");

    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $countStmt->execute();
    $matchingCount = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($matchingCount / FINES_PER_PAGE));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * FINES_PER_PAGE;

    // Unpaid fines first (they need action), then newest first.
    $listStmt = $pdo->prepare(
        "SELECT f.id, f.reason, f.amount, f.status, f.assessed_at, f.paid_at,
                f.remarks,
                u.full_name AS student_name, u.student_number,
                b.title AS book_title,
                bw.id AS borrowing_id
           $from
           $where
          ORDER BY (f.status = 'unpaid') DESC, f.assessed_at DESC, f.id DESC
          LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(':limit', FINES_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Fine list error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $matchingCount > 0
    ? (($page - 1) * FINES_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

ui_page_start([
    'title'     => 'Fines',
    'subtitle'  => 'Review fines, record payments and waive charges.',
    'role'      => 'admin',
    'active'    => 'fines',
    'user'      => $admin,
    'extra_css' => '
        .page .fine-remarks { white-space: pre-line; word-break: break-word; min-width: 160px; }
        .page .fine-actions { display: flex; flex-direction: column; gap: 8px; min-width: 190px; }
        .page .fine-actions form { margin: 0; display: flex; gap: 6px; align-items: center; }
        .page .fine-actions input[type="text"] { flex: 1; min-width: 0; }
        .page td.fine-amount { white-space: nowrap; font-weight: 600; }
    ',
]);
?>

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

<?php if ($summaryLoadError): ?>
    <div class="notice error" role="alert">
        We could not load the fine summary. Please try again later.
    </div>
<?php else: ?>
    <div class="stats-grid cols-4">
        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">All Fines</span>
                <span class="stat-icon tone-blue"><?= ui_icon('coins') ?></span>
            </div>
            <p class="stat-value"><?= e((string) $allFinesCount) ?></p>
            <p class="stat-note">Total: <?= e(format_fine_amount($allFinesTotal)) ?></p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Unpaid</span>
                <span class="stat-icon tone-<?= $summary['unpaid']['count'] > 0 ? 'red' : 'green' ?>"><?= ui_icon('alert') ?></span>
            </div>
            <p class="stat-value"><?= e((string) $summary['unpaid']['count']) ?></p>
            <p class="stat-note">Outstanding: <?= e(format_fine_amount($summary['unpaid']['total'])) ?></p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Paid</span>
                <span class="stat-icon tone-green"><?= ui_icon('check') ?></span>
            </div>
            <p class="stat-value"><?= e((string) $summary['paid']['count']) ?></p>
            <p class="stat-note">Collected: <?= e(format_fine_amount($summary['paid']['total'])) ?></p>
        </article>

        <article class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Waived</span>
                <span class="stat-icon tone-purple"><?= ui_icon('x') ?></span>
            </div>
            <p class="stat-value"><?= e((string) $summary['waived']['count']) ?></p>
            <p class="stat-note">Forgiven: <?= e(format_fine_amount($summary['waived']['total'])) ?></p>
        </article>
    </div>
<?php endif; ?>

<div class="section-heading">
    <h2>Fine Records</h2>

    <a href="issue_fine.php" class="btn btn-primary">
        Issue Fine
    </a>
</div>

<p class="section-note">
    Unpaid fines are listed first. Paid and waived fines are final and
    cannot be changed. A reason is required to waive a fine.
</p>

<form class="filters" method="get" action="fines.php">
    <div class="search">
        <label for="q">Search fines</label>
        <input
            type="search"
            id="q"
            name="q"
            maxlength="<?= FINE_SEARCH_MAX ?>"
            value="<?= e($search) ?>"
            placeholder="Student, student number or book">
    </div>

    <div>
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">All</option>
            <?php foreach (FINE_STATUSES as $value => $label): ?>
                <option
                    value="<?= e($value) ?>"
                    <?= $statusFilter === $value ? 'selected' : '' ?>>
                    <?= e($label) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div>
        <label for="reason">Reason</label>
        <select id="reason" name="reason">
            <option value="">All</option>
            <?php foreach (FINE_REASONS as $value => $label): ?>
                <option
                    value="<?= e($value) ?>"
                    <?= $reasonFilter === $value ? 'selected' : '' ?>>
                    <?= e($label) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="filter-actions">
        <button type="submit" class="btn">Apply</button>

        <?php if ($hasFilters): ?>
            <a class="clear" href="fines.php">Clear</a>
        <?php endif; ?>
    </div>
</form>

<?php if ($loadError): ?>
    <div class="notice error" role="alert">
        We could not load fine records. Please try again later.
    </div>

<?php elseif (count($rows) === 0): ?>
    <div class="table-wrap">
        <div class="empty">
            <?php if ($hasFilters): ?>
                <strong>No matching fines found.</strong>
                Try changing your search or filters.
            <?php else: ?>
                <strong>No fines have been recorded yet.</strong>
                Fines will appear here once they exist.
            <?php endif; ?>
        </div>
    </div>

<?php else: ?>
    <p class="range">
        Showing <?= e((string) $firstShown) ?>
        &ndash;
        <?= e((string) $lastShown) ?>
        of <?= e((string) $matchingCount) ?> fines
    </p>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Book</th>
                    <th>Reason</th>
                    <th>Amount</th>
                    <th>Status</th>
                    <th>Assessed</th>
                    <th>Remarks</th>
                    <th>Actions</th>
                </tr>
            </thead>

            <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $fineId = (int) $row['id'];
                    $amountText = format_fine_amount($row['amount']);
                    $postUrl = fines_url($filters, $page);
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
                                Borrowing #<?= e((string) $row['borrowing_id']) ?>
                            </span>
                        </td>

                        <td><?= ui_badge((string) $row['reason']) ?></td>

                        <td class="fine-amount"><?= e($amountText) ?></td>

                        <td>
                            <?= ui_badge((string) $row['status']) ?>

                            <?php if ($row['status'] === 'paid'): ?>
                                <span class="secondary-text">
                                    Paid <?= e(format_fine_datetime($row['paid_at'])) ?>
                                </span>
                            <?php endif; ?>
                        </td>

                        <td><?= e(format_fine_datetime($row['assessed_at'])) ?></td>

                        <td class="fine-remarks"><?php if ($row['remarks'] !== null && $row['remarks'] !== ''): ?><?= e((string) $row['remarks']) ?><?php else: ?>—<?php endif; ?></td>

                        <td>
                            <?php if ($row['status'] === 'unpaid'): ?>
                                <div class="fine-actions">
                                    <form
                                        class="fine-pay-form"
                                        method="post"
                                        action="<?= e($postUrl) ?>"
                                        data-confirm="Mark this <?= e($amountText) ?> fine as paid? This cannot be undone." data-confirm-title="Mark fine as paid" data-confirm-button="Mark as paid" data-confirm-tone="primary">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="action" value="pay">
                                        <input type="hidden" name="fine_id" value="<?= e((string) $fineId) ?>">

                                        <button type="submit" class="btn btn-success btn-sm">
                                            Mark paid
                                        </button>
                                    </form>

                                    <form
                                        class="fine-waive-form"
                                        method="post"
                                        action="<?= e($postUrl) ?>"
                                        data-confirm="Waive this <?= e($amountText) ?> fine? The student will no longer owe it. This cannot be undone." data-confirm-title="Waive fine" data-confirm-button="Waive fine">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                        <input type="hidden" name="action" value="waive">
                                        <input type="hidden" name="fine_id" value="<?= e((string) $fineId) ?>">

                                        <input
                                            type="text"
                                            name="reason"
                                            maxlength="<?= FINE_REASON_MAX ?>"
                                            placeholder="Reason for waiving"
                                            aria-label="Reason for waiving fine <?= e((string) $fineId) ?>"
                                            required>

                                        <button type="submit" class="btn btn-secondary btn-sm">
                                            Waive
                                        </button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span class="secondary-text">No further action</span>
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
                    <a href="<?= e(fines_url($filters, $page - 1)) ?>">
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
                        <a href="<?= e(fines_url($filters, $p)) ?>">
                            <?= e((string) $p) ?>
                        </a>
                    <?php endif; ?>
                <?php endfor; ?>

                <?php if ($page < $totalPages): ?>
                    <a href="<?= e(fines_url($filters, $page + 1)) ?>">
                        Next
                    </a>
                <?php else: ?>
                    <span class="disabled">Next</span>
                <?php endif; ?>
            </nav>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php ui_page_end(); ?>