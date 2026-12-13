<?php

declare(strict_types=1);

/**
 * Admin appointment management.
 *
 * - View and search all student appointments.
 * - Filter by status and appointment date.
 * - Approve or reject pending appointments.
 * - Check approved appointment conflicts before approval.
 * - Mark approved appointments as completed.
 * - Record admin remarks.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const ADMIN_APPOINTMENTS_PER_PAGE = 10;

const ADMIN_APPOINTMENT_STATUSES = [
    'pending'   => 'Pending review',
    'approved'  => 'Approved',
    'rejected'  => 'Rejected',
    'cancelled' => 'Cancelled',
    'completed' => 'Completed',
];

const ADMIN_APPOINTMENT_BUSY =
'The system is busy right now. Please try again.';
const ADMIN_APPOINTMENT_FAIL =
'We could not process the appointment. Please try again later.';

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

function admin_appointment_e(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function admin_appointment_string(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? $source[$key]
        : '';
}

function admin_appointment_parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }

    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

function admin_appointment_url(array $filters, int $page = 1): string
{
    $params = array_filter(
        $filters,
        static fn(string $value): bool => $value !== ''
    );

    if ($page > 1) {
        $params['page'] = $page;
    }

    $query = http_build_query($params);

    return 'appointments.php' . ($query !== '' ? '?' . $query : '');
}

function admin_appointment_format_date(mixed $value): string
{
    if (!$value) {
        return '—';
    }

    try {
        return (new DateTimeImmutable((string) $value))
            ->format('M j, Y');
    } catch (Throwable) {
        return '—';
    }
}

function admin_appointment_format_time(mixed $value): string
{
    if (!$value) {
        return '—';
    }

    try {
        return (new DateTimeImmutable((string) $value))
            ->format('g:i A');
    } catch (Throwable) {
        return '—';
    }
}

/**
 * Process an admin appointment decision.
 *
 * Approval checks for an existing approved appointment on the same date
 * whose time overlaps the requested schedule.
 */
function process_admin_appointment(
    PDO $pdo,
    int $appointmentId,
    int $adminId,
    string $action,
    string $remarks
): array {
    if (!in_array($action, ['approve', 'reject', 'complete'], true)) {
        return [
            'success' => false,
            'message' => 'Invalid appointment action.',
        ];
    }

    try {
        $pdo->beginTransaction();

        // Lock and load the appointment being reviewed.
        $appointmentStmt = $pdo->prepare(
            "SELECT
                id,
                appointment_date,
                start_time,
                end_time,
                status
             FROM appointments
             WHERE id = :id
             FOR UPDATE"
        );

        $appointmentStmt->execute([':id' => $appointmentId]);

        $appointment = $appointmentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$appointment) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'That appointment could not be found.',
            ];
        }

        $currentStatus = (string) $appointment['status'];

        if ($action === 'approve' || $action === 'reject') {
            if ($currentStatus !== 'pending') {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'Only pending appointments can be approved or rejected.',
                ];
            }

            if ($action === 'approve') {
                /*
                 * Lock all existing appointments for this date.
                 * Every approval for the same date uses this lock before
                 * checking conflicts, serializing approval decisions.
                 */
                $dateLock = $pdo->prepare(
                    "SELECT id
                     FROM appointments
                     WHERE appointment_date = :appointment_date
                     ORDER BY id
                     FOR UPDATE"
                );

                $dateLock->execute([
                    ':appointment_date' => $appointment['appointment_date'],
                ]);

                $dateLock->fetchAll(PDO::FETCH_COLUMN);

                // Check for overlapping approved appointments.
                $conflictStmt = $pdo->prepare(
                    "SELECT id
                     FROM appointments
                     WHERE appointment_date = :appointment_date
                       AND status = 'approved'
                       AND id <> :appointment_id
                       AND start_time < :requested_end
                       AND end_time > :requested_start
                     LIMIT 1"
                );

                $conflictStmt->execute([
                    ':appointment_date' => $appointment['appointment_date'],
                    ':appointment_id' => $appointmentId,
                    ':requested_end' => $appointment['end_time'],
                    ':requested_start' => $appointment['start_time'],
                ]);

                if ($conflictStmt->fetchColumn() !== false) {
                    $pdo->rollBack();

                    return [
                        'success' => false,
                        'message' => 'This schedule conflicts with another approved appointment. Choose another schedule or reject this request.',
                    ];
                }

                $newStatus = 'approved';
                $successMessage = 'Appointment approved successfully.';
            } else {
                $newStatus = 'rejected';
                $successMessage = 'Appointment rejected successfully.';
            }

            $update = $pdo->prepare(
                "UPDATE appointments
                 SET status = :status,
                     reviewed_by = :admin_id,
                     reviewed_at = NOW(),
                     remarks = :remarks
                 WHERE id = :id
                   AND status = 'pending'"
            );

            $update->execute([
                ':status' => $newStatus,
                ':admin_id' => $adminId,
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':id' => $appointmentId,
            ]);

            if ($update->rowCount() !== 1) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'The appointment status changed before your decision could be saved. Refresh and try again.',
                ];
            }
        } else {
            if ($currentStatus !== 'approved') {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'Only approved appointments can be marked as completed.',
                ];
            }

            $update = $pdo->prepare(
                "UPDATE appointments
                 SET status = 'completed',
                     reviewed_by = :admin_id,
                     reviewed_at = NOW(),
                     remarks = :remarks
                 WHERE id = :id
                   AND status = 'approved'"
            );

            $update->execute([
                ':admin_id' => $adminId,
                ':remarks' => $remarks !== '' ? $remarks : null,
                ':id' => $appointmentId,
            ]);

            if ($update->rowCount() !== 1) {
                $pdo->rollBack();

                return [
                    'success' => false,
                    'message' => 'The appointment could not be marked as completed. Refresh and try again.',
                ];
            }

            $successMessage = 'Appointment marked as completed.';
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => $successMessage,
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

$search = trim(admin_appointment_string($_GET, 'q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, 100);

$statusFilter = admin_appointment_string($_GET, 'status');

if (!array_key_exists($statusFilter, ADMIN_APPOINTMENT_STATUSES)) {
    $statusFilter = '';
}

$dateFilter = admin_appointment_string($_GET, 'date');

if ($dateFilter !== '') {
    $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $dateFilter);

    if (
        !$dateObject
        || $dateObject->format('Y-m-d') !== $dateFilter
    ) {
        $dateFilter = '';
    }
}

$rawPage = $_GET['page'] ?? '1';

$requestedPage = is_string($rawPage)
    ? filter_var(
        $rawPage,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    )
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$filters = [
    'q' => $search,
    'status' => $statusFilter,
    'date' => $dateFilter,
];

/* ------------------------------------------------------------------
 * Handle admin actions
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = admin_appointment_string($_POST, 'csrf_token');
    $action = admin_appointment_string($_POST, 'action');
    $rawId = admin_appointment_string($_POST, 'appointment_id');
    $rawRemarks = admin_appointment_string($_POST, 'remarks');

    $result = [
        'success' => false,
        'message' => 'Invalid request.',
    ];

    if (!hash_equals($csrfToken, $postedToken)) {
        $result['message'] =
            'Your form session is invalid or has expired. Please try again.';
    } elseif (($appointmentId = admin_appointment_parse_id($rawId)) === null) {
        $result['message'] = 'Invalid appointment ID.';
    } elseif (!in_array($action, ['approve', 'reject', 'complete'], true)) {
        $result['message'] = 'Invalid appointment action.';
    } elseif (mb_strlen($rawRemarks, 'UTF-8') > 1000) {
        $result['message'] = 'Remarks must not exceed 1,000 characters.';
    } else {
        try {
            $result = process_admin_appointment(
                $pdo,
                $appointmentId,
                (int) $admin['id'],
                $action,
                trim($rawRemarks)
            );
        } catch (PDOException $ex) {
            $driverCode = isset($ex->errorInfo[1])
                ? (int) $ex->errorInfo[1]
                : 0;

            if ($driverCode === 1213 || $driverCode === 1205) {
                $result['message'] = ADMIN_APPOINTMENT_BUSY;
            } else {
                error_log(
                    'Admin appointment action error (admin '
                        . $admin['id'] . '): ' . $ex->getMessage()
                );

                $result['message'] = ADMIN_APPOINTMENT_FAIL;
            }
        } catch (Throwable $ex) {
            error_log(
                'Admin appointment action error (admin '
                    . $admin['id'] . '): ' . $ex->getMessage()
            );

            $result['message'] = ADMIN_APPOINTMENT_FAIL;
        }
    }

    $_SESSION[$result['success'] ? 'flash_success' : 'flash_error'] = $result['message'];

    header(
        'Location: ' . admin_appointment_url($filters, $page),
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
 * Load appointment list
 * ------------------------------------------------------------------ */

$rows = [];
$totalCount = 0;
$totalPages = 1;
$summary = [
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'cancelled' => 0,
    'completed' => 0,
];

$loadError = false;

try {
    // Summary counts across all appointments.
    $summaryStmt = $pdo->query(
        "SELECT status, COUNT(*) AS total
         FROM appointments
         GROUP BY status"
    );

    foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $summaryRow) {
        $status = (string) $summaryRow['status'];

        if (array_key_exists($status, $summary)) {
            $summary[$status] = (int) $summaryRow['total'];
        }
    }

    $conditions = ['1 = 1'];
    $params = [];

    if ($statusFilter !== '') {
        $conditions[] = 'a.status = :status';
        $params[':status'] = $statusFilter;
    }

    if ($dateFilter !== '') {
        $conditions[] = 'a.appointment_date = :appointment_date';
        $params[':appointment_date'] = $dateFilter;
    }

    if ($search !== '') {
        $like = '%'
            . str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $search
            )
            . '%';

        $conditions[] = "(
            u.full_name LIKE :name
            OR u.email LIKE :email
            OR u.student_number LIKE :student_number
            OR a.purpose LIKE :purpose
        )";

        $params[':name'] = $like;
        $params[':email'] = $like;
        $params[':student_number'] = $like;
        $params[':purpose'] = $like;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    // Count matching appointments.
    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
         FROM appointments a
         INNER JOIN users u ON u.id = a.borrower_id
         $where"
    );

    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $countStmt->execute();
    $totalCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalCount / ADMIN_APPOINTMENTS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * ADMIN_APPOINTMENTS_PER_PAGE;

    // Load appointments and student/reviewer details.
    $listStmt = $pdo->prepare(
        "SELECT
            a.id,
            a.borrower_id,
            a.appointment_date,
            a.start_time,
            a.end_time,
            a.purpose,
            a.status,
            a.reviewed_at,
            a.remarks,
            a.created_at,
            u.full_name AS student_name,
            u.student_number,
            u.email AS student_email,
            u.status AS student_status,
            reviewer.full_name AS reviewer_name
         FROM appointments a
         INNER JOIN users u ON u.id = a.borrower_id
         LEFT JOIN users reviewer ON reviewer.id = a.reviewed_by
         $where
         ORDER BY
            CASE a.status
                WHEN 'pending' THEN 1
                WHEN 'approved' THEN 2
                WHEN 'rejected' THEN 3
                WHEN 'cancelled' THEN 4
                ELSE 5
            END,
            a.appointment_date ASC,
            a.start_time ASC,
            a.id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(
        ':limit',
        ADMIN_APPOINTMENTS_PER_PAGE,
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
        'Admin appointment list error (admin '
            . $admin['id'] . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $totalCount > 0
    ? (($page - 1) * ADMIN_APPOINTMENTS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

/* ------------------------------------------------------------------
 * Render page
 * ------------------------------------------------------------------ */

ui_page_start([
    'title' => 'Appointments',
    'subtitle' => 'Review student appointment requests and manage schedules.',
    'role' => 'admin',
    'active' => 'appointments',
    'user' => $admin,
]);
?>

<?php if (is_string($flashSuccess) && $flashSuccess !== ''): ?>
    <div class="notice success" role="status">
        <?= admin_appointment_e($flashSuccess) ?>
    </div>
<?php endif; ?>

<?php if (is_string($flashError) && $flashError !== ''): ?>
    <div class="notice error" role="alert">
        <?= admin_appointment_e($flashError) ?>
    </div>
<?php endif; ?>

<?php if ($loadError): ?>
    <div class="notice error" role="alert">
        We could not load appointments right now. Please try again later.
    </div>
<?php else: ?>

    <section class="summary" aria-label="Appointment summary">
        <div class="summary-card">
            <span>Pending</span>
            <strong><?= admin_appointment_e((string) $summary['pending']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Approved</span>
            <strong><?= admin_appointment_e((string) $summary['approved']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Rejected</span>
            <strong><?= admin_appointment_e((string) $summary['rejected']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Completed</span>
            <strong><?= admin_appointment_e((string) $summary['completed']) ?></strong>
        </div>
    </section>

    <form class="filters" method="get" action="appointments.php">
        <div class="search">
            <label for="q">Search appointments</label>
            <input
                type="search"
                id="q"
                name="q"
                maxlength="100"
                value="<?= admin_appointment_e($search) ?>"
                placeholder="Student name, email, number or purpose">
        </div>

        <div>
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">All statuses</option>

                <?php foreach (ADMIN_APPOINTMENT_STATUSES as $value => $label): ?>
                    <option
                        value="<?= admin_appointment_e($value) ?>"
                        <?= $statusFilter === $value ? 'selected' : '' ?>>
                        <?= admin_appointment_e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div>
            <label for="date">Appointment date</label>
            <input
                type="date"
                id="date"
                name="date"
                value="<?= admin_appointment_e($dateFilter) ?>">
        </div>

        <div class="filter-actions">
            <button type="submit" class="btn">Apply</button>

            <?php if ($search !== '' || $statusFilter !== '' || $dateFilter !== ''): ?>
                <a class="clear" href="appointments.php">Clear</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="section-heading">
        <h2>Appointment Requests</h2>
        <span class="secondary-text">
            <?= admin_appointment_e((string) $totalCount) ?> matching appointments
        </span>
    </div>

    <?php if ($totalCount === 0): ?>
        <div class="table-wrap">
            <div class="empty">
                <strong>No appointments found.</strong>

                <?php if ($search !== '' || $statusFilter !== '' || $dateFilter !== ''): ?>
                    Try different filters or clear your search.
                <?php else: ?>
                    Student appointment requests will appear here.
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Date and time</th>
                        <th>Purpose</th>
                        <th>Status</th>
                        <th>Admin remarks</th>
                        <th>Action</th>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <?php $status = (string) $row['status']; ?>

                        <tr>
                            <td data-label="Student">
                                <strong class="primary-text">
                                    <?= admin_appointment_e($row['student_name']) ?>
                                </strong>

                                <span class="secondary-text">
                                    <?= admin_appointment_e($row['student_number'] ?? '—') ?>
                                </span>

                                <span class="secondary-text">
                                    <?= admin_appointment_e($row['student_email']) ?>
                                </span>

                                <?php if ($row['student_status'] !== 'active'): ?>
                                    <span class="status status-rejected">
                                        Inactive account
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td data-label="Date and time">
                                <strong>
                                    <?= admin_appointment_e(
                                        admin_appointment_format_date($row['appointment_date'])
                                    ) ?>
                                </strong>

                                <span class="secondary-text">
                                    <?= admin_appointment_e(
                                        admin_appointment_format_time($row['start_time'])
                                    ) ?>
                                    –
                                    <?= admin_appointment_e(
                                        admin_appointment_format_time($row['end_time'])
                                    ) ?>
                                </span>
                            </td>

                            <td data-label="Purpose">
                                <?= admin_appointment_e($row['purpose']) ?>
                            </td>

                            <td data-label="Status">
                                <?= ui_badge($status) ?>

                                <?php if ($row['reviewer_name']): ?>
                                    <span class="secondary-text">
                                        Reviewed by
                                        <?= admin_appointment_e($row['reviewer_name']) ?>
                                    </span>
                                <?php endif; ?>
                            </td>

                            <td data-label="Admin remarks">
                                <?php if ($row['remarks'] !== null && $row['remarks'] !== ''): ?>
                                    <?= admin_appointment_e($row['remarks']) ?>
                                <?php else: ?>
                                    <span class="secondary-text">—</span>
                                <?php endif; ?>
                            </td>

                            <td data-label="Action">
                                <?php if ($status === 'pending' || $status === 'approved'): ?>
                                    <form
                                        method="post"
                                        action="appointments.php"
                                        class="decision-form"
                                        data-confirm="<?= $status === 'pending'
                                                            ? 'Submit your decision for this appointment?'
                                                            : 'Mark this appointment as completed?' ?>"
                                        data-confirm-title="Confirm appointment action">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= admin_appointment_e($csrfToken) ?>">

                                        <input
                                            type="hidden"
                                            name="appointment_id"
                                            value="<?= admin_appointment_e((string) (int) $row['id']) ?>">

                                        <label for="remarks-<?= (int) $row['id'] ?>">
                                            Remarks
                                        </label>

                                        <textarea
                                            id="remarks-<?= (int) $row['id'] ?>"
                                            name="remarks"
                                            maxlength="1000"
                                            rows="2"
                                            placeholder="Optional admin remarks"><?= admin_appointment_e($row['remarks'] ?? '') ?></textarea>

                                        <?php if ($status === 'pending'): ?>
                                            <div class="decision-buttons">
                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="approve"
                                                    class="btn btn-approve btn-sm">
                                                    Approve
                                                </button>

                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="reject"
                                                    class="btn btn-reject btn-sm">
                                                    Reject
                                                </button>
                                            </div>
                                        <?php else: ?>
                                            <button
                                                type="submit"
                                                name="action"
                                                value="complete"
                                                class="btn btn-success btn-sm">
                                                Mark completed
                                            </button>
                                        <?php endif; ?>
                                    </form>
                                <?php else: ?>
                                    <span class="no-action">No further action</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="pager">
            <span class="range">
                Showing <?= admin_appointment_e((string) $firstShown) ?>
                &ndash;
                <?= admin_appointment_e((string) $lastShown) ?>
                of <?= admin_appointment_e((string) $totalCount) ?>
            </span>

            <?php if ($totalPages > 1): ?>
                <nav class="pages" aria-label="Appointment pagination">
                    <?php if ($page > 1): ?>
                        <a href="<?= admin_appointment_e(
                                        admin_appointment_url($filters, $page - 1)
                                    ) ?>">Previous</a>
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
                                <?= admin_appointment_e((string) $p) ?>
                            </span>
                        <?php else: ?>
                            <a href="<?= admin_appointment_e(
                                            admin_appointment_url($filters, $p)
                                        ) ?>">
                                <?= admin_appointment_e((string) $p) ?>
                            </a>
                        <?php endif; ?>
                    <?php endfor; ?>

                    <?php if ($page < $totalPages): ?>
                        <a href="<?= admin_appointment_e(
                                        admin_appointment_url($filters, $page + 1)
                                    ) ?>">Next</a>
                    <?php else: ?>
                        <span class="disabled">Next</span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </div>

    <?php endif; ?>

<?php endif; ?>

<?php ui_page_end(); ?>