
-- =========================================
-- LIBRARY MANAGEMENT SYSTEM
-- Milestone 2: Transaction Tables
-- =========================================

USE library_db;

-- =========================================
-- TABLE: borrow_requests
-- =========================================

CREATE TABLE borrow_requests (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    borrower_id INT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,

    status ENUM(
        'pending',
        'approved',
        'rejected',
        'cancelled'
    ) NOT NULL DEFAULT 'pending',

    requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    reviewed_by INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    remarks TEXT NULL,

    CONSTRAINT fk_requests_borrower
        FOREIGN KEY (borrower_id) REFERENCES users(id),

    CONSTRAINT fk_requests_book
        FOREIGN KEY (book_id) REFERENCES books(id),

    CONSTRAINT fk_requests_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES users(id),

    INDEX idx_request_status (status),
    INDEX idx_request_borrower (borrower_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: borrowings
-- Actual issued books
-- =========================================

CREATE TABLE borrowings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id INT UNSIGNED NOT NULL UNIQUE,
    borrower_id INT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,
    issued_by INT UNSIGNED NOT NULL,

    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    due_at DATETIME NOT NULL,

    status ENUM(
        'borrowed',
        'returned',
        'lost'
    ) NOT NULL DEFAULT 'borrowed',

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_borrowings_request
        FOREIGN KEY (request_id)
        REFERENCES borrow_requests(id),

    CONSTRAINT fk_borrowings_borrower
        FOREIGN KEY (borrower_id) REFERENCES users(id),

    CONSTRAINT fk_borrowings_book
        FOREIGN KEY (book_id) REFERENCES books(id),

    CONSTRAINT fk_borrowings_issuer
        FOREIGN KEY (issued_by) REFERENCES users(id),

    INDEX idx_borrowing_status (status),
    INDEX idx_borrowing_due (due_at),
    INDEX idx_borrowing_borrower (borrower_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: returns
-- =========================================

CREATE TABLE returns (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    borrowing_id INT UNSIGNED NOT NULL UNIQUE,
    received_by INT UNSIGNED NOT NULL,

    returned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    book_condition ENUM(
        'good',
        'damaged'
    ) NOT NULL DEFAULT 'good',

    remarks TEXT NULL,

    CONSTRAINT fk_returns_borrowing
        FOREIGN KEY (borrowing_id) REFERENCES borrowings(id),

    CONSTRAINT fk_returns_receiver
        FOREIGN KEY (received_by) REFERENCES users(id),

    INDEX idx_return_date (returned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: reservations
-- =========================================

CREATE TABLE reservations (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    borrower_id INT UNSIGNED NOT NULL,
    book_id INT UNSIGNED NOT NULL,

    status ENUM(
        'pending',
        'ready',
        'fulfilled',
        'cancelled',
        'expired'
    ) NOT NULL DEFAULT 'pending',

    reserved_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NULL,

    CONSTRAINT fk_reservations_borrower
        FOREIGN KEY (borrower_id) REFERENCES users(id),

    CONSTRAINT fk_reservations_book
        FOREIGN KEY (book_id) REFERENCES books(id),

    INDEX idx_reservation_status (status),
    INDEX idx_reservation_book (book_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: fines
-- =========================================

CREATE TABLE fines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    borrowing_id INT UNSIGNED NOT NULL,
    borrower_id INT UNSIGNED NOT NULL,

    reason ENUM(
        'overdue',
        'damaged',
        'lost',
        'other'
    ) NOT NULL,

    amount DECIMAL(10,2) NOT NULL,

    status ENUM(
        'unpaid',
        'paid',
        'waived'
    ) NOT NULL DEFAULT 'unpaid',

    assessed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at DATETIME NULL,
    recorded_by INT UNSIGNED NULL,
    remarks TEXT NULL,

    CONSTRAINT fk_fines_borrowing
        FOREIGN KEY (borrowing_id) REFERENCES borrowings(id),

    CONSTRAINT fk_fines_borrower
        FOREIGN KEY (borrower_id) REFERENCES users(id),

    CONSTRAINT fk_fines_recorder
        FOREIGN KEY (recorded_by) REFERENCES users(id),

    CONSTRAINT chk_fine_amount
        CHECK (amount >= 0),

    INDEX idx_fine_status (status),
    INDEX idx_fine_borrower (borrower_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: appointments
-- =========================================

CREATE TABLE appointments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    borrower_id INT UNSIGNED NOT NULL,

    appointment_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,

    purpose VARCHAR(255) NOT NULL,

    status ENUM(
        'pending',
        'approved',
        'rejected',
        'cancelled',
        'completed'
    ) NOT NULL DEFAULT 'pending',

    reviewed_by INT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    remarks TEXT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_appointments_borrower
        FOREIGN KEY (borrower_id) REFERENCES users(id),

    CONSTRAINT fk_appointments_reviewer
        FOREIGN KEY (reviewed_by) REFERENCES users(id),

    INDEX idx_appointment_date (appointment_date),
    INDEX idx_appointment_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
