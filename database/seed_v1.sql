
-- ============================================================
-- Library Management System
-- Additional Demo / Testing Data (v1)
--
-- Run AFTER database/seed.sql
-- Adds 10 demo students and additional test scenarios.
--
-- All demo student passwords: password
-- No fines are pre-created.
-- Fines will be issued manually during the presentation.
--
-- Designed to be repeatable.
-- ============================================================

USE library_db;

START TRANSACTION;

-- ------------------------------------------------------------
-- 1. ADD 10 DEMO STUDENTS
-- ------------------------------------------------------------

INSERT INTO users (
    full_name,
    email,
    password,
    role,
    student_number,
    status
)
VALUES
(
    'Demo Student 04',
    'demo.student04@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-004',
    'active'
),
(
    'Demo Student 05',
    'demo.student05@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-005',
    'active'
),
(
    'Demo Student 06',
    'demo.student06@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-006',
    'active'
),
(
    'Demo Student 07',
    'demo.student07@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-007',
    'active'
),
(
    'Demo Student 08',
    'demo.student08@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-008',
    'active'
),
(
    'Demo Student 09',
    'demo.student09@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-009',
    'active'
),
(
    'Demo Student 10',
    'demo.student10@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-010',
    'active'
),
(
    'Demo Student 11',
    'demo.student11@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-011',
    'active'
),
(
    'Demo Student 12',
    'demo.student12@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-012',
    'active'
),
(
    'Demo Student 13',
    'demo.student13@library.test',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'student',
    'DEMO-2026-013',
    'active'
)
ON DUPLICATE KEY UPDATE
    full_name = VALUES(full_name),
    role = VALUES(role),
    status = VALUES(status);

-- ------------------------------------------------------------
-- 2. RESOLVE USER, ADMIN, AND BOOK IDS
-- ------------------------------------------------------------

SET @admin_id = (
    SELECT id FROM users
    WHERE email = 'admin@library.test'
    LIMIT 1
);

SET @s04 = (SELECT id FROM users WHERE email = 'demo.student04@library.test' LIMIT 1);
SET @s05 = (SELECT id FROM users WHERE email = 'demo.student05@library.test' LIMIT 1);
SET @s06 = (SELECT id FROM users WHERE email = 'demo.student06@library.test' LIMIT 1);
SET @s07 = (SELECT id FROM users WHERE email = 'demo.student07@library.test' LIMIT 1);
SET @s08 = (SELECT id FROM users WHERE email = 'demo.student08@library.test' LIMIT 1);
SET @s09 = (SELECT id FROM users WHERE email = 'demo.student09@library.test' LIMIT 1);
SET @s10 = (SELECT id FROM users WHERE email = 'demo.student10@library.test' LIMIT 1);
SET @s11 = (SELECT id FROM users WHERE email = 'demo.student11@library.test' LIMIT 1);
SET @s12 = (SELECT id FROM users WHERE email = 'demo.student12@library.test' LIMIT 1);
SET @s13 = (SELECT id FROM users WHERE email = 'demo.student13@library.test' LIMIT 1);

SET @b_clean_code = (SELECT id FROM books WHERE isbn = '9780132350884' LIMIT 1);
SET @b_head_first = (SELECT id FROM books WHERE isbn = '9780596007126' LIMIT 1);
SET @b_c_language = (SELECT id FROM books WHERE isbn = '9780131103627' LIMIT 1);
SET @b_algorithms = (SELECT id FROM books WHERE isbn = '9780262033848' LIMIT 1);
SET @b_astrophysics = (SELECT id FROM books WHERE isbn = '9780062498533' LIMIT 1);
SET @b_odyssey = (SELECT id FROM books WHERE isbn = '9780140449136' LIMIT 1);
SET @b_gatsby = (SELECT id FROM books WHERE isbn = '9780143127741' LIMIT 1);
SET @b_history = (SELECT id FROM books WHERE isbn = '9780553380163' LIMIT 1);
SET @b_phil_history = (SELECT id FROM books WHERE isbn = '9789715501234' LIMIT 1);
SET @b_dictionary = (SELECT id FROM books WHERE isbn = '9780199535569' LIMIT 1);

-- ------------------------------------------------------------
-- 3. BORROW REQUESTS
-- ------------------------------------------------------------

-- Student 04: approved request, normal borrowing history.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s04, @b_astrophysics, 'approved', '2026-11-20 09:00:00',
       @admin_id, '2026-11-20 10:00:00', 'Demo: normal borrowing'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s04 AND book_id = @b_astrophysics
    AND requested_at = '2026-11-20 09:00:00'
);

-- Student 05: overdue borrowing.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s05, @b_clean_code, 'approved', '2026-11-28 09:00:00',
       @admin_id, '2026-11-28 10:00:00', 'Demo: overdue borrowing'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s05 AND book_id = @b_clean_code
    AND requested_at = '2026-11-28 09:00:00'
);

-- Student 06: damaged book scenario.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s06, @b_head_first, 'approved', '2026-12-01 09:00:00',
       @admin_id, '2026-12-01 10:00:00', 'Demo: damaged book scenario'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s06 AND book_id = @b_head_first
    AND requested_at = '2026-12-01 09:00:00'
);

-- Student 07: lost book scenario.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s07, @b_c_language, 'approved', '2026-12-02 09:00:00',
       @admin_id, '2026-12-02 10:00:00', 'Demo: lost book scenario'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s07 AND book_id = @b_c_language
    AND requested_at = '2026-12-02 09:00:00'
);

-- Student 08: pending request.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, remarks
)
SELECT @s08, @b_gatsby, 'pending', '2026-12-12 09:00:00',
       'Demo: pending request'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s08 AND book_id = @b_gatsby
    AND requested_at = '2026-12-12 09:00:00'
);

-- Student 08: rejected request.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s08, @b_phil_history, 'rejected', '2026-12-10 09:00:00',
       @admin_id, '2026-12-10 10:00:00', 'Demo: rejected request'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s08 AND book_id = @b_phil_history
    AND requested_at = '2026-12-10 09:00:00'
);

-- Student 09: two active borrowings.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s09, @b_algorithms, 'approved', '2026-12-03 09:00:00',
       @admin_id, '2026-12-03 10:00:00', 'Demo: multiple active borrowings'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s09 AND book_id = @b_algorithms
    AND requested_at = '2026-12-03 09:00:00'
);

INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s09, @b_odyssey, 'approved', '2026-12-03 09:30:00',
       @admin_id, '2026-12-03 10:30:00', 'Demo: multiple active borrowings'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s09 AND book_id = @b_odyssey
    AND requested_at = '2026-12-03 09:30:00'
);

-- Student 10: completed borrowing history.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s10, @b_gatsby, 'approved', '2026-11-15 09:00:00',
       @admin_id, '2026-11-15 10:00:00', 'Demo: completed borrowing'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s10 AND book_id = @b_gatsby
    AND requested_at = '2026-11-15 09:00:00'
);

-- Student 11: completed borrowing history.
INSERT INTO borrow_requests (
    borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks
)
SELECT @s11, @b_history, 'approved', '2026-11-18 09:00:00',
       @admin_id, '2026-11-18 10:00:00', 'Demo: completed borrowing'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @s11 AND book_id = @b_history
    AND requested_at = '2026-11-18 09:00:00'
);

-- ------------------------------------------------------------
-- 4. BORROWING RECORDS
-- ------------------------------------------------------------

-- Student 04: normal borrowing, already returned.
SET @req04 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s04 AND book_id = @b_astrophysics
    AND requested_at = '2026-11-20 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req04, @s04, @b_astrophysics, @admin_id,
       '2026-11-20 10:30:00', '2026-11-27 10:30:00', 'returned'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req04
);

-- Student 05: overdue and still borrowed.
SET @req05 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s05 AND book_id = @b_clean_code
    AND requested_at = '2026-11-28 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req05, @s05, @b_clean_code, @admin_id,
       '2026-11-28 10:30:00', '2026-12-05 10:30:00', 'borrowed'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req05
);

-- Student 06: returned damaged book.
SET @req06 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s06 AND book_id = @b_head_first
    AND requested_at = '2026-12-01 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req06, @s06, @b_head_first, @admin_id,
       '2026-12-01 10:30:00', '2026-12-08 10:30:00', 'returned'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req06
);

-- Student 07: book declared lost.
SET @req07 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s07 AND book_id = @b_c_language
    AND requested_at = '2026-12-02 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req07, @s07, @b_c_language, @admin_id,
       '2026-12-02 10:30:00', '2026-12-09 10:30:00', 'lost'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req07
);

-- Student 09: first active borrowing.
SET @req09a = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s09 AND book_id = @b_algorithms
    AND requested_at = '2026-12-03 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req09a, @s09, @b_algorithms, @admin_id,
       '2026-12-03 10:30:00', '2026-12-10 10:30:00', 'borrowed'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req09a
);

-- Student 09: second active borrowing.
SET @req09b = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s09 AND book_id = @b_odyssey
    AND requested_at = '2026-12-03 09:30:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req09b, @s09, @b_odyssey, @admin_id,
       '2026-12-03 11:00:00', '2026-12-10 11:00:00', 'borrowed'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req09b
);

-- Student 10: returned borrowing.
SET @req10 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s10 AND book_id = @b_gatsby
    AND requested_at = '2026-11-15 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req10, @s10, @b_gatsby, @admin_id,
       '2026-11-15 10:30:00', '2026-11-22 10:30:00', 'returned'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req10
);

-- Student 11: returned borrowing.
SET @req11 = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @s11 AND book_id = @b_history
    AND requested_at = '2026-11-18 09:00:00'
    LIMIT 1
);

INSERT INTO borrowings (
    request_id, borrower_id, book_id, issued_by, issued_at, due_at, status
)
SELECT @req11, @s11, @b_history, @admin_id,
       '2026-11-18 10:30:00', '2026-11-25 10:30:00', 'returned'
WHERE NOT EXISTS (
    SELECT 1 FROM borrowings WHERE request_id = @req11
);

-- ------------------------------------------------------------
-- 5. RETURN RECORDS
-- ------------------------------------------------------------

SET @bor04 = (SELECT id FROM borrowings WHERE request_id = @req04 LIMIT 1);
SET @bor06 = (SELECT id FROM borrowings WHERE request_id = @req06 LIMIT 1);
SET @bor10 = (SELECT id FROM borrowings WHERE request_id = @req10 LIMIT 1);
SET @bor11 = (SELECT id FROM borrowings WHERE request_id = @req11 LIMIT 1);

-- Student 04: normal return.
INSERT INTO returns (
    borrowing_id, received_by, returned_at, book_condition, remarks
)
SELECT @bor04, @admin_id, '2026-11-26 14:00:00', 'good',
       'Demo: returned in good condition'
WHERE NOT EXISTS (
    SELECT 1 FROM returns WHERE borrowing_id = @bor04
);

-- Student 06: damaged return.
INSERT INTO returns (
    borrowing_id, received_by, returned_at, book_condition, remarks
)
SELECT @bor06, @admin_id, '2026-12-12 14:00:00', 'damaged',
       'Demo: book returned with damaged pages'
WHERE NOT EXISTS (
    SELECT 1 FROM returns WHERE borrowing_id = @bor06
);

-- Student 10: late return, good condition.
INSERT INTO returns (
    borrowing_id, received_by, returned_at, book_condition, remarks
)
SELECT @bor10, @admin_id, '2026-11-25 14:00:00', 'good',
       'Demo: late return, book in good condition'
WHERE NOT EXISTS (
    SELECT 1 FROM returns WHERE borrowing_id = @bor10
);

-- Student 11: normal return.
INSERT INTO returns (
    borrowing_id, received_by, returned_at, book_condition, remarks
)
SELECT @bor11, @admin_id, '2026-11-24 14:00:00', 'good',
       'Demo: returned in good condition'
WHERE NOT EXISTS (
    SELECT 1 FROM returns WHERE borrowing_id = @bor11
);

-- ------------------------------------------------------------
-- 6. RESERVATIONS
-- ------------------------------------------------------------

-- Student 12: pending reservation.
INSERT INTO reservations (
    borrower_id, book_id, status, reserved_at, expires_at
)
SELECT @s12, @b_dictionary, 'pending',
       '2026-12-12 09:00:00', '2026-12-14 09:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM reservations
    WHERE borrower_id = @s12 AND book_id = @b_dictionary
    AND reserved_at = '2026-12-12 09:00:00'
);

-- Student 12: ready reservation.
INSERT INTO reservations (
    borrower_id, book_id, status, reserved_at, expires_at
)
SELECT @s12, @b_gatsby, 'ready',
       '2026-12-11 09:00:00', '2026-12-15 09:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM reservations
    WHERE borrower_id = @s12 AND book_id = @b_gatsby
    AND reserved_at = '2026-12-11 09:00:00'
);

-- Student 12: expired reservation.
INSERT INTO reservations (
    borrower_id, book_id, status, reserved_at, expires_at
)
SELECT @s12, @b_phil_history, 'expired',
       '2026-11-20 09:00:00', '2026-11-22 09:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM reservations
    WHERE borrower_id = @s12 AND book_id = @b_phil_history
    AND reserved_at = '2026-11-20 09:00:00'
);

-- Student 12: fulfilled reservation.
INSERT INTO reservations (
    borrower_id, book_id, status, reserved_at, expires_at
)
SELECT @s12, @b_astrophysics, 'fulfilled',
       '2026-11-15 09:00:00', '2026-11-17 09:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM reservations
    WHERE borrower_id = @s12 AND book_id = @b_astrophysics
    AND reserved_at = '2026-11-15 09:00:00'
);

-- Student 12: cancelled reservation.
INSERT INTO reservations (
    borrower_id, book_id, status, reserved_at, expires_at
)
SELECT @s12, @b_odyssey, 'cancelled',
       '2026-11-10 09:00:00', '2026-11-12 09:00:00'
WHERE NOT EXISTS (
    SELECT 1 FROM reservations
    WHERE borrower_id = @s12 AND book_id = @b_odyssey
    AND reserved_at = '2026-11-10 09:00:00'
);

-- ------------------------------------------------------------
-- 7. APPOINTMENTS
-- ------------------------------------------------------------

-- Student 13: pending appointment.
INSERT INTO appointments (
    borrower_id, appointment_date, start_time, end_time,
    purpose, status
)
SELECT @s13, '2026-12-15', '09:00:00', '09:30:00',
       'Book inquiry and library assistance', 'pending'
WHERE NOT EXISTS (
    SELECT 1 FROM appointments
    WHERE borrower_id = @s13
    AND appointment_date = '2026-12-15'
    AND start_time = '09:00:00'
    AND purpose = 'Book inquiry and library assistance'
);

-- Student 13: approved appointment.
INSERT INTO appointments (
    borrower_id, appointment_date, start_time, end_time,
    purpose, status, reviewed_by, reviewed_at, remarks
)
SELECT @s13, '2026-12-16', '10:00:00', '10:30:00',
       'Research assistance', 'approved',
       @admin_id, '2026-12-12 10:00:00', 'Demo: approved appointment'
WHERE NOT EXISTS (
    SELECT 1 FROM appointments
    WHERE borrower_id = @s13
    AND appointment_date = '2026-12-16'
    AND start_time = '10:00:00'
    AND purpose = 'Research assistance'
);

-- Student 13: rejected appointment.
INSERT INTO appointments (
    borrower_id, appointment_date, start_time, end_time,
    purpose, status, reviewed_by, reviewed_at, remarks
)
SELECT @s13, '2026-12-17', '13:00:00', '13:30:00',
       'Library orientation', 'rejected',
       @admin_id, '2026-12-12 11:00:00', 'Demo: rejected appointment'
WHERE NOT EXISTS (
    SELECT 1 FROM appointments
    WHERE borrower_id = @s13
    AND appointment_date = '2026-12-17'
    AND start_time = '13:00:00'
    AND purpose = 'Library orientation'
);

-- Student 12: completed appointment.
INSERT INTO appointments (
    borrower_id, appointment_date, start_time, end_time,
    purpose, status, reviewed_by, reviewed_at, remarks
)
SELECT @s12, '2026-11-25', '14:00:00', '14:30:00',
       'Library account assistance', 'completed',
       @admin_id, '2026-11-24 10:00:00', 'Demo: completed appointment'
WHERE NOT EXISTS (
    SELECT 1 FROM appointments
    WHERE borrower_id = @s12
    AND appointment_date = '2026-11-25'
    AND start_time = '14:00:00'
    AND purpose = 'Library account assistance'
);

-- Student 12: cancelled appointment.
INSERT INTO appointments (
    borrower_id, appointment_date, start_time, end_time,
    purpose, status
)
SELECT @s12, '2026-11-28', '09:00:00', '09:30:00',
       'Book availability inquiry', 'cancelled'
WHERE NOT EXISTS (
    SELECT 1 FROM appointments
    WHERE borrower_id = @s12
    AND appointment_date = '2026-11-28'
    AND start_time = '09:00:00'
    AND purpose = 'Book availability inquiry'
);

-- ------------------------------------------------------------
-- 8. UPDATE BOOK AVAILABILITY
-- ------------------------------------------------------------
-- Recalculate availability for books affected by this dataset.
-- Borrowed and lost books are unavailable.
-- Damaged returned books are also excluded from available copies.
--
-- Run this on your demo database after the base seed.
-- ------------------------------------------------------------

UPDATE books b
SET available_copies = GREATEST(
    0,
    b.total_copies
    - (
        SELECT COUNT(*)
        FROM borrowings br
        WHERE br.book_id = b.id
        AND br.status IN ('borrowed', 'lost')
    )
    - (
        SELECT COUNT(*)
        FROM returns r
        INNER JOIN borrowings br2 ON br2.id = r.borrowing_id
        WHERE br2.book_id = b.id
        AND r.book_condition = 'damaged'
    )
)
WHERE b.isbn IN (
    '9780132350884',
    '9780596007126',
    '9780131103627',
    '9780262033848',
    '9780062498533',
    '9780140449136',
    '9780143127741',
    '9780553380163',
    '9789715501234',
    '9780199535569'
);

-- ------------------------------------------------------------
-- 9. FINISH
-- ------------------------------------------------------------

COMMIT;

-- No records are inserted into the fines table.
-- Admin can issue fines manually during testing/presentation.
