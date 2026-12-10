<?php

declare(strict_types=1);

/**
 * Admin user management: read-only, searchable, filterable, paginated list.
 * No add / edit / delete / activate / deactivate actions yet.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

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
ui_page_start([
    'title'    => 'User Management',
    'subtitle' => 'View registered accounts and their status.',
    'role'     => 'admin',
    'active'   => 'users',
    'user'     => $user,
]);
?>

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

<?php ui_page_end(); ?>
