-- =========================================================
-- LIBRARY MANAGEMENT SYSTEM
-- Reusable demo seed data
-- MySQL 8.x compatible
--
-- Run AFTER schema.sql, 02_transactions.sql, and 03_system.sql.
--
-- Demo login password for all seeded accounts: password
-- IMPORTANT: Demo credentials are for local/testing use only.
-- Change/remove them before deploying a public production site.
--
-- Safe to re-run:
--   * Demo users/categories/books are matched by unique email/name/ISBN.
--   * Existing system settings are preserved.
--   * Transaction rows are matched by their fixed requested_at values.
--   * No tables are truncated or dropped.
-- =========================================================

USE library_db;

START TRANSACTION;

-- ---------------------------------------------------------
-- 1. DEMO USERS
-- PHP password_hash("password", PASSWORD_DEFAULT) compatible
-- bcrypt hash. All demo accounts intentionally share this
-- local-testing password.
-- ---------------------------------------------------------

INSERT INTO users
    (full_name, email, password, role, student_number, status)
VALUES
    ('Library Administrator', 'admin@library.test',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
     'admin', NULL, 'active'),

    ('Alex Santos', 'alex.santos@library.test',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
     'student', 'DEMO-2026-001', 'active'),

    ('Jamie Reyes', 'jamie.reyes@library.test',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
     'student', 'DEMO-2026-002', 'active'),

    ('Taylor Cruz', 'taylor.cruz@library.test',
     '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
     'student', 'DEMO-2026-003', 'active')
ON DUPLICATE KEY UPDATE
    full_name = VALUES(full_name),
    role = VALUES(role),
    status = VALUES(status);

-- Resolve IDs by unique email, rather than assuming AUTO_INCREMENT values.
SET @admin_id = (SELECT id FROM users WHERE email = 'admin@library.test' LIMIT 1);
SET @student1_id = (SELECT id FROM users WHERE email = 'alex.santos@library.test' LIMIT 1);
SET @student2_id = (SELECT id FROM users WHERE email = 'jamie.reyes@library.test' LIMIT 1);
SET @student3_id = (SELECT id FROM users WHERE email = 'taylor.cruz@library.test' LIMIT 1);

-- ---------------------------------------------------------
-- 2. CATEGORIES
-- ---------------------------------------------------------

INSERT INTO categories (name, description)
VALUES
    ('Programming', 'Programming languages, software development, and computer science.'),
    ('Science', 'General science, mathematics, and research.'),
    ('Literature', 'Novels, poetry, essays, and literary works.'),
    ('History', 'World history, Philippine history, and biographies.'),
    ('Reference', 'Dictionaries, encyclopedias, and academic references.')
ON DUPLICATE KEY UPDATE
    description = VALUES(description);

SET @cat_programming = (SELECT id FROM categories WHERE name = 'Programming' LIMIT 1);
SET @cat_science = (SELECT id FROM categories WHERE name = 'Science' LIMIT 1);
SET @cat_literature = (SELECT id FROM categories WHERE name = 'Literature' LIMIT 1);
SET @cat_history = (SELECT id FROM categories WHERE name = 'History' LIMIT 1);
SET @cat_reference = (SELECT id FROM categories WHERE name = 'Reference' LIMIT 1);

-- ---------------------------------------------------------
-- 3. BOOK CATALOG
--
-- The first book starts with 4 available copies because one
-- seeded borrowing below is currently active.
--
-- On re-run, descriptive metadata is refreshed but inventory
-- counts are deliberately NOT overwritten.
-- ---------------------------------------------------------

INSERT INTO books
    (isbn, title, author, publisher, publication_year, category_id,
     description, shelf_location, total_copies, available_copies, status)
VALUES
    ('9780132350884', 'Clean Code',
     'Robert C. Martin', 'Prentice Hall', 2008, @cat_programming,
     'A practical guide to writing readable, maintainable software.',
     'A-01', 5, 4, 'active'),
    ('9780596007126', 'Head First Design Patterns',
     'Eric Freeman and Elisabeth Robson', 'O''Reilly Media', 2004, @cat_programming,
     'An accessible introduction to common object-oriented design patterns.',
     'A-02', 3, 3, 'active'),
    ('9780131103627', 'The C Programming Language',
     'Brian W. Kernighan and Dennis M. Ritchie', 'Prentice Hall', 1988, @cat_programming,
     'A classic introduction to the C programming language.',
     'A-03', 2, 2, 'active'),
    ('9780262033848', 'Introduction to Algorithms',
     'Thomas H. Cormen et al.', 'MIT Press', 2009, @cat_programming,
     'A comprehensive textbook on algorithms and data structures.',
     'A-04', 2, 2, 'active'),
    ('9780062498533', 'Astrophysics for People in a Hurry',
     'Neil deGrasse Tyson', 'W. W. Norton', 2017, @cat_science,
     'An accessible overview of major ideas in modern astrophysics.',
     'B-01', 3, 3, 'active'),
    ('9780140449136', 'The Odyssey',
     'Homer', 'Penguin Classics', 2003, @cat_literature,
     'A classic epic poem in a modern English translation.',
     'C-01', 2, 2, 'active'),
    ('9780143127741', 'The Great Gatsby',
     'F. Scott Fitzgerald', 'Scribner', 2020, @cat_literature,
     'A novel exploring ambition, wealth, and the American Dream.',
     'C-02', 3, 3, 'active'),
    ('9780553380163', 'A Brief History of Time',
     'Stephen Hawking', 'Bantam', 1998, @cat_science,
     'An introduction to cosmology and the nature of time.',
     'B-02', 2, 2, 'active'),
    ('9789715501234', 'Philippine History: A Historical Overview',
     'Demo Author', 'Academic Press', 2020, @cat_history,
     'A sample catalog record for Philippine history coursework.',
     'D-01', 2, 2, 'active'),
    ('9780199535569', 'Oxford English Dictionary: Concise Edition',
     'Oxford University Press', 'Oxford University Press', 2011, @cat_reference,
     'A sample reference catalog record.',
     'R-01', 1, 1, 'active')
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    author = VALUES(author),
    publisher = VALUES(publisher),
    publication_year = VALUES(publication_year),
    category_id = VALUES(category_id),
    description = VALUES(description),
    shelf_location = VALUES(shelf_location);

SET @book_clean_code = (SELECT id FROM books WHERE isbn = '9780132350884' LIMIT 1);
SET @book_patterns = (SELECT id FROM books WHERE isbn = '9780596007126' LIMIT 1);
SET @book_c_language = (SELECT id FROM books WHERE isbn = '9780131103627' LIMIT 1);
SET @book_algorithms = (SELECT id FROM books WHERE isbn = '9780262033848' LIMIT 1);

-- ---------------------------------------------------------
-- 4. BORROW REQUESTS
-- Stable requested_at timestamps make these inserts repeatable.
-- ---------------------------------------------------------

INSERT INTO borrow_requests
    (borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks)
SELECT @student1_id, @book_patterns, 'pending',
       '2026-12-09 09:00:00', NULL, NULL,
       'Demo request awaiting librarian review.'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @student1_id
      AND book_id = @book_patterns
      AND requested_at = '2026-12-09 09:00:00'
);

INSERT INTO borrow_requests
    (borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks)
SELECT @student2_id, @book_clean_code, 'approved',
       '2026-12-01 10:00:00', @admin_id, '2026-12-01 11:00:00',
       'Demo approved request; book issued.'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @student2_id
      AND book_id = @book_clean_code
      AND requested_at = '2026-12-01 10:00:00'
);

INSERT INTO borrow_requests
    (borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks)
SELECT @student3_id, @book_algorithms, 'approved',
       '2026-11-10 08:30:00', @admin_id, '2026-11-10 09:00:00',
       'Demo completed borrowing.'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @student3_id
      AND book_id = @book_algorithms
      AND requested_at = '2026-11-10 08:30:00'
);

INSERT INTO borrow_requests
    (borrower_id, book_id, status, requested_at, reviewed_by, reviewed_at, remarks)
SELECT @student1_id, @book_c_language, 'rejected',
       '2026-12-02 13:15:00', @admin_id, '2026-12-02 14:00:00',
       'Demo rejected request; requested copy unavailable at review time.'
WHERE NOT EXISTS (
    SELECT 1 FROM borrow_requests
    WHERE borrower_id = @student1_id
      AND book_id = @book_c_language
      AND requested_at = '2026-12-02 13:15:00'
);

SET @request_active = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @student2_id
      AND book_id = @book_clean_code
      AND requested_at = '2026-12-01 10:00:00'
    LIMIT 1
);

SET @request_returned = (
    SELECT id FROM borrow_requests
    WHERE borrower_id = @student3_id
      AND book_id = @book_algorithms
      AND requested_at = '2026-11-10 08:30:00'
    LIMIT 1
);

-- ---------------------------------------------------------
-- 5. BORROWINGS
-- One active borrowing and one returned borrowing.
-- ---------------------------------------------------------

INSERT INTO borrowings
    (request_id, borrower_id, book_id, issued_by, issued_at, due_at, status)
SELECT @request_active, @student2_id, @book_clean_code, @admin_id,
       '2026-12-01 11:15:00', '2026-12-08 11:15:00', 'borrowed'
WHERE @request_active IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM borrowings WHERE request_id = @request_active
  );

INSERT INTO borrowings
    (request_id, borrower_id, book_id, issued_by, issued_at, due_at, status)
SELECT @request_returned, @student3_id, @book_algorithms, @admin_id,
       '2026-11-10 09:15:00', '2026-11-17 09:15:00', 'returned'
WHERE @request_returned IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM borrowings WHERE request_id = @request_returned
  );

SET @returned_borrowing_id = (
    SELECT id FROM borrowings WHERE request_id = @request_returned LIMIT 1
);

-- ---------------------------------------------------------
-- 6. RETURN RECORD
-- ---------------------------------------------------------

INSERT INTO returns
    (borrowing_id, received_by, returned_at, book_condition, remarks)
SELECT @returned_borrowing_id, @admin_id,
       '2026-11-16 15:30:00', 'good',
       'Demo return recorded in good condition.'
WHERE @returned_borrowing_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM returns WHERE borrowing_id = @returned_borrowing_id
  );

-- ---------------------------------------------------------
-- 7. SYSTEM SETTINGS
-- Preserve any values already configured in the database.
-- ---------------------------------------------------------

INSERT IGNORE INTO system_settings
    (setting_key, setting_value, description)
VALUES
    ('library_name', 'Library Management System', 'Name of the library'),
    ('max_borrow_limit', '3', 'Maximum books a student can borrow'),
    ('default_borrow_days', '7', 'Default borrowing period in days'),
    ('daily_fine_rate', '5.00', 'Daily overdue fine in PHP'),
    ('reservation_expiry_days', '2', 'Days before an unclaimed reservation expires');

COMMIT;

-- ---------------------------------------------------------
-- DEMO LOGIN ACCOUNTS
--
-- Administrator: admin@library.test
-- Student:       alex.santos@library.test
-- Student:       jamie.reyes@library.test
-- Student:       taylor.cruz@library.test
-- Password for all accounts: password
--
-- Inventory note:
-- Clean Code has 4/5 available copies because one seeded
-- borrowing is active. Other seeded books remain available.
-- ---------------------------------------------------------
