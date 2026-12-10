<?php

declare(strict_types=1);

/**
 * Shared authentication guard.
 *
 * Usage on a protected page (at the top of the file):
 *
 *   require_once __DIR__ . '/../includes/auth.php';
 *   $user = require_role('student');   // or require_login() for any role
 *
 * Including this file starts the session (same options as login.php and
 * logout.php) and loads config/database.php, so $pdo is available afterwards.
 *
 * Session keys written by login.php and read here: user_id (int), role,
 * full_name, csrf_token.
 *
 * On every protected request the account is re-read from the database, so a
 * deactivated user or a changed role takes effect immediately rather than
 * when the session expires. The role is never read from the URL or a form.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        'use_strict_mode' => true,
    ]);
}

require_once __DIR__ . '/../config/database.php';

if (!function_exists('require_login')) {

    /** The PDO connection created by config/database.php. */
    function auth_pdo(): PDO
    {
        global $pdo;

        if (!($pdo instanceof PDO)) {
            throw new RuntimeException('PDO connection ($pdo) is not available.');
        }

        return $pdo;
    }

    /**
     * Relative URL to login.php, correct for the page that is running.
     * Pages in the project root get "login.php"; pages one folder down
     * (student/, admin/) get "../login.php", and so on.
     */
    function auth_login_url(): string
    {
        $prefix = '';

        $root   = realpath(__DIR__ . '/..');
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : false;

        if ($root !== false && $script !== false) {
            $root   = rtrim(str_replace('\\', '/', $root), '/') . '/';
            $script = str_replace('\\', '/', $script);

            if (strncasecmp($script, $root, strlen($root)) === 0) {
                $prefix = str_repeat('../', substr_count(substr($script, strlen($root)), '/'));
            }
        }

        return $prefix . 'login.php';
    }

    function auth_redirect_to_login(): never
    {
        header('Location: ' . auth_login_url());
        exit;
    }

    /** Remove all session data, destroy the session and expire its cookie. */
    function auth_destroy_session(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();
    }

    /** The session CSRF token (created if missing), for POST forms such as logout. */
    function auth_csrf_token(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    /**
     * Require a signed-in, active user.
     *
     * Not signed in            -> redirect to login.php
     * Malformed session data   -> session destroyed, redirect to login.php
     * Account missing/inactive -> session destroyed, redirect to login.php
     *
     * @return array{id: int, full_name: string, role: string}
     */
    function require_login(): array
    {
        // Authenticated pages must not be served from the browser cache
        // (for example with the Back button after logging out).
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: same-origin');

        $allowedRoles = ['student', 'admin'];

        if (!isset($_SESSION['user_id'])) {
            auth_redirect_to_login();
        }

        $sessionUserId = $_SESSION['user_id'];
        $sessionRole   = $_SESSION['role'] ?? null;

        if (
            !is_int($sessionUserId)
            || $sessionUserId < 1
            || !is_string($sessionRole)
            || !in_array($sessionRole, $allowedRoles, true)
        ) {
            auth_destroy_session();
            auth_redirect_to_login();
        }

        try {
            $stmt = auth_pdo()->prepare(
                'SELECT id, full_name, role, status
                   FROM users
                  WHERE id = :id
                  LIMIT 1'
            );
            $stmt->execute([':id' => $sessionUserId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $ex) {
            // Fail closed: never let someone through if we cannot verify them.
            error_log('Auth guard error: ' . $ex->getMessage());
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Something went wrong. Please try again later.');
        }

        if (
            $row === false
            || $row['status'] !== 'active'
            || !in_array($row['role'], $allowedRoles, true)
        ) {
            auth_destroy_session();
            auth_redirect_to_login();
        }

        // The database is the source of truth; keep the session in step.
        $_SESSION['role']      = (string) $row['role'];
        $_SESSION['full_name'] = (string) $row['full_name'];

        return [
            'id'        => (int) $row['id'],
            'full_name' => (string) $row['full_name'],
            'role'      => (string) $row['role'],
        ];
    }

    /**
     * Require a signed-in, active user with one of the given roles.
     *
     * Wrong role -> HTTP 403. This is deliberately not a redirect:
     * login.php sends signed-in users to their own dashboard, so redirecting
     * a wrong-role user back there could create a redirect loop.
     *
     * @param string|string[] $roles
     * @return array{id: int, full_name: string, role: string}
     */
    function require_role(string|array $roles): array
    {
        $user = require_login();

        if (!in_array($user['role'], (array) $roles, true)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('403 Forbidden: you do not have permission to view this page.');
        }

        return $user;
    }
}
