-- Official schedule + PTO schema (was only created via unauthenticated temp scripts).
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS in_master_schedule TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users
    ADD COLUMN IF NOT EXISTS schedule_type ENUM('shift','central') NOT NULL DEFAULT 'shift';

CREATE TABLE IF NOT EXISTS user_pto_balances (
    user_id INT NOT NULL,
    pto_year INT NOT NULL,
    balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    replenish_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    PRIMARY KEY (user_id, pto_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pto_logs (
    id INT NOT NULL AUTO_INCREMENT,
    user_id INT NOT NULL,
    pto_year INT NOT NULL,
    action_type ENUM('manual_edit','replenish','consume','refund') NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    notes TEXT DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_schedules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    schedule_date DATE NOT NULL,
    shift_type VARCHAR(32) NOT NULL DEFAULT 'work',
    notes VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_user_sched_day (user_id, schedule_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
