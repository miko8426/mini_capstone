-- Remove appliance categories.
--
-- The inventory assigns appliances to an office only. Snapshots no longer
-- freeze a category name, so the category reporting and grouping goes with the
-- table.
ALTER TABLE `consumption_snapshots` DROP COLUMN `category_name`;

ALTER TABLE `appliances`
    DROP FOREIGN KEY `fk_appliances_category`,
    DROP INDEX `idx_appliances_category`,
    DROP COLUMN `category_id`;

DROP TABLE IF EXISTS `appliance_categories`;
