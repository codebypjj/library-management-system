<?php

declare(strict_types=1);

/**
 * Student dashboard.
 * Every query is limited to the signed-in student's own records.
 */

require_once __DIR__ . '/../includes/auth.php';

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

$csrfToken = auth_csrf_token();

$navigation = [
    ['label' => 'Dashboard', 'href' => 'dashboard.php', 'icon' => '⌂', 'active' => true],
    ['label' => 'Browse Books', 'href' => 'books.php', 'icon' => '▤'],
    ['label' => 'My Requests', 'href' => 'requests.php', 'icon' => '◷'],
    ['label' => 'My Borrowings', 'href' => 'borrowings.php', 'icon' => '▣'],
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Dashboard | Library Management System</title>
    <style>
        :root {
            --sidebar: #14263f;
            --sidebar-hover: #203957;
            --primary: #2864a5;
            --primary-light: #eaf2fb;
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
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 27px;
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
                    <div class="brand-sub">Student Portal</div>
                </div>
            </div>

            <div class="nav-label">Main Menu</div>
            <nav class="nav-links" aria-label="Student navigation">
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
                <div class="user-role">Student Account</div>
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
                    <div class="topbar-title">Student Workspace</div>
                </div>
                <span class="portal-tag">STUDENT PORTAL</span>
            </header>

            <main>
                <div class="welcome">
                    <div>
                        <h1>Welcome, <?= e((string) $user['full_name']) ?></h1>
                        <p class="subtitle">Here's an overview of your library activity.</p>
                    </div>
                </div>

                <h2 class="section-heading">Your Library Overview</h2>

                <?php if ($statsError): ?>
                    <div class="error" role="alert">
                        We could not load your dashboard right now. Please try again later.
                    </div>
                <?php else: ?>
                    <div class="stats-grid">
                        <?php foreach ($stats as $stat): ?>
                            <section class="stat-card">
                                <div class="stat-top">
                                    <span class="stat-label"><?= e($stat['label']) ?></span>
                                    <span class="stat-icon tone-<?= e($stat['tone']) ?>" aria-hidden="true">
                                        <?= e($stat['icon']) ?>
                                    </span>
                                </div>
                                <p class="stat-value"><?= e($stat['value']) ?></p>
                                <p class="stat-note"><?= e($stat['note']) ?></p>
                                <?php if ($stat['link'] !== null): ?>
                                    <a class="stat-link" href="<?= e($stat['link']) ?>">View details →</a>
                                <?php endif; ?>
                            </section>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>
</body>

</html>