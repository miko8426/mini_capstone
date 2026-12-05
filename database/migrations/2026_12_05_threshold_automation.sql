-- Eco Metrics - Automatic consumption thresholds
-- Run this once on an existing installation. Fresh installations already get
-- the columns from database/schema.sql.
--
-- mode = 'automatic' means the monthly limit is derived from the active
-- appliance inventory (quantity x wattage x daily hours x days in the month)
-- instead of the figure typed into the form, so it keeps up with the
-- inventory. tolerance_percentage is the headroom added to that baseline.
-- Existing thresholds stay 'manual' with their stored limit.

USE `eco_metrics_db`;

ALTER TABLE `consumption_thresholds`
    ADD COLUMN `mode` ENUM('manual', 'automatic') NOT NULL DEFAULT 'manual' AFTER `scope_id`,
    ADD COLUMN `tolerance_percentage` DECIMAL(5, 2) NOT NULL DEFAULT 10.00 AFTER `alert_percentage`;
