<?php

declare(strict_types=1);

/**
 * Student dashboard (read-only summary).
 * Every query is limited to the signed-in student's own records.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'student'.
$user      = require_role('student');
$studentId = $user['id'];

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Runs a prepared COUNT query that uses :student_id and returns the number. */
function fetch_count(PDO $pdo, string $sql, int $studentId): int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':student_id' => $studentId]);

    return (int) $stmt->fetchColumn();
}

$stats      = null;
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
          WHERE borrower_id = :student_id AND status IN ('pending', 'ready')",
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
        "SELECT COUNT(*) AS fine_count, COALESCE(SUM(amount), 0) AS fine_total
           FROM fines
          WHERE borrower_id = :student_id AND status = 'unpaid'"
    );
    $finesStmt->execute([':student_id' => $studentId]);
    $fines = $finesStmt->fetch(PDO::FETCH_ASSOC);

    $stats = [
        [
            'label' => 'Pending borrow requests',
            'value' => (string) $pendingRequests,
            'note'  => 'Waiting for library review'
        ],
        [
            'label' => 'Currently borrowed',
            'value' => (string) $currentlyBorrowed,
            'note'  => 'Books you have not yet returned'
        ],
        [
            'label' => 'Overdue',
            'value' => (string) $overdueBooks,
            'note'  => 'Borrowed books past their due date',
            'alert' => $overdueBooks > 0
        ],
        [
            'label' => 'Active reservations',
            'value' => (string) $activeReservations,
            'note'  => 'Pending or ready for pickup'
        ],
        [
            'label' => 'Unpaid fines',
            'value' => (string) (int) $fines['fine_count'],
            'note'  => 'Total: PHP ' . number_format((float) $fines['fine_total'], 2),
            'alert' => (int) $fines['fine_count'] > 0
        ],
        [
            'label' => 'Upcoming appointments',
            'value' => (string) $upcomingAppointments,
            'note'  => 'Pending or approved, still ahead'
        ],
    ];
} catch (Throwable $ex) {
    error_log('Student dashboard error (user ' . $studentId . '): ' . $ex->getMessage());
    $statsError = true;
}

$csrfToken = auth_csrf_token();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Student Dashboard | Library Management System</title>
    <style>
        :root {
            --bg: #f3f5f8;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --primary: #1d4e89;
            --primary-dark: #163c6b;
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
            background: var(--card);
            border-bottom: 1px solid var(--border);
        }

        .bar {
            max-width: 960px;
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
            max-width: 960px;
            margin: 0 auto;
            padding: 24px 16px 40px;
        }

        h1 {
            margin: 0 0 4px;
            font-size: 1.5rem;
        }

        .sub {
            margin: 0 0 24px;
            color: var(--muted);
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 16px;
        }

        .stat {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 16px 18px;
        }

        .stat h2 {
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
            <span class="brand">Library Management System</span>
            <div class="who">
                <span><?= e($user['full_name']) ?> (Student)</span>
                <form method="post" action="../logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="logout">Log out</button>
                </form>
            </div>
        </div>
    </header>

    <main>
        <h1>Welcome, <?= e($user['full_name']) ?></h1>
        <p class="sub">A summary of your library activity.</p>

        <?php if ($statsError): ?>
            <div class="error" role="alert">
                We could not load your dashboard right now. Please try again later.
            </div>
        <?php else: ?>
            <div class="grid">
                <?php foreach ($stats as $stat): ?>
                    <section class="stat<?= !empty($stat['alert']) ? ' alert' : '' ?>">
                        <h2><?= e($stat['label']) ?></h2>
                        <p class="value"><?= e($stat['value']) ?></p>
                        <p class="note"><?= e($stat['note']) ?></p>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>
</body>

</html>