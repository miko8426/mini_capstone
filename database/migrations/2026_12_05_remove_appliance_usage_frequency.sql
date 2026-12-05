-- The appliance form no longer records a usage frequency: hours per day and
-- days per month already describe when a unit runs, so the column is dropped.
ALTER TABLE `appliances` DROP COLUMN `usage_frequency`;
