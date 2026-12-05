-- Eco Metrics - Days per Month on the appliance inventory
-- Run this once on an existing installation. Fresh installations already get
-- the column from database/schema.sql.
--
-- The equipment sheet records two figures next to every item: hours per day and
-- days per month (22 in a normal month, "N/A" for a unit that is not running).
-- Only the hours were stored, so the days figure was validated and thrown away.
-- It is stored now, which is also what the monthly estimate on the appliance
-- page uses instead of assuming 30 days.
--
-- Existing rows are left NULL: their real value is unknown until the sheet for
-- their month is imported again.

USE `eco_metrics_db`;

ALTER TABLE `appliances`
    ADD COLUMN `days_per_month` DECIMAL(4, 2) NULL DEFAULT NULL AFTER `daily_operating_hours`;
