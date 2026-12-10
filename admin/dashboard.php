<?php

declare(strict_types=1);

/**
 * Admin dashboard.
 * Read-only library-wide summary.
 */

require_once __DIR__ . '/../includes/layout.php';

$user = require_role('admin');

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function count_label(int $count, string $singular, string $plural): string
{
    return $count . ' ' . ($count === 1 ? $singular : $plural);
}

function fetch_row(PDO $pdo, string $sql): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? [] : $row;
}

$groups = null;
$statsError = false;

try {
    $books = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'active'), 0) AS active_count,
                COALESCE(SUM(status = 'archived'), 0) AS archived_count
         FROM books"
    );

    $users = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(role = 'student'), 0) AS student_count,
                COALESCE(SUM(role = 'admin'), 0) AS admin_count
         FROM users"
    );

    $pendingRequests = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total FROM borrow_requests WHERE status = 'pending'"
    );

    $currentlyBorrowed = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total FROM borrowings WHERE status = 'borrowed'"
    );

    $overdue = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total
         FROM borrowings
         WHERE status = 'borrowed' AND due_at < NOW()"
    );

    $reservations = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total
         FROM reservations
         WHERE status IN ('pending', 'ready')"
    );

    $fines = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(amount), 0) AS amount_total
         FROM fines
         WHERE status = 'unpaid'"
    );

    $appointments = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total
         FROM appointments
         WHERE status = 'pending'"
    );

    $overdueCount = (int) $overdue['total'];
    $fineCount = (int) $fines['total'];

    $groups = [
        'Collection and Members' => [
            [
                'label' => 'Total Books',
                'value' => (string) (int) $books['total'],
                'note' => (int) $books['active_count'] . ' active · '
                    . (int) $books['archived_count'] . ' archived',
                'icon' => '▤',
                'tone' => 'blue',
            ],
            [
                'label' => 'Registered Users',
                'value' => (string) (int) $users['total'],
                'note' => count_label((int) $users['student_count'], 'student', 'students')
                    . ' · '
                    . count_label((int) $users['admin_count'], 'admin', 'admins'),
                'icon' => '♙',
                'tone' => 'purple',
            ],
        ],
        'Circulation' => [
            [
                'label' => 'Pending Requests',
                'value' => (string) (int) $pendingRequests['total'],
                'note' => 'Awaiting library review',
                'icon' => '◷',
                'tone' => 'orange',
                'link' => 'borrow_requests.php',
                'link_text' => 'Review requests',
            ],
            [
                'label' => 'Currently Borrowed',
                'value' => (string) (int) $currentlyBorrowed['total'],
                'note' => 'Books currently out on loan',
                'icon' => '▣',
                'tone' => 'green',
                'link' => 'borrowings.php',
                'link_text' => 'View borrowings',
            ],
            [
                'label' => 'Overdue Books',
                'value' => (string) $overdueCount,
                'note' => 'Borrowed books past their due date',
                'icon' => '!',
                'tone' => $overdueCount > 0 ? 'red' : 'blue',
                'link' => 'borrowings.php',
                'link_text' => 'View borrowings',
            ],
            [
                'label' => 'Active Reservations',
                'value' => (string) (int) $reservations['total'],
                'note' => 'Pending or ready for pickup',
                'icon' => '⌕',
                'tone' => 'purple',
            ],
        ],
        'Fines and Appointments' => [
            [
                'label' => 'Unpaid Fines',
                'value' => (string) $fineCount,
                'note' => 'Outstanding: PHP ' . number_format((float) $fines['amount_total'], 2),
                'icon' => '₱',
                'tone' => $fineCount > 0 ? 'red' : 'green',
            ],
            [
                'label' => 'Pending Appointments',
                'value' => (string) (int) $appointments['total'],
                'note' => 'Awaiting review',
                'icon' => '▦',
                'tone' => 'orange',
            ],
        ],
    ];
} catch (Throwable $ex) {
    error_log('Admin dashboard error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $statsError = true;
}

$glyphIcons = [
    '▤' => 'book',
    '♙' => 'users',
    '◷' => 'clock',
    '▣' => 'clipboard',
    '!' => 'alert',
    '⌕' => 'bookmark',
    '₱' => 'coins',
    '▦' => 'calendar',
];

ui_page_start([
    'title'    => 'Administration Overview',
    'subtitle' => 'Monitor library operations and manage daily activities.',
    'role'     => 'admin',
    'active'   => 'dashboard',
    'user'     => $user,
]);
?>
<?php if ($statsError): ?>
    <?= ui_alert('error', 'We could not load the dashboard right now. Please try again later.') ?>
<?php else: ?>
    <?php foreach ($groups as $groupTitle => $stats): ?>
        <section class="group">
            <h2 class="section-heading"><?= e($groupTitle) ?></h2>
            <div class="stats-grid">
                <?php foreach ($stats as $stat): ?>
                    <article class="stat-card">
                        <div class="stat-top">
                            <span class="stat-label"><?= e($stat['label']) ?></span>
                            <span class="stat-icon tone-<?= e($stat['tone']) ?>">
                                <?= ui_icon($glyphIcons[$stat['icon']] ?? 'info') ?>
                            </span>
                        </div>
                        <p class="stat-value"><?= e($stat['value']) ?></p>
                        <p class="stat-note"><?= e($stat['note']) ?></p>
                        <?php if (!empty($stat['link'])): ?>
                            <a class="stat-link" href="<?= e($stat['link']) ?>">
                                <?= e($stat['link_text'] ?? 'View details') ?>
                            </a>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<?php ui_page_end(); ?>