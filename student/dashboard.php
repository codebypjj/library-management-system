<?php

declare(strict_types=1);

/**
 * Student dashboard.
 * Every query is limited to the signed-in student's own records.
 */

require_once __DIR__ . '/../includes/layout.php';

$user = require_role('student');
$studentId = (int) $user['id'];

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fetch_count(PDO $pdo, string $sql, int $studentId): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':student_id' => $studentId]);

    return (int) $stmt->fetchColumn();
}

$stats = null;
$statsError = false;

try {
    $pendingRequests = fetch_count(
        $pdo,
        "SELECT COUNT(*) FROM borrow_requests
         WHERE borrower_id = :student_id AND status = 'pending'",
        $studentId
    );

    $currentlyBorrowed = fetch_count(
        $pdo,
        "SELECT COUNT(*) FROM borrowings
         WHERE borrower_id = :student_id AND status = 'borrowed'",
        $studentId
    );

    $overdueBooks = fetch_count(
        $pdo,
        "SELECT COUNT(*) FROM borrowings
         WHERE borrower_id = :student_id
           AND status = 'borrowed'
           AND due_at < NOW()",
        $studentId
    );

    $activeReservations = fetch_count(
        $pdo,
        "SELECT COUNT(*) FROM reservations
         WHERE borrower_id = :student_id
           AND status IN ('pending', 'ready')",
        $studentId
    );

    $upcomingAppointments = fetch_count(
        $pdo,
        "SELECT COUNT(*) FROM appointments
         WHERE borrower_id = :student_id
           AND status IN ('pending', 'approved')
           AND (appointment_date > CURDATE()
                OR (appointment_date = CURDATE() AND start_time > CURTIME()))",
        $studentId
    );

    $finesStmt = $pdo->prepare(
        "SELECT COUNT(*) AS fine_count,
                COALESCE(SUM(amount), 0) AS fine_total
         FROM fines
         WHERE borrower_id = :student_id AND status = 'unpaid'"
    );
    $finesStmt->execute([':student_id' => $studentId]);
    $fines = $finesStmt->fetch(PDO::FETCH_ASSOC);

    $stats = [
        [
            'label' => 'Pending Requests',
            'value' => (string) $pendingRequests,
            'note' => 'Waiting for library review',
            'icon' => '◷',
            'tone' => 'blue',
            'link' => 'requests.php',
        ],
        [
            'label' => 'Currently Borrowed',
            'value' => (string) $currentlyBorrowed,
            'note' => 'Books not yet returned',
            'icon' => '▤',
            'tone' => 'green',
            'link' => 'borrowings.php',
        ],
        [
            'label' => 'Overdue Books',
            'value' => (string) $overdueBooks,
            'note' => 'Books past their due date',
            'icon' => '!',
            'tone' => $overdueBooks > 0 ? 'red' : 'blue',
            'link' => 'borrowings.php',
        ],
        [
            'label' => 'Active Reservations',
            'value' => (string) $activeReservations,
            'note' => 'Pending or ready for pickup',
            'icon' => '⌕',
            'tone' => 'purple',
            'link' => null,
        ],
        [
            'label' => 'Unpaid Fines',
            'value' => (string) (int) $fines['fine_count'],
            'note' => 'Total: PHP ' . number_format((float) $fines['fine_total'], 2),
            'icon' => '₱',
            'tone' => (int) $fines['fine_count'] > 0 ? 'red' : 'green',
            'link' => null,
        ],
        [
            'label' => 'Upcoming Appointments',
            'value' => (string) $upcomingAppointments,
            'note' => 'Pending or approved',
            'icon' => '▦',
            'tone' => 'orange',
            'link' => null,
        ],
    ];
} catch (Throwable $ex) {
    error_log('Student dashboard error (user ' . $studentId . '): ' . $ex->getMessage());
    $statsError = true;
}

$glyphIcons = [
    '▤' => 'book', '♙' => 'users', '◷' => 'clock', '▣' => 'clipboard',
    '!' => 'alert', '⌕' => 'bookmark', '₱' => 'coins', '▦' => 'calendar',
];

ui_page_start([
    'title'    => 'Welcome, ' . $user['full_name'],
    'subtitle' => "Here's an overview of your library activity.",
    'role'     => 'student',
    'active'   => 'dashboard',
    'user'     => $user,
]);
?>
<h2 class="section-heading">Your Library Overview</h2>

<?php if ($statsError): ?>
    <?= ui_alert('error', 'We could not load your dashboard right now. Please try again later.') ?>
<?php else: ?>
    <div class="stats-grid">
        <?php foreach ($stats as $stat): ?>
            <section class="stat-card">
                <div class="stat-top">
                    <span class="stat-label"><?= e($stat['label']) ?></span>
                    <span class="stat-icon tone-<?= e($stat['tone']) ?>">
                        <?= ui_icon($glyphIcons[$stat['icon']] ?? 'info') ?>
                    </span>
                </div>
                <p class="stat-value"><?= e($stat['value']) ?></p>
                <p class="stat-note"><?= e($stat['note']) ?></p>
                <?php if ($stat['link'] !== null): ?>
                    <a class="stat-link" href="<?= e($stat['link']) ?>">View details</a>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<?php ui_page_end(); ?>
