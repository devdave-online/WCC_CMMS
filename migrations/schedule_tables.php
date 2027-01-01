<?php
require_once __DIR__ . '/../inc/cli_only.php';
require_once __DIR__ . '/../inc/db.php';
$pdo = get_wcc_db_connection();

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_schedules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            shift_date DATE NOT NULL,
            shift_start TIME NULL,
            shift_end TIME NULL,
            shift_type ENUM('work', 'holiday', 'off') NOT NULL DEFAULT 'work',
            notes VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        ALTER TABLE user_schedules ADD UNIQUE INDEX idx_user_date (user_id, shift_date);
    ");

    echo "Migration successful.";
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'Duplicate key name') !== false) {
        echo "Index already exists. Migration successful.";
    } else {
        echo "Migration failed: " . $e->getMessage();
    }
}
