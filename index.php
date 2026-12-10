<?php

declare(strict_types=1);

/**
 * Site entry point: send visitors to the right place.
 * Signed-in users go to their dashboard; everyone else goes to the login page.
 * (login.php performs the same role-based redirect, so this stays in step with it.)
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        'use_strict_mode' => true,
    ]);
}

$target = 'login.php';

if (isset($_SESSION['user_id'], $_SESSION['role']) && is_string($_SESSION['role'])) {
    $target = match ($_SESSION['role']) {
        'admin'   => 'admin/dashboard.php',
        'student' => 'student/dashboard.php',
        default   => 'login.php',
    };
}

header('Location: ' . $target);
exit;
