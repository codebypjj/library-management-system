<?php

declare(strict_types=1);

/**
 * Admin user management: read-only, searchable, filterable, paginated list.
 * No add / edit / delete / activate / deactivate actions yet.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'admin'.
$user = require_role('admin');

const USERS_PER_PAGE   = 10;
const SEARCH_MAX_CHARS = 100;

// Allowed filter values; anything else is ignored.
const ROLE_OPTIONS   = ['student' => 'Student', 'admin' => 'Admin'];
const STATUS_OPTIONS = ['active' => 'Active', 'inactive' => 'Inactive'];

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A GET parameter as a string ('' if missing or not a plain string). */
function get_string(string $key): string
{
    return (isset($_GET[$key]) && is_string($_GET[$key])) ? $_GET[$key] : '';
}

/** URL of this page for the given filters and page number. */
function users_url(array $filters, int $page = 1): string
{
    $params = array_filter($filters, static fn(string $v): bool => $v !== '');
    if ($page > 1) {
        $params['page'] = $page;
    }
    $query = http_build_query($params);

    return 'users.php' . ($query !== '' ? '?' . $query : '');
}

function format_date(?string $value): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    try {
        return (new DateTimeImmutable($value))->format('M j, Y');
    } catch (Throwable $ex) {
        return '—';
    }
}

/* ------------------------------------------------------------------
 * Read and validate GET input
 * ------------------------------------------------------------------ */

$search = trim(get_string('q'));
if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}
$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

$roleFilter = get_string('role');
if (!array_key_exists($roleFilter, ROLE_OPTIONS)) {
    $roleFilter = '';
}

$statusFilter = get_string('status');
if (!array_key_exists($statusFilter, STATUS_OPTIONS)) {
    $statusFilter = '';
}

$pageInput = $_GET['page'] ?? '1';

$requestedPage = is_string($pageInput)
    ? filter_var($pageInput, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ])
    : false;

$page = ($requestedPage === false) ? 1 : $requestedPage;

$filters = ['q' => $search, 'role' => $roleFilter, 'status' => $statusFilter];
$hasFilters = ($search !== '' || $roleFilter !== '' || $statusFilter !== '');

/* ------------------------------------------------------------------
 * Load data
 * ------------------------------------------------------------------ */

$totalUsers    = 0;
$filteredCount = 0;
$totalPages    = 1;
$rows          = [];
$loadError     = false;

try {
    // Total number of registered users (unfiltered).
    $totalUsers = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

    // Build the WHERE clause. Only fixed SQL fragments are added here;
    // every value is bound as a parameter.
    $conditions = [];
    $params     = [];

    if ($search !== '') {
        // Escape LIKE wildcards so "%" and "_" are searched literally.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

        $conditions[] = "(full_name LIKE :q_name ESCAPE '!'
                          OR email LIKE :q_email ESCAPE '!'
                          OR student_number LIKE :q_number ESCAPE '!')";
        $params[':q_name']   = $like;
        $params[':q_email']  = $like;
        $params[':q_number'] = $like;
    }
    if ($roleFilter !== '') {
        $conditions[]     = 'role = :role';
        $params[':role']  = $roleFilter;
    }
    if ($statusFilter !== '') {
        $conditions[]       = 'status = :status';
        $params[':status']  = $statusFilter;
    }

    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    // Number of users matching the filters.
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users $where");
    $countStmt->execute($params);
    $filteredCount = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredCount / USERS_PER_PAGE));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * USERS_PER_PAGE;

    // One page of results. The password column is deliberately not selected.
    $listStmt = $pdo->prepare(
        "SELECT id, full_name, email, student_number, role, status, created_at
           FROM users
           $where
          ORDER BY created_at DESC, id DESC
          LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', USERS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('Admin users list error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $loadError = true;
}

$csrfToken = auth_csrf_token();

// Range text such as "Showing 11–20 of 34".
$firstShown = $filteredCount > 0 ? (($page - 1) * USERS_PER_PAGE) + 1 : 0;
$lastShown  = $firstShown > 0 ? $firstShown + count($rows) - 1 : 0;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>User Management | Library Management System</title>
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

        .badge-admin {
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

        .back {
            display: inline-block;
            margin-bottom: 12px;
            color: var(--primary);
        }

        h1 {
            margin: 0 0 4px;
            font-size: 1.5rem;
        }

        .counts {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .counts strong {
            color: var(--text);
        }

        .filters {
            display: grid;
            grid-template-columns: 2fr 1fr 1fr auto;
            gap: 12px;
            align-items: end;
            margin-bottom: 20px;
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .filters label {
            display: block;
            margin-bottom: 4px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .filters input,
        .filters select {
            width: 100%;
            padding: 9px 10px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        .filters input:focus,
        .filters select:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
        }

        .actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .btn {
            padding: 9px 16px;
            font: inherit;
            font-weight: 600;
            color: #fff;
            background: var(--primary);
            border: 0;
            border-radius: 6px;
            cursor: pointer;
        }

        .clear {
            color: var(--primary);
            font-size: 0.95rem;
            white-space: nowrap;
        }

        .table-wrap {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
            overflow: hidden;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 10px 14px;
            text-align: left;
            font-size: 0.95rem;
            vertical-align: top;
        }

        thead th {
            background: #eaeff5;
            font-size: 0.85rem;
            color: var(--muted);
        }

        tbody tr+tr td {
            border-top: 1px solid var(--border);
        }

        td.email {
            word-break: break-all;
        }

        .tag {
            display: inline-block;
            padding: 1px 8px;
            font-size: 0.8rem;
            font-weight: 600;
            border: 1px solid var(--border);
            border-radius: 999px;
            background: #f3f5f8;
        }

        .tag.admin {
            border-color: var(--header);
            color: var(--header);
        }

        .tag.active {
            border-color: #1a6b3a;
            color: #1a6b3a;
            background: #e8f5ec;
        }

        .tag.inactive {
            border-color: var(--muted);
            color: var(--muted);
        }

        .empty {
            padding: 32px 16px;
            text-align: center;
            color: var(--muted);
        }

        .empty strong {
            display: block;
            margin-bottom: 4px;
            color: var(--text);
        }

        .error {
            padding: 12px 14px;
            border: 1px solid var(--error);
            border-radius: 6px;
            background: var(--error-bg);
            color: var(--error);
        }

        .pager {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 16px;
        }

        .pager .range {
            color: var(--muted);
            font-size: 0.9rem;
        }

        .pages {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .pages a,
        .pages span {
            min-width: 36px;
            padding: 6px 10px;
            text-align: center;
            font-size: 0.9rem;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--card);
            color: var(--primary);
            text-decoration: none;
        }

        .pages .current {
            background: var(--primary);
            border-color: var(--primary);
            color: #fff;
            font-weight: 600;
        }

        .pages .disabled {
            color: var(--muted);
            background: transparent;
        }

        @media (max-width: 800px) {
            .filters {
                grid-template-columns: 1fr 1fr;
            }

            .filters .search {
                grid-column: 1 / -1;
            }

            .actions {
                grid-column: 1 / -1;
            }
        }

        @media (max-width: 640px) {
            thead {
                position: absolute;
                left: -9999px;
            }

            table,
            tbody,
            tr,
            td {
                display: block;
                width: 100%;
            }

            tbody tr {
                padding: 10px 14px;
            }

            tbody tr+tr {
                border-top: 1px solid var(--border);
            }

            tbody tr+tr td {
                border-top: 0;
            }

            td {
                padding: 3px 0;
            }

            td::before {
                content: attr(data-label) ": ";
                font-weight: 600;
                color: var(--muted);
            }
        }
    </style>
</head>

<body>
    <header>
        <div class="bar">
            <span class="brand">Library Management System<span class="badge-admin">Administration</span></span>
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
        <a class="back" href="dashboard.php">&larr; Back to Dashboard</a>
        <h1>User Management</h1>

        <?php if ($loadError): ?>
            <div class="error" role="alert">
                We could not load the user list right now. Please try again later.
            </div>
        <?php else: ?>
            <p class="counts">
                Total users: <strong><?= e((string) $totalUsers) ?></strong>
                &middot;
                Matching: <strong><?= e((string) $filteredCount) ?></strong>
            </p>

            <form class="filters" method="get" action="users.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input type="search" id="q" name="q" value="<?= e($search) ?>"
                        maxlength="<?= SEARCH_MAX_CHARS ?>"
                        placeholder="Name, email or student number">
                </div>
                <div>
                    <label for="role">Role</label>
                    <select id="role" name="role">
                        <option value="">All</option>
                        <?php foreach (ROLE_OPTIONS as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $roleFilter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="status">Status</label>
                    <select id="status" name="status">
                        <option value="">All</option>
                        <?php foreach (STATUS_OPTIONS as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $statusFilter === $value ? ' selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="actions">
                    <button type="submit" class="btn">Apply</button>
                    <?php if ($hasFilters): ?>
                        <a class="clear" href="users.php">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($filteredCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No users match your search or filters.</strong>
                            Try different keywords or <a href="users.php">clear the filters</a>.
                        <?php else: ?>
                            <strong>No users are registered yet.</strong>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Full name</th>
                                <th>Email</th>
                                <th>Student number</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Registered</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td data-label="Full name"><?= e((string) $row['full_name']) ?></td>
                                    <td data-label="Email" class="email"><?= e((string) $row['email']) ?></td>
                                    <td data-label="Student number"><?= $row['student_number'] !== null && $row['student_number'] !== '' ? e((string) $row['student_number']) : '—' ?></td>
                                    <td data-label="Role"><span class="tag <?= e((string) $row['role']) ?>"><?= e(ucfirst((string) $row['role'])) ?></span></td>
                                    <td data-label="Status"><span class="tag <?= e((string) $row['status']) ?>"><?= e(ucfirst((string) $row['status'])) ?></span></td>
                                    <td data-label="Registered"><?= e(format_date($row['created_at'] === null ? null : (string) $row['created_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="pager">
                    <span class="range">Showing <?= e((string) $firstShown) ?>&ndash;<?= e((string) $lastShown) ?> of <?= e((string) $filteredCount) ?></span>

                    <?php if ($totalPages > 1): ?>
                        <nav class="pages" aria-label="Pagination">
                            <?php if ($page > 1): ?>
                                <a href="<?= e(users_url($filters, $page - 1)) ?>" rel="prev">Previous</a>
                            <?php else: ?>
                                <span class="disabled">Previous</span>
                            <?php endif; ?>

                            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                                <?php if ($p === $page): ?>
                                    <span class="current" aria-current="page"><?= e((string) $p) ?></span>
                                <?php else: ?>
                                    <a href="<?= e(users_url($filters, $p)) ?>"><?= e((string) $p) ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(users_url($filters, $page + 1)) ?>" rel="next">Next</a>
                            <?php else: ?>
                                <span class="disabled">Next</span>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>

</html>