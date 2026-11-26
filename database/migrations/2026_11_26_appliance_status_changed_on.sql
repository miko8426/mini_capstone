-- Eco Metrics - Appliance lifecycle date
-- Run this once on an existing installation. Fresh installations already get
-- the column from database/schema.sql.
--
-- status_changed_on is the day the appliance last entered or left the active
-- inventory: the day it was decommissioned / put under maintenance, or the day
-- it was returned to service. Together with archived_at it lets the estimate
-- stop accruing on the day an appliance was retired instead of assuming it ran
-- for the whole month, and avoid backfilling months while it was out of service.
--
-- Existing rows are left NULL on purpose: their retirement date is unknown, so
-- the estimate reports them as unplaceable instead of inventing one.

USE `eco_metrics_db`;

ALTER TABLE `appliances`
    ADD COLUMN `status_changed_on` DATE NULL DEFAULT NULL AFTER `archived_at`;
