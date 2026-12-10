<?php

declare(strict_types=1);

/**
 * Student Registration
 */

require_once __DIR__ . '/config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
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

/**
 * Returns which of the given email / student number already exist.
 *
 * @return array{email: bool, student_number: bool}
 */
function find_conflicts(PDO $pdo, string $email, string $studentNumber): array
{
    $stmt = $pdo->prepare(
        'SELECT email, student_number
           FROM users
          WHERE email = :email OR student_number = :student_number'
    );
    $stmt->execute([
        ':email'          => $email,
        ':student_number' => $studentNumber,
    ]);

    $conflicts = ['email' => false, 'student_number' => false];

    // The column collation is utf8mb4_unicode_ci (case-insensitive), so the
    // comparison here mirrors what the UNIQUE indexes enforce.
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (mb_strtolower((string) $row['email']) === mb_strtolower($email)) {
            $conflicts['email'] = true;
        }
        if (
            $row['student_number'] !== null
            && mb_strtolower((string) $row['student_number']) === mb_strtolower($studentNumber)
        ) {
            $conflicts['student_number'] = true;
        }
    }

    return $conflicts;
}

/* ------------------------------------------------------------------
 * CSRF token
 * ------------------------------------------------------------------ */

if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ------------------------------------------------------------------
 * Request handling
 * ------------------------------------------------------------------ */

const FULL_NAME_MAX      = 150; // users.full_name VARCHAR(150)
const EMAIL_MAX          = 150; // users.email VARCHAR(150)
const STUDENT_NUMBER_MAX = 50;  // users.student_number VARCHAR(50)
const PASSWORD_MIN       = 8;
const PASSWORD_MAX_BYTES = 72;  // bcrypt (PASSWORD_DEFAULT) ignores bytes beyond 72

$errors = [];
$old    = ['full_name' => '', 'student_number' => '', 'email' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = post_string('csrf_token');

    if (!hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $errors['form'] = 'Your form session is invalid or has expired. Please try again.';
    } else {
        $fullName        = post_string('full_name');
        $studentNumber   = trim(post_string('student_number'));
        $email           = trim(post_string('email'));
        $password        = post_string('password');         // never trimmed
        $confirmPassword = post_string('confirm_password');

        // --- Full name: trim and collapse internal whitespace
        if (mb_check_encoding($fullName, 'UTF-8')) {
            $collapsed = preg_replace('/\s+/u', ' ', trim($fullName));
            $fullName  = is_string($collapsed) ? $collapsed : '';
        } else {
            $fullName = '';
        }

        // --- Email: normalize to lowercase
        $email = mb_strtolower($email);

        // Keep non-sensitive values for re-display
        $old = [
            'full_name'      => $fullName,
            'student_number' => $studentNumber,
            'email'          => $email,
        ];

        // --- Validate full name
        if ($fullName === '') {
            $errors['full_name'] = 'Full name is required.';
        } elseif (mb_strlen($fullName) < 2) {
            $errors['full_name'] = 'Full name must be at least 2 characters.';
        } elseif (mb_strlen($fullName) > FULL_NAME_MAX) {
            $errors['full_name'] = 'Full name must not exceed ' . FULL_NAME_MAX . ' characters.';
        } elseif (preg_match('/[\p{C}]/u', $fullName)) {
            $errors['full_name'] = 'Full name contains invalid characters.';
        }

        // --- Validate student number
        if ($studentNumber === '') {
            $errors['student_number'] = 'Student number is required.';
        } elseif (strlen($studentNumber) > STUDENT_NUMBER_MAX) {
            $errors['student_number'] = 'Student number must not exceed ' . STUDENT_NUMBER_MAX . ' characters.';
        } elseif (!preg_match('/^[A-Za-z0-9-]{3,50}$/', $studentNumber)) {
            $errors['student_number'] = 'Student number may contain only letters, numbers and hyphens (minimum 3 characters).';
        }

        // --- Validate email
        if ($email === '') {
            $errors['email'] = 'Email address is required.';
        } elseif (mb_strlen($email) > EMAIL_MAX) {
            $errors['email'] = 'Email address must not exceed ' . EMAIL_MAX . ' characters.';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Please enter a valid email address.';
        }

        // --- Validate password
        if ($password === '') {
            $errors['password'] = 'Password is required.';
        } elseif (mb_strlen($password) < PASSWORD_MIN) {
            $errors['password'] = 'Password must be at least ' . PASSWORD_MIN . ' characters.';
        } elseif (strlen($password) > PASSWORD_MAX_BYTES) {
            $errors['password'] = 'Password is too long (maximum ' . PASSWORD_MAX_BYTES . ' bytes).';
        }

        if ($confirmPassword === '') {
            $errors['confirm_password'] = 'Please confirm your password.';
        } elseif (!isset($errors['password']) && !hash_equals($password, $confirmPassword)) {
            $errors['confirm_password'] = 'Passwords do not match.';
        }

        // --- Database work (only if input is otherwise valid)
        if (!$errors) {
            try {
                if (!isset($pdo) || !($pdo instanceof PDO)) {
                    throw new RuntimeException('PDO connection ($pdo) is not available.');
                }
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

                $conflicts = find_conflicts($pdo, $email, $studentNumber);
                if ($conflicts['email']) {
                    $errors['email'] = 'This email address is already registered.';
                }
                if ($conflicts['student_number']) {
                    $errors['student_number'] = 'This student number is already registered.';
                }

                if (!$errors) {
                    $hash = password_hash($password, PASSWORD_DEFAULT);

                    // role and status are fixed here, never taken from the form.
                    $insert = $pdo->prepare(
                        "INSERT INTO users
                            (full_name, email, password, role, student_number, status)
                         VALUES
                            (:full_name, :email, :password, 'student', :student_number, 'active')"
                    );
                    $insert->execute([
                        ':full_name'      => $fullName,
                        ':email'          => $email,
                        ':password'       => $hash,
                        ':student_number' => $studentNumber,
                    ]);

                    // Single-use token: a replayed POST will fail CSRF validation.
                    $_SESSION['csrf_token']    = bin2hex(random_bytes(32));
                    $_SESSION['flash_success'] = 'Registration successful. You can now log in.';

                    header('Location: login.php');
                    exit;
                }
            } catch (PDOException $ex) {
                // 23000 = integrity constraint violation (e.g. a concurrent
                // request took the same email / student number first).
                if ($ex->getCode() === '23000') {
                    try {
                        $conflicts = find_conflicts($pdo, $email, $studentNumber);
                    } catch (Throwable $inner) {
                        $conflicts = ['email' => false, 'student_number' => false];
                    }
                    if ($conflicts['email']) {
                        $errors['email'] = 'This email address is already registered.';
                    }
                    if ($conflicts['student_number']) {
                        $errors['student_number'] = 'This student number is already registered.';
                    }
                    if (!$errors) {
                        error_log('Registration constraint error: ' . $ex->getMessage());
                        $errors['form'] = 'We could not complete your registration. Please try again.';
                    }
                } else {
                    error_log('Registration database error: ' . $ex->getMessage());
                    $errors['form'] = 'We could not complete your registration. Please try again later.';
                }
            } catch (Throwable $ex) {
                error_log('Registration error: ' . $ex->getMessage());
                $errors['form'] = 'We could not complete your registration. Please try again later.';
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
    <title>Student Registration | Library Management System</title>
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

        .hint {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--muted);
        }

        .error {
            margin: 4px 0 0;
            font-size: 0.85rem;
            color: var(--error);
        }

        .alert {
            margin-bottom: 20px;
            padding: 10px 12px;
            border: 1px solid var(--error);
            border-radius: 6px;
            background: var(--error-bg);
            color: var(--error);
            font-size: 0.95rem;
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
        <h1>Student Registration</h1>

        <?php if (isset($errors['form'])): ?>
            <div class="alert" role="alert"><?= e($errors['form']) ?></div>
        <?php endif; ?>

        <form method="post" action="register.php" id="register-form" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name"
                    value="<?= e($old['full_name']) ?>"
                    maxlength="<?= FULL_NAME_MAX ?>" autocomplete="name" required
                    <?= isset($errors['full_name']) ? 'aria-invalid="true" aria-describedby="full_name_error"' : '' ?>>
                <?php if (isset($errors['full_name'])): ?>
                    <p class="error" id="full_name_error"><?= e($errors['full_name']) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="student_number">Student number</label>
                <input type="text" id="student_number" name="student_number"
                    value="<?= e($old['student_number']) ?>"
                    maxlength="<?= STUDENT_NUMBER_MAX ?>" autocomplete="off" required
                    <?= isset($errors['student_number']) ? 'aria-invalid="true" aria-describedby="student_number_error"' : '' ?>>
                <?php if (isset($errors['student_number'])): ?>
                    <p class="error" id="student_number_error"><?= e($errors['student_number']) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email"
                    value="<?= e($old['email']) ?>"
                    maxlength="<?= EMAIL_MAX ?>" autocomplete="email" required
                    <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="email_error"' : '' ?>>
                <?php if (isset($errors['email'])): ?>
                    <p class="error" id="email_error"><?= e($errors['email']) ?></p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input type="password" id="password" name="password"
                    autocomplete="new-password" required
                    <?= isset($errors['password']) ? 'aria-invalid="true" aria-describedby="password_error"' : '' ?>>
                <?php if (isset($errors['password'])): ?>
                    <p class="error" id="password_error"><?= e($errors['password']) ?></p>
                <?php else: ?>
                    <p class="hint">At least <?= PASSWORD_MIN ?> characters.</p>
                <?php endif; ?>
            </div>

            <div class="field">
                <label for="confirm_password">Confirm password</label>
                <input type="password" id="confirm_password" name="confirm_password"
                    autocomplete="new-password" required
                    <?= isset($errors['confirm_password']) ? 'aria-invalid="true" aria-describedby="confirm_password_error"' : '' ?>>
                <?php if (isset($errors['confirm_password'])): ?>
                    <p class="error" id="confirm_password_error"><?= e($errors['confirm_password']) ?></p>
                <?php endif; ?>
            </div>

            <button type="submit" id="submit-btn">Create account</button>
        </form>

        <p class="footer">Already have an account? <a href="login.php">Log in</a></p>
    </main>

    <script>
        // Discourage double submission; the server-side token and the
        // database UNIQUE indexes remain the real safeguards.
        document.getElementById('register-form').addEventListener('submit', function() {
            var btn = document.getElementById('submit-btn');
            btn.disabled = true;
            btn.textContent = 'Creating account...';
        });
    </script>
</body>

</html>