<?php

declare(strict_types=1);

/**
 * Admin category management: list, search by name, add and edit.
 * Deletion is intentionally not implemented.
 *
 * Writes use POST with the session CSRF token (auth_csrf_token(), compared
 * with hash_equals() as in logout.php) and Post/Redirect/Get on success.
 */

require_once __DIR__ . '/../includes/auth.php';

// Only active users whose role (read from the database) is 'admin'.
$user = require_role('admin');

const NAME_MAX         = 100;  // categories.name VARCHAR(100)
const DESCRIPTION_MAX  = 1000; // application limit (column is TEXT)
const SEARCH_MAX_CHARS = 100;

const MSG_NOT_FOUND = 'That category could not be found.';
const MSG_SAVE_FAIL = 'We could not save the category. Please try again later.';

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** A GET parameter as a string ('' if missing or not a plain string). */
function get_string(string $key): string
{
    return (isset($_GET[$key]) && is_string($_GET[$key])) ? $_GET[$key] : '';
}

/** A POST parameter as a string ('' if missing or not a plain string). */
function post_string(string $key): string
{
    return (isset($_POST[$key]) && is_string($_POST[$key])) ? $_POST[$key] : '';
}

/** A positive categories.id (INT UNSIGNED) from text, or null. */
function parse_id(string $raw): ?int
{
    if ($raw === '' || !ctype_digit($raw) || strlen($raw) > 10) {
        return null;
    }
    $id = (int) $raw;

    return ($id >= 1 && $id <= 4294967295) ? $id : null;
}

function clean_search(string $raw): string
{
    $search = trim($raw);
    if (!mb_check_encoding($search, 'UTF-8')) {
        return '';
    }

    return mb_substr($search, 0, SEARCH_MAX_CHARS);
}

/** URL of this page, optionally with a search term and an edit id. */
function categories_url(string $search = '', ?int $editId = null): string
{
    $params = [];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($editId !== null) {
        $params['edit'] = $editId;
    }
    $query = http_build_query($params);

    return 'categories.php' . ($query !== '' ? '?' . $query : '');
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

/**
 * Validate and normalize submitted category fields.
 *
 * @return array{name: string, description: string, errors: array<string, string>}
 */
function validate_category_input(string $rawName, string $rawDescription): array
{
    $errors      = [];
    $name        = '';
    $description = '';

    // --- Name: trim, collapse inner whitespace, 1-100 characters, no control characters
    if (!mb_check_encoding($rawName, 'UTF-8')) {
        $errors['name'] = 'Category name contains invalid characters.';
    } else {
        $collapsed = preg_replace('/\s+/u', ' ', trim($rawName));
        $name      = is_string($collapsed) ? $collapsed : '';

        if ($name === '') {
            $errors['name'] = 'Category name is required.';
        } elseif (mb_strlen($name) > NAME_MAX) {
            $errors['name'] = 'Category name must not exceed ' . NAME_MAX . ' characters.';
        } elseif (preg_match('/\p{C}/u', $name)) {
            $errors['name'] = 'Category name contains invalid characters.';
        }
    }

    // --- Description: optional, up to 1000 characters; newlines and tabs allowed
    if (!mb_check_encoding($rawDescription, 'UTF-8')) {
        $errors['description'] = 'Description contains invalid characters.';
    } else {
        $description = trim(str_replace(["\r\n", "\r"], "\n", $rawDescription));

        if (mb_strlen($description) > DESCRIPTION_MAX) {
            $errors['description'] = 'Description must not exceed ' . DESCRIPTION_MAX . ' characters.';
        } elseif (preg_match('/[^\P{C}\n\t]/u', $description)) {
            $errors['description'] = 'Description contains invalid characters.';
        }
    }

    return ['name' => $name, 'description' => $description, 'errors' => $errors];
}

/** Fetch one category by id, or null if it does not exist. */
function find_category(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, description FROM categories WHERE id = :id');
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * Is the name already used by another category? The comparison uses the
 * column's collation (utf8mb4_unicode_ci), exactly like the UNIQUE index,
 * so "fiction" and "Fiction" count as the same name.
 */
function name_taken(PDO $pdo, string $name, ?int $excludeId = null): bool
{
    $sql = 'SELECT id FROM categories WHERE name = :name';
    if ($excludeId !== null) {
        $sql .= ' AND id <> :id';
    }
    $sql .= ' LIMIT 1';

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':name', $name, PDO::PARAM_STR);
    if ($excludeId !== null) {
        $stmt->bindValue(':id', $excludeId, PDO::PARAM_INT);
    }
    $stmt->execute();

    return $stmt->fetchColumn() !== false;
}

/* ------------------------------------------------------------------
 * State
 * ------------------------------------------------------------------ */

$csrfToken = auth_csrf_token();

// Success message left by a previous request (Post/Redirect/Get); shown once.
$flashSuccess = null;
if (isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success'])) {
    $flashSuccess = $_SESSION['flash_success'];
}
unset($_SESSION['flash_success']);

$search     = clean_search(get_string('q'));
$editId     = null;                                  // set when the form is in edit mode
$formValues = ['name' => '', 'description' => ''];
$formErrors = [];                                    // keys: name, description, form
$loadError  = false;

/* ------------------------------------------------------------------
 * POST: create / update
 * ------------------------------------------------------------------ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $search = clean_search(post_string('q'));
    $action = post_string('action');

    if (!in_array($action, ['create', 'update'], true)) {
        http_response_code(400);
        $formErrors['form'] = 'Invalid request.';
    } else {
        $input      = validate_category_input(post_string('name'), post_string('description'));
        $formValues = ['name' => $input['name'], 'description' => $input['description']];
        $formErrors = $input['errors'];
        $postedId   = ($action === 'update') ? parse_id(post_string('id')) : null;
        $editId     = $postedId;

        if (!hash_equals($csrfToken, post_string('csrf_token'))) {
            http_response_code(403);
            $formErrors = ['form' => 'Your form session is invalid or has expired. Please try again.'];
        } elseif ($action === 'update' && $postedId === null) {
            $formErrors = ['form' => MSG_NOT_FOUND];
            $formValues = ['name' => '', 'description' => ''];
        } else {
            try {
                if ($action === 'update' && find_category($pdo, (int) $postedId) === null) {
                    // Preserve update mode. The ID is revalidated on every submission.
                    $editId = $postedId;
                    $formErrors = ['form' => MSG_NOT_FOUND];
                } elseif (!$formErrors) {
                    $name        = $input['name'];
                    $description = ($input['description'] === '') ? null : $input['description'];

                    if (name_taken($pdo, $name, $postedId)) {
                        $formErrors['name'] = 'A category with this name already exists. Please choose a different name.';
                    } else {
                        if ($action === 'create') {
                            $stmt = $pdo->prepare(
                                'INSERT INTO categories (name, description) VALUES (:name, :description)'
                            );
                            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
                            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                            $stmt->execute();

                            $_SESSION['flash_success'] = 'Category added.';
                            header('Location: ' . categories_url());
                        } else {
                            $stmt = $pdo->prepare(
                                'UPDATE categories SET name = :name, description = :description WHERE id = :id'
                            );
                            $stmt->bindValue(':name', $name, PDO::PARAM_STR);
                            $stmt->bindValue(':description', $description, $description === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                            $stmt->bindValue(':id', (int) $postedId, PDO::PARAM_INT);
                            $stmt->execute();

                            $_SESSION['flash_success'] = 'Category updated.';
                            header('Location: ' . categories_url($search));
                        }
                        exit;
                    }
                }
            } catch (PDOException $ex) {
                // 23000 = integrity violation: another request took the same
                // name between our check and the write (UNIQUE index on name).
                if ($ex->getCode() === '23000') {
                    $formErrors = ['name' => 'A category with this name already exists. Please choose a different name.'];
                } else {
                    error_log('Admin categories save error (user ' . $user['id'] . '): ' . $ex->getMessage());
                    $formErrors = ['form' => MSG_SAVE_FAIL];
                }
            } catch (Throwable $ex) {
                error_log('Admin categories save error (user ' . $user['id'] . '): ' . $ex->getMessage());
                $formErrors = ['form' => MSG_SAVE_FAIL];
            }
        }
    }
} elseif (isset($_GET['edit'])) {
    /* --------------------------------------------------------------
     * GET ?edit=ID: open the edit form for an existing category
     * -------------------------------------------------------------- */
    $requestedId = is_string($_GET['edit']) ? parse_id($_GET['edit']) : null;

    if ($requestedId === null) {
        $formErrors['form'] = MSG_NOT_FOUND;
    } else {
        try {
            $category = find_category($pdo, $requestedId);
            if ($category === null) {
                $formErrors['form'] = MSG_NOT_FOUND;
            } else {
                $editId     = (int) $category['id'];
                $formValues = [
                    'name'        => (string) $category['name'],
                    'description' => (string) ($category['description'] ?? ''),
                ];
            }
        } catch (Throwable $ex) {
            error_log('Admin categories edit load error (user ' . $user['id'] . '): ' . $ex->getMessage());
            $loadError = true;
        }
    }
}

/* ------------------------------------------------------------------
 * Load the list
 * ------------------------------------------------------------------ */

$totalCategories = 0;
$rows            = [];

try {
    // Total number of categories (unfiltered).
    $totalCategories = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();

    $where  = '';
    $params = [];
    if ($search !== '') {
        // Escape LIKE wildcards so "%" and "_" are searched literally.
        $where = "WHERE name LIKE :q ESCAPE '!'";
        $params[':q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
    }

    $listStmt = $pdo->prepare(
        "SELECT id, name, description, created_at
           FROM categories
           $where
          ORDER BY name ASC, id ASC"
    );
    foreach ($params as $paramName => $value) {
        $listStmt->bindValue($paramName, $value, PDO::PARAM_STR);
    }
    $listStmt->execute();
    $rows = $listStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('Admin categories list error (user ' . $user['id'] . '): ' . $ex->getMessage());
    $loadError = true;
}

$matching = count($rows);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Category Management | Library Management System</title>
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
            --success: #1a6b3a;
            --success-bg: #e8f5ec;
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

        h2 {
            margin: 0 0 12px;
            font-size: 1.1rem;
        }

        .counts {
            margin: 0 0 20px;
            color: var(--muted);
        }

        .counts strong {
            color: var(--text);
        }

        .alert {
            margin-bottom: 20px;
            padding: 10px 12px;
            border: 1px solid;
            border-radius: 6px;
            font-size: 0.95rem;
        }

        .alert-error {
            border-color: var(--error);
            background: var(--error-bg);
            color: var(--error);
        }

        .alert-success {
            border-color: var(--success);
            background: var(--success-bg);
            color: var(--success);
        }

        .panel {
            margin-bottom: 20px;
            padding: 16px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .field {
            margin-bottom: 14px;
        }

        .field label,
        .search label {
            display: block;
            margin-bottom: 4px;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .hint {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--muted);
        }

        .field-error {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--error);
        }

        input[type="text"],
        input[type="search"],
        textarea {
            width: 100%;
            padding: 9px 10px;
            font: inherit;
            color: var(--text);
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 6px;
        }

        textarea {
            resize: vertical;
            min-height: 80px;
        }

        input:focus,
        textarea:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
        }

        [aria-invalid="true"] {
            border-color: var(--error);
        }

        .form-actions,
        .search-row {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
        }

        .search-row .search {
            flex: 1 1 260px;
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

        .btn:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .link {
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

        tr.editing td {
            background: #eef4fb;
        }

        td.name {
            font-weight: 600;
            word-break: break-word;
        }

        td.desc {
            white-space: pre-line;
            word-break: break-word;
        }

        .none {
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

        @media (max-width: 640px) {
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
        <h1>Category Management</h1>

        <?php if ($flashSuccess !== null): ?>
            <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
        <?php endif; ?>

        <?php if ($loadError): ?>
            <div class="alert alert-error" role="alert">
                We could not load the categories right now. Please try again later.
            </div>
        <?php else: ?>
            <p class="counts">
                Total categories: <strong><?= e((string) $totalCategories) ?></strong>
                &middot;
                Matching: <strong><?= e((string) $matching) ?></strong>
            </p>

            <section class="panel">
                <h2><?= $editId !== null ? 'Edit category' : 'Add category' ?></h2>

                <?php if (isset($formErrors['form'])): ?>
                    <div class="alert alert-error" role="alert"><?= e($formErrors['form']) ?></div>
                <?php endif; ?>

                <form method="post" action="categories.php" id="category-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="<?= $editId !== null ? 'update' : 'create' ?>">
                    <?php if ($editId !== null): ?>
                        <input type="hidden" name="id" value="<?= e((string) $editId) ?>">
                    <?php endif; ?>
                    <input type="hidden" name="q" value="<?= e($search) ?>">

                    <div class="field">
                        <label for="name">Name</label>
                        <input type="text" id="name" name="name" value="<?= e($formValues['name']) ?>"
                            maxlength="<?= NAME_MAX ?>" required
                            <?= isset($formErrors['name']) ? 'aria-invalid="true" aria-describedby="name_error"' : '' ?>>
                        <?php if (isset($formErrors['name'])): ?>
                            <p class="field-error" id="name_error"><?= e($formErrors['name']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="field">
                        <label for="description">Description (optional)</label>
                        <textarea id="description" name="description" rows="3"
                            maxlength="<?= DESCRIPTION_MAX ?>"
                            <?= isset($formErrors['description']) ? 'aria-invalid="true" aria-describedby="description_error"' : '' ?>><?= e($formValues['description']) ?></textarea>
                        <?php if (isset($formErrors['description'])): ?>
                            <p class="field-error" id="description_error"><?= e($formErrors['description']) ?></p>
                        <?php endif; ?>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn" id="save-btn"><?= $editId !== null ? 'Save changes' : 'Add category' ?></button>
                        <?php if ($editId !== null): ?>
                            <a class="link" href="<?= e(categories_url($search)) ?>">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </section>

            <form class="panel" method="get" action="categories.php">
                <div class="search-row">
                    <div class="search">
                        <label for="q">Search by name</label>
                        <input type="search" id="q" name="q" value="<?= e($search) ?>"
                            maxlength="<?= SEARCH_MAX_CHARS ?>" placeholder="Category name">
                    </div>
                    <button type="submit" class="btn">Search</button>
                    <?php if ($search !== ''): ?>
                        <a class="link" href="categories.php">Clear search</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if ($matching === 0): ?>
                <div class="table-wrap">
                    <div class="empty">
                        <?php if ($search !== ''): ?>
                            <strong>No categories match your search.</strong>
                            Try a different name or <a href="categories.php">clear the search</a>.
                        <?php else: ?>
                            <strong>No categories have been added yet.</strong>
                            Use the form above to add the first one.
                        <?php endif; ?>
                    </div>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Description</th>
                                <th>Created</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $row): ?>
                                <tr<?= $editId !== null && (int) $row['id'] === $editId ? ' class="editing"' : '' ?>>
                                    <td data-label="Name" class="name"><?= e((string) $row['name']) ?></td>
                                    <td data-label="Description" class="desc"><?php if ($row['description'] !== null && $row['description'] !== ''): ?><?= e((string) $row['description']) ?><?php else: ?><span class="none">—</span><?php endif; ?></td>
                                    <td data-label="Created"><?= e(format_date($row['created_at'] === null ? null : (string) $row['created_at'])) ?></td>
                                    <td data-label="Action"><a class="link" href="<?= e(categories_url($search, (int) $row['id'])) ?>">Edit</a></td>
                                    </tr>
                                <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </main>

    <script>
        // Discourage double submission; the server-side duplicate check and the
        // UNIQUE index on categories.name remain the real safeguards.
        var form = document.getElementById('category-form');
        if (form) {
            form.addEventListener('submit', function() {
                document.getElementById('save-btn').disabled = true;
            });
        }
    </script>
</body>

</html>