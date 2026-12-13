<?php

declare(strict_types=1);

/**
 * Student appointment requests.
 *
 * - Students can request appointments at least one day ahead.
 * - Demo schedule: Monday-Friday, 8:00 AM-5:00 PM.
 * - Appointment duration must be 30-60 minutes.
 * - Students can view only their own appointments.
 * - Only pending appointments can be cancelled by the student.
 * - Admin approval is required to confirm an appointment.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$user = require_role('student');
$pdo = auth_pdo();

const APPOINTMENTS_PER_PAGE = 10;

const APPOINTMENT_STATUSES = [
    'pending'   => 'Pending review',
    'approved'  => 'Approved',
    'rejected'  => 'Rejected',
    'cancelled' => 'Cancelled',
    'completed' => 'Completed',
];

const APPOINTMENT_TIMEZONE = 'Asia/Manila';

function appointment_e(mixed $value): string
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function appointment_string(array $source, string $key): string
{
    return isset($source[$key]) && is_string($source[$key])
        ? $source[$key]
        : '';
}

function appointment_parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }

    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

function appointment_url(array $filters, int $page = 1): string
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

function appointment_format_date(mixed $value): string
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

function appointment_format_time(mixed $value): string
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
 * Validate a student appointment submission.
 *
 * Returns an error message or null when valid.
 */
function validate_appointment(
    string $date,
    string $startTime,
    string $endTime,
    string $purpose
): ?string {
    $timezone = new DateTimeZone(APPOINTMENT_TIMEZONE);
    $today = new DateTimeImmutable('today', $timezone);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return 'Please select a valid appointment date.';
    }

    [$year, $month, $day] = array_map(
        'intval',
        explode('-', $date)
    );

    if (!checkdate($month, $day, $year)) {
        return 'Please select a valid appointment date.';
    }

    $appointmentDate = new DateTimeImmutable($date, $timezone);
    $minimumDate = $today->modify('+1 day');

    if ($appointmentDate < $minimumDate) {
        return 'Appointments must be requested at least one day in advance.';
    }

    if ((int) $appointmentDate->format('N') > 5) {
        return 'Appointments are only available Monday through Friday.';
    }

    $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';

    if (
        !preg_match($timePattern, $startTime)
        || !preg_match($timePattern, $endTime)
    ) {
        return 'Please enter valid appointment times.';
    }

    $startMinutes = (
        (int) substr($startTime, 0, 2) * 60
    ) + (int) substr($startTime, 3, 2);

    $endMinutes = (
        (int) substr($endTime, 0, 2) * 60
    ) + (int) substr($endTime, 3, 2);

    if ($startMinutes < 8 * 60 || $endMinutes > 17 * 60) {
        return 'Appointments must be within library hours (8:00 AM-5:00 PM).';
    }

    $duration = $endMinutes - $startMinutes;

    if ($duration < 30 || $duration > 60) {
        return 'Appointment duration must be between 30 and 60 minutes.';
    }

    if ($purpose === '') {
        return 'Please enter the purpose of your appointment.';
    }

    if (mb_strlen($purpose, 'UTF-8') > 255) {
        return 'Appointment purpose must not exceed 255 characters.';
    }

    return null;
}

/**
 * Cancel an appointment owned by this student.
 */
function cancel_student_appointment(
    PDO $pdo,
    int $studentId,
    int $appointmentId
): array {
    $pdo->beginTransaction();

    try {
        $lock = $pdo->prepare(
            'SELECT status
               FROM appointments
              WHERE id = :id
                AND borrower_id = :student_id
              FOR UPDATE'
        );

        $lock->execute([
            ':id' => $appointmentId,
            ':student_id' => $studentId,
        ]);

        $status = $lock->fetchColumn();

        if ($status === false) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'That appointment could not be found.',
            ];
        }

        if ($status !== 'pending') {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'Only pending appointments can be cancelled.',
            ];
        }

        $update = $pdo->prepare(
            "UPDATE appointments
                SET status = 'cancelled'
              WHERE id = :id
                AND borrower_id = :student_id
                AND status = 'pending'"
        );

        $update->execute([
            ':id' => $appointmentId,
            ':student_id' => $studentId,
        ]);

        if ($update->rowCount() !== 1) {
            $pdo->rollBack();

            return [
                'success' => false,
                'message' => 'The appointment could not be cancelled. Please refresh and try again.',
            ];
        }

        $pdo->commit();

        return [
            'success' => true,
            'message' => 'Your appointment request was cancelled.',
        ];
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ------------------------------------------------------------------
 * Page state
 * ------------------------------------------------------------------ */

$studentId = (int) $user['id'];
$csrfToken = auth_csrf_token();

$timezone = new DateTimeZone(APPOINTMENT_TIMEZONE);

$minimumDate = (new DateTimeImmutable('tomorrow', $timezone))
    ->format('Y-m-d');

$flashSuccess = $_SESSION['flash_success'] ?? null;
$flashError = $_SESSION['flash_error'] ?? null;

unset($_SESSION['flash_success'], $_SESSION['flash_error']);

/* ------------------------------------------------------------------
 * Handle POST actions
 * ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = appointment_string($_POST, 'csrf_token');
    $action = appointment_string($_POST, 'action');

    $result = [
        'success' => false,
        'message' => 'Invalid request.',
    ];

    if (!hash_equals($csrfToken, $postedToken)) {
        $result['message'] = 'Your form session is invalid or has expired. Please try again.';
    } elseif ($action === 'create') {
        $date = appointment_string($_POST, 'appointment_date');
        $startTime = appointment_string($_POST, 'start_time');
        $endTime = appointment_string($_POST, 'end_time');
        $purpose = trim(appointment_string($_POST, 'purpose'));

        $validationError = validate_appointment(
            $date,
            $startTime,
            $endTime,
            $purpose
        );

        if ($validationError !== null) {
            $result['message'] = $validationError;
        } else {
            try {
                $insert = $pdo->prepare(
                    "INSERT INTO appointments
                        (
                            borrower_id,
                            appointment_date,
                            start_time,
                            end_time,
                            purpose,
                            status
                        )
                     VALUES
                        (
                            :student_id,
                            :appointment_date,
                            :start_time,
                            :end_time,
                            :purpose,
                            'pending'
                        )"
                );

                $insert->execute([
                    ':student_id' => $studentId,
                    ':appointment_date' => $date,
                    ':start_time' => $startTime . ':00',
                    ':end_time' => $endTime . ':00',
                    ':purpose' => $purpose,
                ]);

                $result = [
                    'success' => true,
                    'message' => 'Your appointment request was submitted. Please wait for admin review.',
                ];
            } catch (Throwable $ex) {
                error_log(
                    'Student appointment submission error (user '
                        . $studentId . '): ' . $ex->getMessage()
                );

                $result['message'] = 'We could not submit your appointment. Please try again later.';
            }
        }
    } elseif ($action === 'cancel') {
        $appointmentId = appointment_parse_id(
            appointment_string($_POST, 'appointment_id')
        );

        if ($appointmentId === null) {
            $result['message'] = 'That appointment could not be found.';
        } else {
            try {
                $result = cancel_student_appointment(
                    $pdo,
                    $studentId,
                    $appointmentId
                );
            } catch (Throwable $ex) {
                error_log(
                    'Student appointment cancellation error (user '
                        . $studentId . '): ' . $ex->getMessage()
                );

                $result['message'] = 'We could not cancel your appointment. Please try again later.';
            }
        }
    }

    $_SESSION[$result['success'] ? 'flash_success' : 'flash_error'] = $result['message'];

    header('Location: appointments.php');
    exit;
}

/* ------------------------------------------------------------------
 * Filters and pagination
 * ------------------------------------------------------------------ */

$search = trim(appointment_string($_GET, 'q'));

if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}

$search = mb_substr($search, 0, 100);

$statusFilter = appointment_string($_GET, 'status');

if (!array_key_exists($statusFilter, APPOINTMENT_STATUSES)) {
    $statusFilter = '';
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
];

/* ------------------------------------------------------------------
 * Load appointment data
 * ------------------------------------------------------------------ */

$summary = [
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
    'cancelled' => 0,
    'completed' => 0,
];

$totalCount = 0;
$totalPages = 1;
$rows = [];
$loadError = false;

try {
    $summaryStmt = $pdo->prepare(
        "SELECT status, COUNT(*) AS total
           FROM appointments
          WHERE borrower_id = :student_id
          GROUP BY status"
    );

    $summaryStmt->execute([
        ':student_id' => $studentId,
    ]);

    foreach ($summaryStmt->fetchAll(PDO::FETCH_ASSOC) as $summaryRow) {
        $status = (string) $summaryRow['status'];

        if (array_key_exists($status, $summary)) {
            $summary[$status] = (int) $summaryRow['total'];
        }
    }

    $conditions = ['borrower_id = :student_id'];
    $params = [':student_id' => $studentId];

    if ($search !== '') {
        $conditions[] = "purpose LIKE :search ESCAPE '!'";
        $params[':search'] = '%'
            . str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                $search
            )
            . '%';
    }

    if ($statusFilter !== '') {
        $conditions[] = 'status = :status';
        $params[':status'] = $statusFilter;
    }

    $where = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*)
           FROM appointments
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
    $totalCount = (int) $countStmt->fetchColumn();

    $totalPages = max(
        1,
        (int) ceil($totalCount / APPOINTMENTS_PER_PAGE)
    );

    $page = min($page, $totalPages);
    $offset = ($page - 1) * APPOINTMENTS_PER_PAGE;

    $listStmt = $pdo->prepare(
        "SELECT
            id,
            appointment_date,
            start_time,
            end_time,
            purpose,
            status,
            reviewed_at,
            remarks,
            created_at
         FROM appointments
         $where
         ORDER BY appointment_date DESC, start_time DESC, id DESC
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
        APPOINTMENTS_PER_PAGE,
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
        'Student appointment list error (user '
            . $studentId . '): ' . $ex->getMessage()
    );

    $loadError = true;
}

$firstShown = $totalCount > 0
    ? (($page - 1) * APPOINTMENTS_PER_PAGE) + 1
    : 0;

$lastShown = $firstShown > 0
    ? $firstShown + count($rows) - 1
    : 0;

/* ------------------------------------------------------------------
 * Render page
 * ------------------------------------------------------------------ */

ui_page_start([
    'title' => 'My Appointments',
    'subtitle' => 'Request a library appointment and track its status.',
    'role' => 'student',
    'active' => 'appointments',
    'user' => $user,
]);
?>

<?php if (is_string($flashSuccess)): ?>
    <div class="notice success" role="status">
        <?= appointment_e($flashSuccess) ?>
    </div>
<?php endif; ?>

<?php if (is_string($flashError)): ?>
    <div class="notice error" role="alert">
        <?= appointment_e($flashError) ?>
    </div>
<?php endif; ?>

<?php if ($loadError): ?>
    <div class="notice error" role="alert">
        We could not load your appointments right now. Please try again later.
    </div>
<?php else: ?>

    <section class="summary" aria-label="Appointment summary">
        <div class="summary-card">
            <span>Pending</span>
            <strong><?= appointment_e((string) $summary['pending']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Approved</span>
            <strong><?= appointment_e((string) $summary['approved']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Rejected</span>
            <strong><?= appointment_e((string) $summary['rejected']) ?></strong>
        </div>

        <div class="summary-card">
            <span>Completed</span>
            <strong><?= appointment_e((string) $summary['completed']) ?></strong>
        </div>
    </section>

    <section
        class="card appointment-card"
        aria-labelledby="appointment-form-title">
        <div class="card-header">
            <div>
                <h2 id="appointment-form-title">Request an Appointment</h2>
                <p class="secondary-text">
                    Choose your preferred schedule. Your request must be approved by the library.
                </p>
            </div>
        </div>

        <div class="appointment-guidelines">
            <strong>Appointment guidelines</strong>

            <ul>
                <li>Monday to Friday, 8:00 AM to 5:00 PM.</li>
                <li>Request at least one day in advance.</li>
                <li>Appointments must be 30 to 60 minutes long.</li>
                <li>Your requested schedule is not confirmed until approved.</li>
            </ul>
        </div>

        <form
            method="post"
            action="appointments.php"
            class="form-grid">
            <input
                type="hidden"
                name="csrf_token"
                value="<?= appointment_e($csrfToken) ?>">

            <input type="hidden" name="action" value="create">

            <div>
                <label for="appointment_date">Preferred date</label>

                <input
                    type="date"
                    id="appointment_date"
                    name="appointment_date"
                    min="<?= appointment_e($minimumDate) ?>"
                    required>
            </div>

            <div>
                <label for="start_time">Start time</label>

                <input
                    type="time"
                    id="start_time"
                    name="start_time"
                    min="08:00"
                    max="16:30"
                    value="09:00"
                    required>
            </div>

            <div>
                <label for="end_time">End time</label>

                <input
                    type="time"
                    id="end_time"
                    name="end_time"
                    min="08:30"
                    max="17:00"
                    value="09:30"
                    required>
            </div>

            <div class="full-width">
                <label for="purpose">Purpose of appointment</label>

                <textarea
                    id="purpose"
                    name="purpose"
                    maxlength="255"
                    rows="3"
                    placeholder="Example: Research assistance, library inquiry, book assistance..."
                    required></textarea>
            </div>

            <div class="full-width">
                <button type="submit" class="btn">
                    Submit Appointment Request
                </button>
            </div>
        </form>
    </section>

    <section aria-labelledby="appointment-list-title">
        <div class="section-heading">
            <h2 id="appointment-list-title">Appointment History</h2>

            <span class="secondary-text">
                <?= appointment_e((string) $totalCount) ?> matching appointments
            </span>
        </div>

        <form
            class="filters"
            method="get"
            action="appointments.php">
            <div class="search">
                <label for="q">Search purpose</label>

                <input
                    type="search"
                    id="q"
                    name="q"
                    maxlength="100"
                    value="<?= appointment_e($search) ?>"
                    placeholder="Search appointment purpose">
            </div>

            <div>
                <label for="status">Status</label>

                <select id="status" name="status">
                    <option value="">All statuses</option>

                    <?php foreach (APPOINTMENT_STATUSES as $value => $label): ?>
                        <option
                            value="<?= appointment_e($value) ?>"
                            <?= $statusFilter === $value ? 'selected' : '' ?>>
                            <?= appointment_e($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn">Apply</button>

                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a class="clear" href="appointments.php">Clear</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($totalCount === 0): ?>
            <div class="table-wrap">
                <div class="empty">
                    <strong>No appointments found.</strong>

                    <?php if ($search !== '' || $statusFilter !== ''): ?>
                        Try different filters or clear your search.
                    <?php else: ?>
                        Submit an appointment request using the form above.
                    <?php endif; ?>
                </div>
            </div>
        <?php else: ?>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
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
                                <td data-label="Date and time">
                                    <strong>
                                        <?= appointment_e(
                                            appointment_format_date($row['appointment_date'])
                                        ) ?>
                                    </strong>

                                    <span class="secondary-text">
                                        <?= appointment_e(
                                            appointment_format_time($row['start_time'])
                                        ) ?>
                                        –
                                        <?= appointment_e(
                                            appointment_format_time($row['end_time'])
                                        ) ?>
                                    </span>
                                </td>

                                <td data-label="Purpose">
                                    <?= appointment_e($row['purpose']) ?>
                                </td>

                                <td data-label="Status">
                                    <?= ui_badge($status) ?>

                                    <?php if ($row['reviewed_at'] !== null): ?>
                                        <span class="secondary-text">
                                            Reviewed
                                            <?= appointment_e(
                                                appointment_format_date($row['reviewed_at'])
                                            ) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td data-label="Admin remarks">
                                    <?php if (
                                        $row['remarks'] !== null
                                        && $row['remarks'] !== ''
                                    ): ?>
                                        <?= appointment_e($row['remarks']) ?>
                                    <?php else: ?>
                                        <span class="secondary-text">—</span>
                                    <?php endif; ?>
                                </td>

                                <td data-label="Action">
                                    <?php if ($status === 'pending'): ?>
                                        <form
                                            method="post"
                                            action="appointments.php"
                                            data-confirm="Cancel this appointment request?"
                                            data-confirm-title="Cancel appointment"
                                            data-confirm-button="Cancel request">
                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= appointment_e($csrfToken) ?>">

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="cancel">

                                            <input
                                                type="hidden"
                                                name="appointment_id"
                                                value="<?= appointment_e(
                                                            (string) (int) $row['id']
                                                        ) ?>">

                                            <button
                                                type="submit"
                                                class="btn-small">
                                                Cancel request
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="secondary-text">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="pager">
                <span class="range">
                    Showing <?= appointment_e((string) $firstShown) ?>
                    &ndash;
                    <?= appointment_e((string) $lastShown) ?>
                    of <?= appointment_e((string) $totalCount) ?>
                </span>

                <?php if ($totalPages > 1): ?>
                    <nav
                        class="pages"
                        aria-label="Appointment pagination">
                        <?php if ($page > 1): ?>
                            <a href="<?= appointment_e(
                                            appointment_url($filters, $page - 1)
                                        ) ?>">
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
                                <span
                                    class="current"
                                    aria-current="page">
                                    <?= appointment_e((string) $p) ?>
                                </span>
                            <?php else: ?>
                                <a href="<?= appointment_e(
                                                appointment_url($filters, $p)
                                            ) ?>">
                                    <?= appointment_e((string) $p) ?>
                                </a>
                            <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($page < $totalPages): ?>
                            <a href="<?= appointment_e(
                                            appointment_url($filters, $page + 1)
                                        ) ?>">
                                Next
                            </a>
                        <?php else: ?>
                            <span class="disabled">Next</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>

        <?php endif; ?>
    </section>

<?php endif; ?>

<?php ui_page_end(); ?>