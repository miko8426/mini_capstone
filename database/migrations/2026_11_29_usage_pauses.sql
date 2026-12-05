-- Eco Metrics - Brownout usage pauses
-- Run this once on an existing installation (scripts/migrate.php applies it for
-- you). Fresh installations already get the table from database/schema.sql.
--
-- A pause is a start/end interval during which no appliance accrued usage
-- because the power was out. Storing the interval instead of a flag lets the
-- estimates subtract exactly that wall-clock time later.
--
-- Only one pause is open at a time (ended_at IS NULL); resuming closes it.
--
-- consumption_snapshots.days_in_period becomes DECIMAL so a month close can
-- record the fractional day a pause removed (for example 30.79 days).

USE `eco_metrics_db`;

CREATE TABLE IF NOT EXISTS `usage_pauses` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `started_at` DATETIME NOT NULL,
    `ended_at` DATETIME NULL DEFAULT NULL,
    `started_by` INT UNSIGNED NULL DEFAULT NULL,
    `ended_by` INT UNSIGNED NULL DEFAULT NULL,
    `note` VARCHAR(255) NULL DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_pause_started_by` FOREIGN KEY (`started_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk_pause_ended_by` FOREIGN KEY (`ended_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    INDEX `idx_pause_open` (`ended_at`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `consumption_snapshots`
    MODIFY COLUMN `days_in_period` DECIMAL(6, 2) NOT NULL;
