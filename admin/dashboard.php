<?php

declare(strict_types=1);

/**
 * Admin dashboard.
 * Read-only library-wide summary.
 */

require_once __DIR__ . '/../includes/auth.php';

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

$csrfToken = auth_csrf_token();

$navigation = [
    [
        'label' => 'Dashboard',
        'href' => 'dashboard.php',
        'icon' => '⌂',
        'active' => true,
    ],
    [
        'label' => 'Books',
        'href' => 'books.php',
        'icon' => '▤',
    ],
    [
        'label' => 'Categories',
        'href' => 'categories.php',
        'icon' => '▦',
    ],
    [
        'label' => 'Users',
        'href' => 'users.php',
        'icon' => '♙',
    ],
    [
        'label' => 'Borrow Requests',
        'href' => 'borrow_requests.php',
        'icon' => '◷',
    ],
    [
        'label' => 'Borrowings',
        'href' => 'borrowings.php',
        'icon' => '▣',
    ],
    [
        'label' => 'Returns',
        'href' => 'returns.php',
        'icon' => '↩',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin Dashboard | Library Management System</title>
    <style>
        :root {
            --sidebar: #14263f;
            --sidebar-hover: #203957;
            --primary: #2864a5;
            --bg: #f4f6fa;
            --card: #ffffff;
            --text: #1d2939;
            --muted: #667085;
            --border: #e4e9f0;
            --danger: #b42318;
            --danger-bg: #fff0ee;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: Inter, system-ui, -apple-system, "Segoe UI", sans-serif;
            line-height: 1.5;
        }

        .app-shell {
            display: flex;
            min-height: 100vh;
        }

        .sidebar {
            width: 250px;
            flex: 0 0 250px;
            display: flex;
            flex-direction: column;
            background: var(--sidebar);
            color: #fff;
            padding: 25px 16px 18px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0 10px 28px;
            border-bottom: 1px solid rgba(255, 255, 255, .12);
        }

        .brand-mark {
            display: grid;
            place-items: center;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: #2d6db1;
            font-size: 22px;
            font-weight: 800;
        }

        .brand-name {
            font-size: 15px;
            font-weight: 750;
        }

        .brand-sub {
            color: #aebed1;
            font-size: 11px;
            margin-top: 2px;
        }

        .nav-label {
            padding: 25px 12px 10px;
            color: #8fa3bb;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }

        .nav-links {
            display: grid;
            gap: 6px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 12px;
            color: #c8d4e2;
            text-decoration: none;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 600;
            transition: background .15s, color .15s;
        }

        .nav-link:hover {
            background: var(--sidebar-hover);
            color: #fff;
        }

        .nav-link.active {
            color: #fff;
            background: #285b91;
        }

        .nav-icon {
            width: 22px;
            text-align: center;
            font-size: 17px;
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 18px 10px 0;
            border-top: 1px solid rgba(255, 255, 255, .12);
        }

        .user-name {
            overflow: hidden;
            color: #fff;
            font-size: 13px;
            font-weight: 700;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .user-role {
            color: #9fb0c4;
            font-size: 11px;
            margin-top: 3px;
        }

        .logout {
            width: 100%;
            margin-top: 15px;
            padding: 10px 12px;
            border: 1px solid rgba(255, 255, 255, .2);
            border-radius: 8px;
            background: transparent;
            color: #e4edf7;
            font: inherit;
            font-size: 12px;
            font-weight: 650;
            cursor: pointer;
            text-align: left;
        }

        .logout:hover {
            background: var(--sidebar-hover);
        }

        .main-area {
            min-width: 0;
            flex: 1;
        }

        .topbar {
            min-height: 72px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 16px 34px;
            background: #fff;
            border-bottom: 1px solid var(--border);
        }

        .topbar-label {
            color: var(--muted);
            font-size: 12px;
        }

        .topbar-title {
            font-size: 14px;
            font-weight: 750;
            margin-top: 2px;
        }

        .portal-tag {
            padding: 7px 12px;
            border: 1px solid #d9e6f5;
            border-radius: 20px;
            background: #f1f6fc;
            color: var(--primary);
            font-size: 11px;
            font-weight: 750;
        }

        main {
            width: 100%;
            max-width: 1440px;
            margin: 0 auto;
            padding: 34px;
        }

        .welcome {
            margin-bottom: 25px;
        }

        h1 {
            margin: 0;
            font-size: clamp(23px, 3vw, 29px);
            letter-spacing: -.7px;
        }

        .subtitle {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 13px;
        }

        .group {
            margin-top: 29px;
        }

        .group:first-of-type {
            margin-top: 0;
        }

        .section-heading {
            margin: 0 0 15px;
            font-size: 14px;
            font-weight: 800;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
        }

        .stat-card {
            min-width: 0;
            padding: 20px;
            border: 1px solid var(--border);
            border-radius: 13px;
            background: var(--card);
            box-shadow: 0 2px 8px rgba(16, 24, 40, .025);
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .stat-label {
            color: var(--muted);
            font-size: 12px;
            font-weight: 700;
        }

        .stat-icon {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 10px;
            font-size: 17px;
            font-weight: 800;
        }

        .tone-blue {
            background: #eaf2fb;
            color: #2864a5;
        }

        .tone-green {
            background: #e9f7ef;
            color: #16804a;
        }

        .tone-red {
            background: #fff0ee;
            color: #c43225;
        }

        .tone-purple {
            background: #f1edff;
            color: #7050bd;
        }

        .tone-orange {
            background: #fff3e7;
            color: #b96a18;
        }

        .stat-value {
            margin: 13px 0 2px;
            font-size: 30px;
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .stat-note {
            margin: 0;
            color: var(--muted);
            font-size: 11px;
        }

        .stat-link {
            display: inline-block;
            margin-top: 13px;
            color: var(--primary);
            font-size: 11px;
            font-weight: 750;
            text-decoration: none;
        }

        .stat-link:hover {
            text-decoration: underline;
        }

        .error {
            padding: 14px 16px;
            border: 1px solid #f2b8b5;
            border-radius: 10px;
            background: var(--danger-bg);
            color: var(--danger);
            font-size: 13px;
        }

        @media (max-width: 1050px) {
            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            main {
                padding: 28px 24px;
            }
        }

        @media (max-width: 700px) {
            .app-shell {
                display: block;
            }

            .sidebar {
                width: 100%;
                padding: 15px;
            }

            .brand {
                padding: 0 4px 13px;
            }

            .nav-label {
                padding: 14px 4px 8px;
            }

            .nav-links {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .nav-link {
                padding: 10px;
                font-size: 12px;
            }

            .sidebar-bottom {
                margin-top: 14px;
                padding: 12px 4px 0;
            }

            .logout {
                width: auto;
                margin-top: 10px;
                padding: 8px 12px;
            }

            .topbar {
                min-height: 58px;
                padding: 12px 18px;
            }

            main {
                padding: 24px 17px;
            }
        }

        @media (max-width: 440px) {
            .stats-grid {
                grid-template-columns: 1fr;
            }

            .stat-card {
                padding: 17px;
            }

            .portal-tag {
                display: none;
            }
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <aside class="sidebar">
            <div class="brand">
                <div class="brand-mark">L</div>
                <div>
                    <div class="brand-name">Library System</div>
                    <div class="brand-sub">Administration Portal</div>
                </div>
            </div>

            <div class="nav-label">Management</div>
            <nav class="nav-links" aria-label="Administrator navigation">
                <?php foreach ($navigation as $item): ?>
                    <a class="nav-link<?= !empty($item['active']) ? ' active' : '' ?>"
                        href="<?= e($item['href']) ?>"
                        <?= !empty($item['active']) ? 'aria-current="page"' : '' ?>>
                        <span class="nav-icon" aria-hidden="true"><?= e($item['icon']) ?></span>
                        <span><?= e($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="sidebar-bottom">
                <div class="user-name"><?= e((string) $user['full_name']) ?></div>
                <div class="user-role">Administrator Account</div>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">↪ &nbsp; Log out</button>
                </form>
            </div>
        </aside>

        <div class="main-area">
            <header class="topbar">
                <div>
                    <div class="topbar-label">Library Management System</div>
                    <div class="topbar-title">Administration Workspace</div>
                </div>
                <span class="portal-tag">ADMIN PORTAL</span>
            </header>

            <main>
                <div class="welcome">
                    <h1>Administration Overview</h1>
                    <p class="subtitle">Monitor library operations and manage daily activities.</p>
                </div>

                <?php if ($statsError): ?>
                    <div class="error" role="alert">
                        We could not load the dashboard right now. Please try again later.
                    </div>
                <?php else: ?>
                    <?php foreach ($groups as $groupTitle => $stats): ?>
                        <section class="group">
                            <h2 class="section-heading"><?= e($groupTitle) ?></h2>
                            <div class="stats-grid">
                                <?php foreach ($stats as $stat): ?>
                                    <article class="stat-card">
                                        <div class="stat-top">
                                            <span class="stat-label"><?= e($stat['label']) ?></span>
                                            <span class="stat-icon tone-<?= e($stat['tone']) ?>" aria-hidden="true">
                                                <?= e($stat['icon']) ?>
                                            </span>
                                        </div>
                                        <p class="stat-value"><?= e($stat['value']) ?></p>
                                        <p class="stat-note"><?= e($stat['note']) ?></p>
                                        <?php if (!empty($stat['link'])): ?>
                                            <a class="stat-link" href="<?= e($stat['link']) ?>">
                                                <?= e($stat['link_text'] ?? 'View details') ?> →
                                            </a>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>

</html>