-- Eco Metrics - Appliance item details from the monthly equipment sheet
-- Run this once on an existing installation. Fresh installations already get
-- the columns from database/schema.sql.
--
-- The campus equipment sheet records a Serial Number, a Year Purchase and a
-- Remarks note next to every item. They used to be validated and thrown away;
-- they are stored now so the imported record keeps what the sheet said.
--
-- Existing rows are left NULL: their real values are unknown until the sheet
-- for their month is imported again.

USE `eco_metrics_db`;

ALTER TABLE `appliances`
    ADD COLUMN `serial_number` VARCHAR(100) NULL DEFAULT NULL AFTER `brand_model`,
    ADD COLUMN `year_purchased` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `daily_operating_hours`,
    ADD COLUMN `remarks` VARCHAR(255) NULL DEFAULT NULL AFTER `year_purchased`;
