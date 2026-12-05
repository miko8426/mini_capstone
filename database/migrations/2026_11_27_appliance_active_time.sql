-- Eco Metrics - Appliance active time window
-- Run this once on an existing installation. Fresh installations already get
-- the columns from database/schema.sql.
--
-- active_from / active_to hold the hours the appliance is normally switched on
-- (for example 08:00 - 17:30), so the inventory can show when it is in use.
-- They are descriptive and deliberately separate from daily_operating_hours,
-- which stays the single figure the consumption estimates are based on.
--
-- Existing rows are left NULL: their real duty hours are unknown, and the
-- forms treat an empty window as "not recorded".

USE `eco_metrics_db`;

ALTER TABLE `appliances`
    ADD COLUMN `active_from` TIME NULL DEFAULT NULL AFTER `daily_operating_hours`,
    ADD COLUMN `active_to` TIME NULL DEFAULT NULL AFTER `active_from`;
