<?php

declare(strict_types=1);

/**
 * Logout
 */

$sessionOptions = [
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    'use_strict_mode' => true,
];

if (session_status() === PHP_SESSION_NONE) {
    session_start($sessionOptions);
}

// 1. Only POST may log out; anything else is sent to the login page.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

// 2. CSRF validation happens before anything is cleared or destroyed.
$submittedToken = (isset($_POST['csrf_token']) && is_string($_POST['csrf_token']))
    ? $_POST['csrf_token']
    : '';

if (
    empty($_SESSION['csrf_token'])
    || !is_string($_SESSION['csrf_token'])
    || !hash_equals($_SESSION['csrf_token'], $submittedToken)
) {
    http_response_code(403);
    exit('Invalid request.');
}

// 3. Clear all data held in the current session.
$_SESSION = [];

// 4. Destroy the server-side session. Read the cookie parameters first
//    (they reflect the options used by session_start above), then expire the
//    old session cookie with the same path, domain, secure, HttpOnly and
//    SameSite attributes so the browser matches and removes it.
$cookieParams = session_get_cookie_params();
$cookieName   = session_name();

session_destroy();

if (ini_get('session.use_cookies')) {
    setcookie($cookieName, '', [
        'expires'  => time() - 42000,
        'path'     => $cookieParams['path'],
        'domain'   => $cookieParams['domain'],
        'secure'   => $cookieParams['secure'],
        'httponly' => $cookieParams['httponly'],
        'samesite' => $cookieParams['samesite'] ?? 'Lax',
    ]);
}

// 5. Start a fresh session (strict mode issues a new ID) solely to carry
//    the logout confirmation message. Its Set-Cookie header is sent after
//    the expiry header above, so the browser ends up with the new cookie.
session_start($sessionOptions);
$_SESSION['flash_success'] = 'You have been logged out.';

// 6. Back to the login page.
header('Location: login.php');
exit;
