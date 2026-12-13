<?php

declare(strict_types=1);

/**
 * Admin fine issuance.
 *
 * - Issues one fine per borrowing record.
 * - Derives borrower_id from the selected borrowing.
 * - Validates the fine reason against the borrowing/return state.
 * - Locks the borrowing row to prevent concurrent duplicate issuance.
 * - Records the issuing admin.
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/layout.php';

$admin = require_role('admin');
$pdo = auth_pdo();

const ISSUE_FINE_MAX_REMARKS = 1000;

const ISSUE_FINE_REASONS = [
    'overdue' => 'Overdue',
    'damaged' => 'Damaged',
    'lost' => 'Lost',
    'other' => 'Other',
];

function issue_fine_e(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function issue_fine_validate_amount(mixed $raw): array
{
    if (!is_string($raw)) {
        return ['', 'Please enter a valid fine amount.'];
    }

    $amount = trim($raw);

    // DECIMAL(10,2): maximum 8 integer digits and 2 decimals.
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $amount)) {
        return ['', 'Enter a valid amount with up to 2 decimal places.'];
    }

    if ((float) $amount <= 0) {
        return ['', 'The fine amount must be greater than zero.'];
    }

    return [$amount, ''];
}

function issue_fine_validate_remarks(mixed $raw): array
{
    if (!is_string($raw)) {
        return ['', 'Invalid remarks.'];
    }

    if (!mb_check_encoding($raw, 'UTF-8')) {
        return ['', 'Remarks contain invalid characters.'];
    }

    $remarks = trim($raw);

    if (mb_strlen($remarks) > ISSUE_FINE_MAX_REMARKS) {
        return [
            '',
            'Remarks must not exceed '
                . ISSUE_FINE_MAX_REMARKS
                . ' characters.',
        ];
    }

    if (preg_match('/\p{C}/u', $remarks) === 1) {
        return ['', 'Remarks contain invalid characters.'];
    }

    return [$remarks, ''];
}

/**
 * Check whether a borrowing qualifies for the selected fine reason.
 */
function issue_fine_reason_is_valid(
    string $reason,
    array $borrowing
): bool {
    switch ($reason) {
        case 'overdue':
            return $borrowing['status'] === 'borrowed'
                && strtotime((string) $borrowing['due_at']) < time();

        case 'damaged':
            return $borrowing['status'] === 'returned'
                && $borrowing['book_condition'] === 'damaged';

        case 'lost':
            return $borrowing['status'] === 'lost';

        case 'other':
            return true;

        default:
            return false;
    }
}

/**
 * Create a fine for an existing borrowing.
 *
 * The borrowing row is locked before checking for an existing fine.
 * This serializes issuance attempts for the same borrowing.
 */
function issue_fine_create(
    PDO $pdo,
    int $borrowingId,
    string $reason,
    string $amount,
    string $remarks,
    int $adminId
): void {
    try {
        $pdo->beginTransaction();

        // Lock the borrowing first. Other issuance requests for this
        // borrowing must wait until this transaction completes.
        $borrowingStmt = $pdo->prepare(
            "SELECT
                bw.id,
                bw.borrower_id,
                bw.book_id,
                bw.status,
                bw.due_at,
                u.full_name AS student_name,
                u.student_number,
                b.title AS book_title,
                r.book_condition
             FROM borrowings bw
             JOIN users u ON u.id = bw.borrower_id
             JOIN books b ON b.id = bw.book_id
             LEFT JOIN returns r ON r.borrowing_id = bw.id
             WHERE bw.id = :borrowing_id
             FOR UPDATE"
        );

        $borrowingStmt->execute([
            ':borrowing_id' => $borrowingId,
        ]);

        $borrowing = $borrowingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$borrowing) {
            throw new DomainException(
                'The selected borrowing record could not be found.'
            );
        }

        // Check for an existing fine after acquiring the borrowing lock.
        $existingStmt = $pdo->prepare(
            "SELECT id
             FROM fines
             WHERE borrowing_id = :borrowing_id
             LIMIT 1"
        );

        $existingStmt->execute([
            ':borrowing_id' => $borrowingId,
        ]);

        if ($existingStmt->fetchColumn() !== false) {
            throw new DomainException(
                'A fine has already been issued for this borrowing record.'
            );
        }

        // Validate the selected reason against the actual borrowing state.
        if (!issue_fine_reason_is_valid($reason, $borrowing)) {
            throw new DomainException(
                'This borrowing record does not qualify for the selected fine reason.'
            );
        }

        $insertStmt = $pdo->prepare(
            "INSERT INTO fines (
                borrowing_id,
                borrower_id,
                reason,
                amount,
                status,
                recorded_by,
                remarks
            ) VALUES (
                :borrowing_id,
                :borrower_id,
                :reason,
                :amount,
                'unpaid',
                :recorded_by,
                :remarks
            )"
        );

        $insertStmt->execute([
            ':borrowing_id' => $borrowingId,
            ':borrower_id' => (int) $borrowing['borrower_id'],
            ':reason' => $reason,
            ':amount' => $amount,
            ':recorded_by' => $adminId,
            ':remarks' => $remarks !== '' ? $remarks : null,
        ]);

        if ($insertStmt->rowCount() !== 1) {
            throw new RuntimeException(
                'The fine record could not be created.'
            );
        }

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $ex;
    }
}

/* ---------------------------------------------------------------
 * Handle submission
 * --------------------------------------------------------------- */

$csrfToken = auth_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = $_POST['csrf_token'] ?? null;
    $borrowingRaw = $_POST['borrowing_id'] ?? null;
    $reason = $_POST['reason'] ?? null;

    $message = '';

    if (
        !is_string($postedToken)
        || !hash_equals($csrfToken, $postedToken)
    ) {
        $message = 'Your form session is invalid or has expired.';
    } elseif (
        !is_string($borrowingRaw)
        || $borrowingRaw === ''
        || !ctype_digit($borrowingRaw)
        || strlen($borrowingRaw) > 10
        || (int) $borrowingRaw < 1
        || (int) $borrowingRaw > 4294967295
    ) {
        $message = 'Please select a valid borrowing record.';
    } elseif (
        !is_string($reason)
        || !array_key_exists($reason, ISSUE_FINE_REASONS)
    ) {
        $message = 'Please select a valid fine reason.';
    } else {
        [$amount, $amountError] =
            issue_fine_validate_amount($_POST['amount'] ?? null);

        [$remarks, $remarksError] =
            issue_fine_validate_remarks($_POST['remarks'] ?? '');

        if ($amountError !== '') {
            $message = $amountError;
        } elseif ($remarksError !== '') {
            $message = $remarksError;
        } else {
            try {
                issue_fine_create(
                    $pdo,
                    (int) $borrowingRaw,
                    $reason,
                    $amount,
                    $remarks,
                    (int) $admin['id']
                );

                $_SESSION['flash_success'] =
                    'Fine successfully issued. The fine is now unpaid.';

                header('Location: fines.php', true, 303);
                exit;
            } catch (DomainException $ex) {
                $message = $ex->getMessage();
            } catch (PDOException $ex) {
                $driverCode = isset($ex->errorInfo[1])
                    ? (int) $ex->errorInfo[1]
                    : 0;

                if ($driverCode === 1213 || $driverCode === 1205) {
                    $message =
                        'The system is busy processing another transaction. Please try again.';
                } else {
                    error_log(
                        'Fine issuance error (admin '
                            . $admin['id']
                            . '): '
                            . $ex->getMessage()
                    );

                    $message =
                        'The fine could not be issued. Please try again later.';
                }
            } catch (Throwable $ex) {
                error_log(
                    'Fine issuance error (admin '
                        . $admin['id']
                        . '): '
                        . $ex->getMessage()
                );

                $message =
                    'The fine could not be issued. Please try again later.';
            }
        }
    }

    if ($message !== '') {
        $_SESSION['flash_error'] = $message;
    }

    header('Location: issue_fine.php', true, 303);
    exit;
}

/* ---------------------------------------------------------------
 * Load borrowing records without existing fines
 * --------------------------------------------------------------- */

$borrowings = [];
$loadError = false;

try {
    $stmt = $pdo->query(
        "SELECT
            bw.id,
            bw.status,
            bw.issued_at,
            bw.due_at,
            u.full_name AS student_name,
            u.student_number,
            b.title AS book_title,
            r.book_condition
         FROM borrowings bw
         JOIN users u ON u.id = bw.borrower_id
         JOIN books b ON b.id = bw.book_id
         LEFT JOIN returns r ON r.borrowing_id = bw.id
         WHERE NOT EXISTS (
             SELECT 1
             FROM fines f
             WHERE f.borrowing_id = bw.id
         )
         ORDER BY bw.issued_at DESC, bw.id DESC"
    );

    $borrowings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log(
        'Fine issuance borrowing list error (admin '
            . $admin['id']
            . '): '
            . $ex->getMessage()
    );

    $loadError = true;
}

/* ---------------------------------------------------------------
 * Render page
 * --------------------------------------------------------------- */

$flashError = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);

ui_page_start([
    'title' => 'Issue Fine',
    'subtitle' => 'Record a fine against an existing borrowing.',
    'role' => 'admin',
    'active' => 'fines',
    'user' => $admin,
]);

?>

<?php if ($flashError !== ''): ?>
    <div class="notice error" role="alert">
        <?= issue_fine_e((string) $flashError) ?>
    </div>
<?php endif; ?>

<?php if ($loadError): ?>

    <div class="notice error" role="alert">
        We could not load borrowing records. Please try again later.
    </div>

<?php elseif (count($borrowings) === 0): ?>

    <div class="table-wrap">
        <div class="empty">
            <strong>No eligible borrowing records found.</strong>
            All existing borrowing records may already have fines.
        </div>
    </div>

<?php else: ?>

    <form method="post" action="issue_fine.php" class="form-card">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= issue_fine_e($csrfToken) ?>">

        <div class="form-group">
            <label for="borrowing_id">Borrowing Record</label>

            <select
                id="borrowing_id"
                name="borrowing_id"
                required>

                <option value="">Select a borrowing record</option>

                <?php foreach ($borrowings as $borrowing): ?>
                    <?php
                    $description =
                        'Borrowing #' . $borrowing['id']
                        . ' — ' . $borrowing['student_name']
                        . ' — ' . $borrowing['book_title']
                        . ' (' . $borrowing['status'] . ')';

                    if ($borrowing['student_number'] !== null) {
                        $description .=
                            ' — ' . $borrowing['student_number'];
                    }

                    if ($borrowing['book_condition'] === 'damaged') {
                        $description .= ' — Damaged return';
                    }
                    ?>

                    <option value="<?= (int) $borrowing['id'] ?>">
                        <?= issue_fine_e($description) ?>
                    </option>
                <?php endforeach; ?>

            </select>

            <p class="section-note">
                The student will be retrieved automatically from this borrowing record.
            </p>
        </div>

        <div class="form-group">
            <label for="reason">Fine Reason</label>

            <select id="reason" name="reason" required>
                <option value="">Select a reason</option>

                <?php foreach (ISSUE_FINE_REASONS as $value => $label): ?>
                    <option value="<?= issue_fine_e($value) ?>">
                        <?= issue_fine_e($label) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <p class="section-note">
                Overdue requires an active borrowing past its due date.
                Damaged requires a damaged return.
                Lost requires a borrowing marked as lost.
                Other can be used for another library policy violation.
            </p>
        </div>

        <div class="form-group">
            <label for="amount">Fine Amount (PHP)</label>

            <input
                type="number"
                id="amount"
                name="amount"
                min="0.01"
                max="99999999.99"
                step="0.01"
                placeholder="e.g. 15.00"
                required>
        </div>

        <div class="form-group">
            <label for="remarks">Remarks (Optional)</label>

            <textarea
                id="remarks"
                name="remarks"
                rows="3"
                maxlength="<?= ISSUE_FINE_MAX_REMARKS ?>"
                placeholder="Additional information about this fine"></textarea>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary">
                Issue Fine
            </button>

            <a href="fines.php" class="btn btn-secondary">
                Cancel
            </a>
        </div>

    </form>

<?php endif; ?>

<?php ui_page_end(); ?>