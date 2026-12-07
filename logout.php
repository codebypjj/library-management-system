<?php

declare(strict_types=1);

/**
 * Logout
 */

$sessionOptions = [
    'cookie_httponly' => true,
    'cookie_samesite' => 'Lax',
    'use_strict_mode' => true,
];

if (session_status() === PHP_SESSION_NONE) {
    session_start($sessionOptions);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: login.php');
    exit;
}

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

// Remove all session data and destroy the server-side session.
$_SESSION = [];
session_destroy();

// Start a brand-new session (strict mode issues a new ID, and its cookie
// replaces the old one) solely to carry the confirmation message.
session_start($sessionOptions);
$_SESSION['flash_success'] = 'You have been logged out.';

header('Location: login.php');
exit;
