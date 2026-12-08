<?php

declare(strict_types=1);

/**
 * Admin dashboard (read-only library-wide summary).
 * Foundation only: no management modules yet.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'admin'.
$user = require_role('admin');

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "1 admin" / "2 admins". */
function count_label(int $count, string $singular, string $plural): string
{
    return $count . ' ' . ($count === 1 ? $singular : $plural);
}

/** Runs a prepared query that returns a single row. */
function fetch_row(PDO $pdo, string $sql): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? [] : $row;
}

$groups     = null;
$statsError = false;

try {
    // Books: every title in the catalogue, split by books.status.
    $books = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(status = 'active'), 0)   AS active_count,
                COALESCE(SUM(status = 'archived'), 0) AS archived_count
           FROM books"
    );

    // Users: every account, split by users.role.
    $users = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total,
                COALESCE(SUM(role = 'student'), 0) AS student_count,
                COALESCE(SUM(role = 'admin'), 0)   AS admin_count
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
        "SELECT COUNT(*) AS total FROM borrowings
          WHERE status = 'borrowed' AND due_at < NOW()"
    );

    $reservations = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total FROM reservations
          WHERE status IN ('pending', 'ready')"
    );

    $fines = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount_total
           FROM fines
          WHERE status = 'unpaid'"
    );

    $appointments = fetch_row(
        $pdo,
        "SELECT COUNT(*) AS total FROM appointments WHERE status = 'pending'"
    );

    $overdueCount = (int) $overdue['total'];
    $fineCount    = (int) $fines['total'];

    $groups = [
        'Collection and members' => [
            [
                'label' => 'Total books',
                'value' => (string) (int) $books['total'],
                'note'  => (int) $books['active_count'] . ' active, '
                    . (int) $books['archived_count'] . ' archived'
            ],
            [
                'label' => 'Registered users',
                'value' => (string) (int) $users['total'],
                'note'  => count_label((int) $users['student_count'], 'student', 'students') . ', '
                    . count_label((int) $users['admin_count'], 'admin', 'admins')
            ],
        ],
        'Circulation' => [
            [
                'label' => 'Pending borrow requests',
                'value' => (string) (int) $pendingRequests['total'],
                'note'  => 'Awaiting review'
            ],
            [
                'label' => 'Currently borrowed',
                'value' => (string) (int) $currentlyBorrowed['total'],
                'note'  => 'Books out on loan'
            ],
            [
                'label' => 'Overdue',
                'value' => (string) $overdueCount,
                'note'  => 'Borrowed books past their due date',
                'alert' => $overdueCount > 0
            ],
            [
                'label' => 'Active reservations',
                'value' => (string) (int) $reservations['total'],
                'note'  => 'Pending or ready for pickup'
            ],
        ],
        'Fines and appointments' => [
            [
                'label' => 'Unpaid fines',
                'value' => (string) $fineCount,
                'note'  => 'Total outstanding: PHP ' . number_format((float) $fines['amount_total'], 2),
                'alert' => $fineCount > 0
            ],
            [
                'label' => 'Pending appointments',
                'value' => (string) (int) $appointments['total'],
                'note'  => 'Awaiting review'
            ],
        ],
    ];
} catch (Throwable $ex) {
    error_log('Admin dashboard error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $statsError = true;
}

$csrfToken = auth_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Dashboard | Library Management System</title>
    <style>
        :root {
            --bg: #f3f5f8;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --primary: #1d4e89;
            --header: #14304f;
            --border: #c9d1dc;
            --error: #b42318;
            --error-bg: #fdecea;
            --warn: #9a5b00;
            --warn-bg: #fff4e5;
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
            background: var(--header);
            color: #fff;
        }

        .bar {
            max-width: 1040px;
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

        .badge {
            margin-left: 8px;
            padding: 2px 8px;
            font-size: 0.75rem;
            font-weight: 600;
            border: 1px solid rgba(255, 255, 255, 0.6);
            border-radius: 4px;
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
            color: #fff;
            background: transparent;
            border: 1px solid #fff;
            border-radius: 6px;
            cursor: pointer;
        }

        .logout:hover {
            background: #fff;
            color: var(--header);
        }

        main {
            max-width: 1040px;
            margin: 0 auto;
            padding: 24px 16px 40px;
        }

        h1 {
            margin: 0 0 4px;
            font-size: 1.5rem;
        }

        .sub {
            margin: 0 0 8px;
            color: var(--muted);
        }

        .group {
            margin: 28px 0 12px;
            font-size: 1.05rem;
            color: var(--header);
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 16px;
        }

        .stat {
            background: var(--card);
            border: 1px solid var(--border);
            border-left: 4px solid var(--primary);
            border-radius: 8px;
            padding: 16px 18px;
        }

        .stat h3 {
            margin: 0;
            font-size: 0.95rem;
            font-weight: 600;
            color: var(--muted);
        }

        .stat .value {
            margin: 4px 0;
            font-size: 2rem;
            font-weight: 700;
        }

        .stat .note {
            margin: 0;
            font-size: 0.85rem;
            color: var(--muted);
        }

        .stat.alert {
            border-color: var(--warn);
            background: var(--warn-bg);
        }

        .stat.alert .value {
            color: var(--warn);
        }

        .error {
            margin-top: 24px;
            padding: 12px 14px;
            border: 1px solid var(--error);
            border-radius: 6px;
            background: var(--error-bg);
            color: var(--error);
        }
    </style>
</head>

<body>
    <header>
        <div class="bar">
            <span class="brand">Library Management System<span class="badge">Administration</span></span>
            <div class="who">
                <span><?= e($user['full_name']) ?> (Administrator)</span>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <h1>Administration Overview</h1>
        <p class="sub">Library-wide figures, as of this page load.</p>

        <?php if ($statsError): ?>
            <div class="error" role="alert">
                We could not load the dashboard right now. Please try again later.
            </div>
        <?php else: ?>
            <?php foreach ($groups as $groupTitle => $stats): ?>
                <h2 class="group"><?= e($groupTitle) ?></h2>
                <div class="grid">
                    <?php foreach ($stats as $stat): ?>
                        <section class="stat<?= !empty($stat['alert']) ? ' alert' : '' ?>">
                            <h3><?= e($stat['label']) ?></h3>
                            <p class="value"><?= e($stat['value']) ?></p>
                            <p class="note"><?= e($stat['note']) ?></p>
                        </section>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </main>
</body>

</html>