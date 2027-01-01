-- Migration 0024: Add Maintenance Levels and update Checklists

CREATE TABLE IF NOT EXISTS `maintenance_levels` (
    `id` INT(11) AUTO_INCREMENT PRIMARY KEY,
    `level_name` VARCHAR(100) NOT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `default_days` INT(11) NOT NULL DEFAULT 30,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed default AFNOR-style levels
INSERT IGNORE INTO `maintenance_levels` (`id`, `level_name`, `description`, `default_days`) VALUES
(1, 'Level 1 - Operator Route', 'Routine checks, basic cleaning, performed by operators.', 1),
(2, 'Level 2 - Technician Minor', 'Minor adjustments, sensor checks, performed by technicians.', 7),
(3, 'Level 3 - Specialist Major', 'Complex interventions, component repair, performed by specialists.', 30),
(4, 'Level 4 - Major Overhaul', 'Large scale operations, deep repair, performed by expert teams.', 180),
(5, 'Level 5 - OEM Rebuild', 'Factory rebuilds or specialized manufacturer service.', 365);

-- Add level and frequency to pm_checklists
ALTER TABLE `pm_checklists` ADD COLUMN `level_id` INT(11) DEFAULT NULL;
ALTER TABLE `pm_checklists` ADD COLUMN `frequency_days` INT(11) DEFAULT NULL;
