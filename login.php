<?php

declare(strict_types=1);

/**
 * Login
 */

require_once __DIR__ . '/config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly'  => true,
        'cookie_samesite'  => 'Lax',
        'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
        'use_strict_mode'  => true,
    ]);
}

/* ------------------------------------------------------------------
 * Helpers
 * ------------------------------------------------------------------ */

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function post_string(string $key): string
{
    return (isset($_POST[$key]) && is_string($_POST[$key])) ? $_POST[$key] : '';
}

/** Dashboard path for a role, or null for an unknown role. */
function dashboard_for_role(string $role): ?string
{
    return match ($role) {
        'student' => 'student/dashboard.php',
        'admin'   => 'admin/dashboard.php',
        default   => null,
    };
}

/* ------------------------------------------------------------------
 * Constants
 * ------------------------------------------------------------------ */

const EMAIL_MAX          = 150; // users.email VARCHAR(150)
const PASSWORD_MAX_BYTES = 72;  // register.php never accepts longer passwords

// Valid bcrypt hash of a throwaway string. It is verified against when no
// account matches the email, so response time does not reveal whether the
// email exists.
const DUMMY_HASH = '$2y$10$YfQUtrB7MniHwEnG4b7FpONJ4uZmZ.EkjAZsa0EMS.ASiYR5Wjn1W';

/* ------------------------------------------------------------------
 * Already signed in? Go to the dashboard for the stored role.
 * ------------------------------------------------------------------ */

if (isset($_SESSION['user_id'], $_SESSION['role']) && is_string($_SESSION['role'])) {
    $target = dashboard_for_role($_SESSION['role']);
    if ($target !== null) {
        header('Location: ' . $target);
        exit;
    }
}

/* ------------------------------------------------------------------
 * Flash message (shown once, then cleared)
 * ------------------------------------------------------------------ */

$flashSuccess = null;
if (isset($_SESSION['flash_success']) && is_string($_SESSION['flash_success'])) {
    $flashSuccess = $_SESSION['flash_success'];
}
unset($_SESSION['flash_success']);

/* ------------------------------------------------------------------
 * CSRF token
 * ------------------------------------------------------------------ */

if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ------------------------------------------------------------------
 * Request handling
 * ------------------------------------------------------------------ */

$errors   = [];
$oldEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = post_string('csrf_token');

    if (!hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $errors['form'] = 'Your form session is invalid or has expired. Please try again.';
    } else {
        $email    = mb_strtolower(trim(post_string('email')));
        $password = post_string('password'); // never trimmed

        $oldEmail = $email;

        // --- Validate input
        if ($email === '') {
            $errors['email'] = 'Email address is required.';
        } elseif (mb_strlen($email) > EMAIL_MAX) {
            $errors['email'] = 'Please enter a valid email address.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        if ($password === '') {
            $errors['password'] = 'Password is required.';
        } elseif (strlen($password) > PASSWORD_MAX_BYTES) {
            // Cannot match any stored password; avoid hashing oversized input.
            $errors['form'] = 'Invalid email or password.';
        }

        // --- Authenticate
        if (!$errors) {
            try {
                if (!isset($pdo) || !($pdo instanceof PDO)) {
                    throw new RuntimeException('PDO connection ($pdo) is not available.');
                }

                $stmt = $pdo->prepare(
                    'SELECT id, full_name, password, role, status
                       FROM users
                      WHERE email = :email
                      LIMIT 1'
                );
                $stmt->execute([':email' => $email]);
                $user = $stmt->fetch();

                $hash       = ($user !== false) ? (string) $user['password'] : DUMMY_HASH;
                $passwordOk = password_verify($password, $hash);

                if ($user === false || !$passwordOk) {
                    // Same message for unknown email and wrong password.
                    $errors['form'] = 'Invalid email or password.';
                } elseif ($user['status'] !== 'active') {
                    // Only reached with the correct password, so this does
                    // not reveal anything to someone guessing credentials.
                    $errors['form'] = 'This account is inactive. Please contact the library for assistance.';
                } elseif (dashboard_for_role((string) $user['role']) === null) {
                    error_log('Login blocked: unexpected role for user id ' . $user['id']);
                    $errors['form'] = 'We could not sign you in. Please contact the library for assistance.';
                } else {
                    // Upgrade the stored hash if PHP's default algorithm/cost changed.
                    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                        try {
                            $upgrade = $pdo->prepare('UPDATE users SET password = :password WHERE id = :id');
                            $upgrade->execute([
                                ':password' => password_hash($password, PASSWORD_DEFAULT),
                                ':id'       => $user['id'],
                            ]);
                        } catch (PDOException $ex) {
                            error_log('Password rehash failed: ' . $ex->getMessage());
                        }
                    }

                    // Prevent session fixation.
                    session_regenerate_id(true);

                    $_SESSION['user_id']    = (int) $user['id'];
                    $_SESSION['role']       = (string) $user['role'];
                    $_SESSION['full_name']  = (string) $user['full_name'];
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    header('Location: ' . dashboard_for_role((string) $user['role']));
                    exit;
                }
            } catch (Throwable $ex) {
                error_log('Login error: ' . $ex->getMessage());
                $errors['form'] = 'We could not sign you in. Please try again later.';
            }
        }
    }

    // Form is being re-displayed: issue a fresh token.
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Log In | Library Management System</title>
    <style>
        :root {
            --bg: #f4f6fa;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --primary: #2864a5;
            --primary-dark: #1f5088;
            --border: #cfd7e3;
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
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            background: var(--bg);
            color: var(--text);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            line-height: 1.5;
        }

        .card {
            width: 100%;
            max-width: 440px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 32px 28px;
            box-shadow: 0 1px 3px rgba(16, 24, 40, .08);
        }


        .auth-brand { display: flex; align-items: center; gap: 10px; margin: 0 0 20px; font-size: 0.95rem; font-weight: 700; color: var(--text); }
        .auth-mark { display: grid; place-items: center; width: 38px; height: 38px; border-radius: 10px; background: #14263f; color: #fff; }
        .brand {
            margin: 0 0 4px;
            font-size: 0.9rem;
            color: var(--muted);
        }

        h1 {
            margin: 0 0 24px;
            font-size: 1.5rem;
        }

        .field {
            margin-bottom: 16px;
        }

        label {
            display: block;
            margin-bottom: 6px;
            font-weight: 600;
            font-size: 0.95rem;
        }

        input {
            width: 100%;
            padding: 10px 12px;
            font: inherit;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: #fff;
            color: var(--text);
        }

        input:focus {
            outline: 2px solid var(--primary);
            outline-offset: 1px;
            border-color: var(--primary);
        }

        input[aria-invalid="true"] {
            border-color: var(--error);
        }

        .error {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--error);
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

        button {
            width: 100%;
            padding: 11px 16px;
            font: inherit;
            font-weight: 600;
            color: #fff;
            background: var(--primary);
            border: 0;
            border-radius: 6px;
            cursor: pointer;
        }

        button:hover {
            background: var(--primary-dark);
        }

        button:disabled {
            opacity: 0.6;
            cursor: not-allowed;
        }

        .footer {
            margin: 20px 0 0;
            text-align: center;
            font-size: 0.95rem;
            color: var(--muted);
        }

        .footer a {
            color: var(--primary);
        }
    </style>
</head>

<body>
    <main class="card">
        <div class="auth-brand"><span class="auth-mark"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h4v16H4z"/><path d="M10 4h4v16h-4z"/><path d="M14.5 5.5l3.5-1 3 14.5-3.5 1z"/></svg></span><span>Library Management System</span></div>
        <h1>Log In</h1>

        <?php if ($flashSuccess !== null): ?>
            <div class="alert alert-success" role="status"><?= e($flashSuccess) ?></div>
        <?php endif; ?>

        <?php if (isset($errors['form'])): ?>
            <div class="alert alert-error" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>

        <form method="post" action="login.php" id="login-form" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email"
                    value="<?= e($oldEmail) ?>"
                    maxlength="<?= EMAIL_MAX ?>" autocomplete="email" required
                    <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="email_error"' : '' ?>>
                <?php if (isset($errors['email'])): ?>
                    <p class="error" id="email_error"><?= e($errors['email']) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password"
                    autocomplete="current-password" required
                    <?= isset($errors['password']) ? 'aria-invalid="true" aria-describedby="password_error"' : '' ?>>
                <?php if (isset($errors['password'])): ?>
                    <p class="error" id="password_error"><?= e($errors['password']) ?></p>
                <?php endif; ?>
            </div>

            <button type="submit" id="submit-btn">Log in</button>
        </form>

        <p class="footer">New student? <a href="register.php">Create an account</a></p>
    </main>

    <script>
        document.getElementById('login-form').addEventListener('submit', function() {
            var btn = document.getElementById('submit-btn');
            btn.disabled = true;
            btn.textContent = 'Logging in...';
        });
    </script>
</body>

</html>