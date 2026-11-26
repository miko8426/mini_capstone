-- One snapshot per appliance and reporting period.
--
-- scripts/close_month.php checks for an existing snapshot before writing, and
-- this index is the hard backstop for a repeated or overlapping run. Rows whose
-- appliance was deleted keep a NULL appliance_id, which MySQL allows to repeat.

ALTER TABLE `consumption_snapshots`
    ADD UNIQUE KEY `uq_snapshot_appliance_period` (`appliance_id`, `period_start`, `period_end`);
