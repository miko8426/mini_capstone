-- Eco Metrics - User roles reduced to Admin, Campus Director and Staff
-- Run this once on an existing installation (scripts/migrate.php applies it for
-- you). Fresh installations get the same three roles from database/seeders.sql.
--
-- The roles are renamed in place so existing accounts keep their privileges and
-- the code that checks role names keeps matching:
--   Super Admin      -> Admin
--   Campus Manager   -> Campus Director
--   Department Auditor -> Staff
--
-- Any account still holding a role that is no longer defined (Viewer) is moved
-- to Staff before that role row is deleted, because users.role_id is RESTRICT.

USE `eco_metrics_db`;

UPDATE `roles`
SET `name` = 'Admin',
    `description` = 'System administrator with full system access'
WHERE `id` = 1;

UPDATE `roles`
SET `name` = 'Campus Director',
    `description` = 'Manages one campus, its offices, thresholds and reports'
WHERE `id` = 2;

UPDATE `roles`
SET `name` = 'Staff',
    `description` = 'Manages authorized appliances and usage for one office'
WHERE `id` = 3;

UPDATE `users` SET `role_id` = 3 WHERE `role_id` NOT IN (1, 2, 3);

DELETE FROM `roles` WHERE `id` NOT IN (1, 2, 3);
