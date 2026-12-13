<?php

declare(strict_types=1);

/**
 * Shared portal layout (sidebar, top bar, page wrapper) and UI helpers.
 *
 * Usage in a protected page, after require_role():
 *
 *   require_once __DIR__ . '/../includes/layout.php';
 *   ui_page_start([
 *       'title'    => 'Book Management',        // <title> and <h1>
 *       'subtitle' => 'Add, update and archive books.',
 *       'role'     => 'admin',                  // 'admin' | 'student'
 *       'active'   => 'books',                  // key from ui_nav_items()
 *       'user'     => $admin,                   // array with full_name
 *       'actions'  => '<a class="btn" ...>',    // optional trusted HTML
 *   ]);
 *   ... page content ...
 *   ui_page_end();
 *
 * Page-specific CSS goes in $extraCss (a trusted string) or a <style> block
 * inside the content; shared styles live in assets/css/app.css.
 * This file only outputs markup. It never reads or writes application data
 * other than a pending-request count shown in the admin sidebar.
 */

require_once __DIR__ . '/auth.php';

if (!function_exists('ui_e')) {

    function ui_e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Relative prefix from the running script back to the project root ('' or '../'). */
    function ui_root(): string
    {
        $root   = realpath(__DIR__ . '/..');
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;

        if ($root === false || $script === false) {
            return '../';
        }

        $root   = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $script = str_replace('\\', '/', $script);

        if (strncasecmp($script, $root, strlen($root)) !== 0) {
            return '../';
        }

        return str_repeat('../', substr_count(substr($script, strlen($root)), '/'));
    }

    /** Inline SVG icon (Feather-style paths, no external requests). */
    function ui_icon(string $name, string $class = ''): string
    {
        static $paths = [
            'book'      => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
            'home'      => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>',
            'library'   => '<path d="M4 4h4v16H4z"/><path d="M10 4h4v16h-4z"/><path d="M16.5 5.5l3.5-1 3 14.5-3.5 1z" transform="translate(-2 0)"/>',
            'tag'       => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.5"/>',
            'users'     => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
            'inbox'     => '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
            'clock'     => '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
            'clipboard' => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><rect x="8" y="2" width="8" height="4" rx="1"/>',
            'return'    => '<path d="M9 14L4 9l5-5"/><path d="M20 20v-7a4 4 0 0 0-4-4H4"/>',
            'logout'    => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>',
            'menu'      => '<path d="M3 6h18M3 12h18M3 18h18"/>',
            'search'    => '<circle cx="11" cy="11" r="8"/><path d="M21 21l-4.35-4.35"/>',
            'plus'      => '<path d="M12 5v14M5 12h14"/>',
            'edit'      => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.12 2.12 0 0 1 3 3L12 15l-4 1 1-4z"/>',
            'archive'   => '<path d="M21 8v13H3V8"/><path d="M1 3h22v5H1z"/><path d="M10 12h4"/>',
            'check'     => '<path d="M20 6L9 17l-5-5"/>',
            'x'         => '<path d="M18 6L6 18M6 6l12 12"/>',
            'alert'     => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><path d="M12 9v4M12 17h.01"/>',
            'info'      => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
            'calendar'  => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
            'coins'     => '<circle cx="12" cy="12" r="9"/><path d="M14.5 9a2.5 2.5 0 0 0-2.5-1.5c-1.4 0-2.5.8-2.5 2s1 1.7 2.5 2 2.5.8 2.5 2-1.1 2-2.5 2A2.5 2.5 0 0 1 9.5 14.5M12 6v1.5M12 16.5V18"/>',
            'bookmark'  => '<path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/>',
        ];

        $svg = $paths[$name] ?? $paths['info'];

        return '<svg class="icon' . ($class !== '' ? ' ' . ui_e($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . $svg . '</svg>';
    }

    /**
     * Sidebar items per role. Keys are the 'active' values pages pass in.
     *
     * @return array<string, array{label: string, href: string, icon: string}>
     */
    function ui_nav_items(string $role): array
    {
        if ($role === 'admin') {
            return [
                'dashboard'       => ['label' => 'Dashboard',       'href' => 'dashboard.php',       'icon' => 'home'],
                'books'           => ['label' => 'Books',           'href' => 'books.php',           'icon' => 'book'],
                'categories'      => ['label' => 'Categories',      'href' => 'categories.php',      'icon' => 'tag'],
                'users'           => ['label' => 'Users',           'href' => 'users.php',           'icon' => 'users'],
                'borrow_requests' => ['label' => 'Borrow Requests', 'href' => 'borrow_requests.php', 'icon' => 'inbox'],
                'borrowings'      => ['label' => 'Borrowings',      'href' => 'borrowings.php',      'icon' => 'clipboard'],
                'returns'         => ['label' => 'Returns',         'href' => 'returns.php',         'icon' => 'return'],
                'fines'           => ['label' => 'Fines',           'href' => 'fines.php',           'icon' => 'coins'],
                'appointments'    => ['label' => 'Appointments',    'href' => 'appointments.php',    'icon' => 'calendar'],
            ];
        }

        return [
            'dashboard'  => ['label' => 'Dashboard',     'href' => 'dashboard.php',  'icon' => 'home'],
            'books'      => ['label' => 'Browse Books',  'href' => 'books.php',      'icon' => 'book'],
            'requests'   => ['label' => 'My Requests',   'href' => 'requests.php',   'icon' => 'clock'],
            'borrowings' => ['label' => 'My Borrowings', 'href' => 'borrowings.php', 'icon' => 'clipboard'],
            'fines'      => ['label' => 'My Fines',       'href' => 'fines.php',      'icon' => 'coins'],
            'appointments' => ['label' => 'My Appointments', 'href'  => 'appointments.php', 'icon'  => 'calendar'],
        ];
    }

    /** Pending borrow-request count for the admin sidebar; 0 if it cannot be read. */
    function ui_pending_requests(): int
    {
        try {
            return (int) auth_pdo()
                ->query("SELECT COUNT(*) FROM borrow_requests WHERE status = 'pending'")
                ->fetchColumn();
        } catch (Throwable $ex) {
            error_log('Sidebar pending count failed: ' . $ex->getMessage());
            return 0;
        }
    }

    /**
     * Status badge. Known statuses get a fixed tone so the same word always
     * looks the same on every page.
     */
    function ui_badge(string $label, ?string $tone = null): string
    {
        static $tones = [
            // borrow_requests
            'pending' => 'warning',
            'approved' => 'success',
            'rejected' => 'danger',
            'cancelled' => 'neutral',
            // borrowings
            'borrowed' => 'info',
            'returned' => 'success',
            'lost' => 'danger',
            'overdue' => 'danger',
            // books / users
            'active' => 'success',
            'archived' => 'neutral',
            'inactive' => 'neutral',
            'available' => 'success',
            'unavailable' => 'danger',
            // returns
            'good' => 'success',
            'damaged' => 'warning',
            // fines (overdue, damaged and lost reuse the tones above)
            'unpaid' => 'danger',
            'paid' => 'success',
            'waived' => 'neutral',
            // misc
            'admin' => 'purple',
            'student' => 'info',
            'due soon' => 'warning',
        ];

        $key  = strtolower(trim($label));
        $tone = $tone ?? ($tones[$key] ?? 'neutral');

        return '<span class="badge badge-' . ui_e($tone) . '">' . ui_e(ucfirst($label)) . '</span>';
    }

    /** Alert box. $type: success | error | warning | info. */
    function ui_alert(string $type, string $message): string
    {
        $icon = match ($type) {
            'success' => 'check',
            'error', 'warning' => 'alert',
            default => 'info',
        };
        $role = ($type === 'error') ? 'alert' : 'status';

        return '<div class="alert alert-' . ui_e($type) . '" role="' . $role . '">'
            . ui_icon($icon) . '<div>' . ui_e($message) . '</div></div>';
    }

    /** Inventory indicator: "3 of 5 available" with a small bar. */
    function ui_stock(int $available, int $total): string
    {
        $pct   = $total > 0 ? max(0, min(100, (int) round($available / $total * 100))) : 0;
        $class = $available <= 0 ? 'out' : (($total > 0 && $available / $total <= 0.25) ? 'low' : '');

        return '<span class="stock ' . $class . '">'
            . '<span class="stock-bar"><span style="width:' . $pct . '%"></span></span>'
            . '<span>' . $available . ' of ' . $total . '</span></span>';
    }

    /** Empty state block. $actionHtml is trusted HTML (e.g. a link button). */
    function ui_empty(string $title, string $text = '', string $icon = 'book', string $actionHtml = ''): string
    {
        return '<div class="empty">' . ui_icon($icon)
            . '<h3>' . ui_e($title) . '</h3>'
            . ($text !== '' ? '<p>' . ui_e($text) . '</p>' : '')
            . $actionHtml . '</div>';
    }

    /**
     * Opens the page: <html>, <head>, sidebar, top bar and <main>.
     *
     * @param array{title: string, role: string, active: string, user: array, subtitle?: string,
     *              actions?: string, extra_css?: string, heading?: bool} $opts
     */
    function ui_page_start(array $opts): void
    {
        $role     = ($opts['role'] ?? 'student') === 'admin' ? 'admin' : 'student';
        $title    = (string) ($opts['title'] ?? '');
        $active   = (string) ($opts['active'] ?? '');
        $user     = is_array($opts['user'] ?? null) ? $opts['user'] : [];
        $root     = ui_root();
        $items    = ui_nav_items($role);
        $csrf     = auth_csrf_token();
        $portal   = $role === 'admin' ? 'Administration Portal' : 'Student Portal';
        $account  = $role === 'admin' ? 'Administrator account' : 'Student account';
        $workspace = $role === 'admin' ? 'Administration Workspace' : 'Student Workspace';
        $pending  = ($role === 'admin') ? ui_pending_requests() : 0;

        echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n";
        echo '<meta charset="UTF-8">' . "\n";
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
        echo '<title>' . ui_e($title) . ' | Library Management System</title>' . "\n";
        echo '<link rel="stylesheet" href="' . ui_e($root) . 'assets/css/app.css">' . "\n";
        if (!empty($opts['extra_css'])) {
            echo '<style>' . $opts['extra_css'] . '</style>' . "\n";   // trusted, page-local CSS only
        }
        echo "</head>\n<body>\n<div class=\"app-shell\">\n";

        echo '<aside class="sidebar" id="sidebar">';
        echo '<div class="brand"><div class="brand-mark">' . ui_icon('library') . '</div><div>'
            . '<div class="brand-name">Library System</div><div class="brand-sub">' . ui_e($portal) . '</div></div></div>';
        echo '<div class="nav-label">' . ($role === 'admin' ? 'Management' : 'My library') . '</div>';
        echo '<nav class="nav-links" aria-label="' . ui_e($role === 'admin' ? 'Administrator' : 'Student') . ' navigation">';

        foreach ($items as $key => $item) {
            $isActive = ($key === $active);
            echo '<a class="nav-link' . ($isActive ? ' active' : '') . '" href="' . ui_e($item['href']) . '"'
                . ($isActive ? ' aria-current="page"' : '') . '>'
                . ui_icon($item['icon']) . '<span>' . ui_e($item['label']) . '</span>';
            if ($key === 'borrow_requests' && $pending > 0) {
                echo '<span class="nav-badge" title="Pending requests">' . $pending . '</span>';
            }
            echo '</a>';
        }

        echo '</nav><div class="sidebar-bottom">';
        echo '<div class="user-name">' . ui_e($user['full_name'] ?? '') . '</div>';
        echo '<div class="user-role">' . ui_e($account) . '</div>';
        echo '<form method="post" action="' . ui_e($root) . 'logout.php">'
            . '<input type="hidden" name="csrf_token" value="' . ui_e($csrf) . '">'
            . '<button type="submit" class="logout">' . ui_icon('logout') . 'Log out</button></form>';
        echo '</div></aside>';
        echo '<div class="sidebar-overlay" aria-hidden="true"></div>';

        echo '<div class="main-area"><header class="topbar"><div class="topbar-left">'
            . '<button type="button" class="menu-btn" data-nav-toggle aria-controls="sidebar" aria-expanded="false" aria-label="Toggle navigation">'
            . ui_icon('menu') . '</button>'
            . '<div><div class="topbar-label">Library Management System</div>'
            . '<div class="topbar-title">' . ui_e($workspace) . '</div></div></div>'
            . '<span class="portal-tag">' . ($role === 'admin' ? 'Admin portal' : 'Student portal') . '</span></header>';

        echo '<main class="page" id="main">';

        if (($opts['heading'] ?? true) !== false) {
            echo '<div class="page-header"><div><h1>' . ui_e($title) . '</h1>';
            if (!empty($opts['subtitle'])) {
                echo '<p class="subtitle">' . ui_e($opts['subtitle']) . '</p>';
            }
            echo '</div>';
            if (!empty($opts['actions'])) {
                echo '<div class="page-actions">' . $opts['actions'] . '</div>';   // trusted HTML from the page
            }
            echo '</div>';
        }
    }

    function ui_page_end(): void
    {
        echo '</main></div></div>' . "\n";
        echo '<script src="' . ui_e(ui_root()) . 'assets/js/app.js"></script>' . "\n";
        echo "</body>\n</html>\n";
    }
}
