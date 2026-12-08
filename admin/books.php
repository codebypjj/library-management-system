<?php

declare(strict_types=1);

/**
 * Admin book management, phase 1: read-only, searchable, filterable,
 * paginated list of books. No add / edit / archive / delete actions yet.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'admin'.
$user = require_role('admin');

const BOOKS_PER_PAGE   = 10;
const SEARCH_MAX_CHARS = 100;

// Allowed status filter values (books.status ENUM); anything else is ignored.
const STATUS_OPTIONS = ['active' => 'Active', 'archived' => 'Archived'];

// Special category filter value for books whose category_id is NULL.
const CATEGORY_NONE = 'none';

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
function books_url(array $filters, int $page = 1): string
{
    $params = array_filter($filters, static fn(string $v): bool => $v !== '');
    if ($page > 1) {
        $params['page'] = $page;
    }
    $query = http_build_query($params);

    return 'books.php' . ($query !== '' ? '?' . $query : '');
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

/** Escaped value, or an em dash when the value is NULL or empty. */
function cell(mixed $value): string
{
    return ($value === null || $value === '') ? '—' : e((string) $value);
}

/* ------------------------------------------------------------------
 * Load categories (needed to validate the category filter)
 * ------------------------------------------------------------------ */

$categories = []; // id => name
$totalBooks = 0;
$filteredCount = 0;
$totalPages = 1;
$page = 1;
$rows = [];
$loadError = false;

$search = trim(get_string('q'));
if (!mb_check_encoding($search, 'UTF-8')) {
    $search = '';
}
$search = mb_substr($search, 0, SEARCH_MAX_CHARS);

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

$categoryFilter = '';

try {
    $catStmt = $pdo->prepare('SELECT id, name FROM categories ORDER BY name ASC, id ASC');
    $catStmt->execute();
    foreach ($catStmt->fetchAll(PDO::FETCH_ASSOC) as $cat) {
        $categories[(int) $cat['id']] = (string) $cat['name'];
    }

    // Category filter: "none", or the id of a category that actually exists.
    $rawCategory = get_string('category');
    if ($rawCategory === CATEGORY_NONE) {
        $categoryFilter = CATEGORY_NONE;
    } elseif (
        ctype_digit($rawCategory) && strlen($rawCategory) <= 10
        && array_key_exists((int) $rawCategory, $categories)
    ) {
        $categoryFilter = (string) (int) $rawCategory;
    }

    // Total number of book records (unfiltered).
    $totalBooks = (int) $pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();

    // Build the WHERE clause. Only fixed SQL fragments are added here;
    // every value is bound as a parameter.
    $conditions = [];
    $params     = [];

    if ($search !== '') {
        // Escape LIKE wildcards so "%" and "_" are searched literally.
        $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';

        $conditions[] = "(b.title LIKE :q_title ESCAPE '!'
                          OR b.author LIKE :q_author ESCAPE '!'
                          OR b.isbn LIKE :q_isbn ESCAPE '!')";
        $params[':q_title']  = $like;
        $params[':q_author'] = $like;
        $params[':q_isbn']   = $like;
    }
    if ($categoryFilter === CATEGORY_NONE) {
        $conditions[] = 'b.category_id IS NULL';
    } elseif ($categoryFilter !== '') {
        $conditions[]           = 'b.category_id = :category_id';
        $params[':category_id'] = (int) $categoryFilter;
    }
    if ($statusFilter !== '') {
        $conditions[]      = 'b.status = :status';
        $params[':status'] = $statusFilter;
    }

    $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';

    // Number of books matching the filters.
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM books b $where");
    foreach ($params as $name => $value) {
        $countStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $filteredCount = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($filteredCount / BOOKS_PER_PAGE));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * BOOKS_PER_PAGE;

    // One page of results. LEFT JOIN keeps books whose category_id is NULL.
    $listStmt = $pdo->prepare(
        "SELECT b.id, b.title, b.isbn, b.author, b.publisher, b.publication_year,
                b.shelf_location, b.total_copies, b.available_copies,
                b.status, b.created_at, c.name AS category_name
           FROM books b
           LEFT JOIN categories c ON c.id = b.category_id
           $where
          ORDER BY b.title ASC, b.id ASC
          LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $name => $value) {
        $listStmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $listStmt->bindValue(':limit', BOOKS_PER_PAGE, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('Admin books list error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $loadError = true;
}

$filters    = ['q' => $search, 'category' => $categoryFilter, 'status' => $statusFilter];
$hasFilters = ($search !== '' || $categoryFilter !== '' || $statusFilter !== '');

$csrfToken = auth_csrf_token();

// Range text such as "Showing 11–20 of 34".
$firstShown = $filteredCount > 0 ? (($page - 1) * BOOKS_PER_PAGE) + 1 : 0;
$lastShown  = $firstShown > 0 ? $firstShown + count($rows) - 1 : 0;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Book Management | Library Management System</title>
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
            max-width: 1200px;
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
            max-width: 1200px;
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
            grid-template-columns: 2fr 1.4fr 1fr auto;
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
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            padding: 10px 12px;
            text-align: left;
            font-size: 0.9rem;
            vertical-align: top;
        }

        thead th {
            background: #eaeff5;
            font-size: 0.8rem;
            color: var(--muted);
            white-space: nowrap;
        }

        tbody tr+tr td {
            border-top: 1px solid var(--border);
        }

        td.title {
            min-width: 180px;
            font-weight: 600;
            word-break: break-word;
        }

        td.num {
            text-align: right;
        }

        th.num {
            text-align: right;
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

        .tag.active {
            border-color: #1a6b3a;
            color: #1a6b3a;
            background: #e8f5ec;
        }

        .tag.archived {
            border-color: var(--muted);
            color: var(--muted);
        }

        .none {
            color: var(--muted);
            font-style: italic;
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

        @media (max-width: 900px) {
            .table-wrap {
                overflow: hidden;
            }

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

            td.num {
                text-align: left;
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
        <h1>Book Management</h1>

        <?php if ($loadError): ?>
            <div class="error" role="alert">
                We could not load the book list right now. Please try again later.
            </div>
        <?php else: ?>
            <p class="counts">
                Total books: <strong><?= e((string) $totalBooks) ?></strong>
                &middot;
                Matching: <strong><?= e((string) $filteredCount) ?></strong>
            </p>

            <form class="filters" method="get" action="books.php">
                <div class="search">
                    <label for="q">Search</label>
                    <input type="search" id="q" name="q" value="<?= e($search) ?>"
                        maxlength="<?= SEARCH_MAX_CHARS ?>"
                        placeholder="Title, author or ISBN">
                </div>
                <div>
                    <label for="category">Category</label>
                    <select id="category" name="category">
                        <option value="">All</option>
                        <option value="<?= e(CATEGORY_NONE) ?>" <?= $categoryFilter === CATEGORY_NONE ? ' selected' : '' ?>>Uncategorized</option>
                        <?php foreach ($categories as $catId => $catName): ?>
                            <option value="<?= e((string) $catId) ?>" <?= $categoryFilter === (string) $catId ? ' selected' : '' ?>><?= e($catName) ?></option>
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
                        <a class="clear" href="books.php">Clear filters</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($filteredCount === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($hasFilters): ?>
                            <strong>No books match your search or filters.</strong>
                            Try different keywords or <a href="books.php">clear the filters</a>.
                        <?php else: ?>
                            <strong>No books have been added yet.</strong>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Title</th>
                                <th>ISBN</th>
                                <th>Author</th>
                                <th>Category</th>
                                <th>Publisher</th>
                                <th>Year</th>
                                <th>Shelf</th>
                                <th class="num">Total</th>
                                <th class="num">Available</th>
                                <th>Status</th>
                                <th>Date added</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td data-label="Title" class="title"><?= e((string) $row['title']) ?></td>
                                    <td data-label="ISBN"><?= cell($row['isbn']) ?></td>
                                    <td data-label="Author"><?= e((string) $row['author']) ?></td>
                                    <td data-label="Category"><?php if ($row['category_name'] !== null): ?><?= e((string) $row['category_name']) ?><?php else: ?><span class="none">Uncategorized</span><?php endif; ?></td>
                                    <td data-label="Publisher"><?= cell($row['publisher']) ?></td>
                                    <td data-label="Year"><?= cell($row['publication_year']) ?></td>
                                    <td data-label="Shelf"><?= cell($row['shelf_location']) ?></td>
                                    <td data-label="Total copies" class="num"><?= e((string) $row['total_copies']) ?></td>
                                    <td data-label="Available" class="num"><?= e((string) $row['available_copies']) ?></td>
                                    <td data-label="Status"><span class="tag <?= e((string) $row['status']) ?>"><?= e(ucfirst((string) $row['status'])) ?></span></td>
                                    <td data-label="Date added"><?= e(format_date($row['created_at'] === null ? null : (string) $row['created_at'])) ?></td>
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
                                <a href="<?= e(books_url($filters, $page - 1)) ?>" rel="prev">Previous</a>
                            <?php else: ?>
                                <span class="disabled">Previous</span>
                            <?php endif; ?>

                            <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                                <?php if ($p === $page): ?>
                                    <span class="current" aria-current="page"><?= e((string) $p) ?></span>
                                <?php else: ?>
                                    <a href="<?= e(books_url($filters, $p)) ?>"><?= e((string) $p) ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>

                            <?php if ($page < $totalPages): ?>
                                <a href="<?= e(books_url($filters, $page + 1)) ?>" rel="next">Next</a>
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