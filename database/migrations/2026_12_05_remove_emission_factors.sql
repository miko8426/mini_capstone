-- Eco Metrics - Carbon emission factors removed
-- Run this once on an existing installation (scripts/migrate.php applies it for
-- you). Fresh installations no longer create any of this.
--
-- The system tracks electricity consumption and cost only, so the emission
-- factor module and the frozen per-snapshot factor/CO2 values go with it:
--   * `emission_factors` (the administrator-managed factor history) is dropped
--   * `consumption_snapshots.emission_factor` and `.co2_kg` are dropped
--
-- Snapshots themselves, their kWh and their cost stay untouched; only the
-- carbon columns are lost from historical rows.

USE `eco_metrics_db`;

ALTER TABLE `consumption_snapshots`
    DROP COLUMN `emission_factor`,
    DROP COLUMN `co2_kg`;

DROP TABLE IF EXISTS `emission_factors`;
