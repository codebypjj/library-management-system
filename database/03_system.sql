
-- =========================================
-- LIBRARY MANAGEMENT SYSTEM
-- Milestone 3: Supporting Tables
-- =========================================

USE library_db;

-- =========================================
-- TABLE: activity_logs
-- =========================================

CREATE TABLE activity_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    description TEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_activity_user
        FOREIGN KEY (user_id) REFERENCES users(id)
        ON DELETE SET NULL,

    INDEX idx_activity_user (user_id),
    INDEX idx_activity_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: system_settings
-- =========================================

CREATE TABLE system_settings (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    setting_key VARCHAR(100) NOT NULL UNIQUE,
    setting_value TEXT NULL,
    description VARCHAR(255) NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- TABLE: pages
-- =========================================

CREATE TABLE pages (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    slug VARCHAR(150) NOT NULL UNIQUE,
    content LONGTEXT NULL,
    status ENUM('published', 'draft')
        NOT NULL DEFAULT 'draft',
    updated_by INT UNSIGNED NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_pages_editor
        FOREIGN KEY (updated_by) REFERENCES users(id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;


-- =========================================
-- INITIAL SYSTEM SETTINGS
-- =========================================

INSERT INTO system_settings
    (setting_key, setting_value, description)
VALUES
    ('library_name', 'Library Management System',
     'Name of the library'),

    ('max_borrow_limit', '3',
     'Maximum books a student can borrow'),

    ('default_borrow_days', '7',
     'Default borrowing period in days'),

    ('daily_fine_rate', '5.00',
     'Daily overdue fine in PHP'),

    ('reservation_expiry_days', '2',
     'Days before an unclaimed reservation expires');
