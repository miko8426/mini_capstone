-- Eco Metrics - Remove the appliance active time window
-- Run this once on an existing installation. Fresh installations already get
-- the columns without the active time window from database/schema.sql.
--
-- The inventory no longer records the time of day an appliance is switched on.
-- daily_operating_hours stays the single description of a working day, and it
-- is what every consumption estimate multiplies by.

USE `eco_metrics_db`;

ALTER TABLE `appliances`
    DROP COLUMN `active_from`,
    DROP COLUMN `active_to`;
