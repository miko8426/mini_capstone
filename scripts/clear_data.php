<?php

declare(strict_types=1);

/**
 * clear_data.php
 *
 * Clears all operational data from the eco_metrics_db database while preserving:
 *   - roles
 *   - users
 *   - campuses       (organizations)
 *   - offices        (organizations)
 *
 * Tables cleared (in dependency order):
 *   appliance_usage_records, consumption_snapshots, consumption_records,
 *   notifications, consumption_thresholds, audit_logs, usage_pauses,
 *   appliances, electricity_rates, system_settings,
 *   user_permissions
 *
 * Usage:
 *   php scripts/clear_data.php --force
 *   or: CONFIRM_CLEAR=1 php scripts/clear_data.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Models\Database;
use App\Helpers\Env;

// ---------------------------------------------------------------------------
// Safety confirmation
// ---------------------------------------------------------------------------
$force = in_array('--force', $argv, true) || getenv('CONFIRM_CLEAR') === '1';

if (!$force) {
    fwrite(STDERR, <<<EOF

ERROR: Destructive operation blocked.

This script will permanently delete ALL data from the following tables:
  - user_permissions
  - appliances
  - appliance_usage_records
  - electricity_rates
  - consumption_snapshots
  - consumption_records
  - consumption_thresholds
  - notifications
  - audit_logs
  - usage_pauses
  - system_settings

Preserved tables: roles, users, campuses, offices

To confirm, run:
  php scripts/clear_data.php --force
  or: CONFIRM_CLEAR=1 php scripts/clear_data.php

EOF);
    exit(1);
}

// ---------------------------------------------------------------------------
// Bootstrap database connection
// ---------------------------------------------------------------------------
try {
    $db = Database::getInstance();
    $pdo = $db->getConnection();
} catch (\Throwable $e) {
    fwrite(STDERR, "Database connection failed: " . $e->getMessage() . "\n");
    exit(1);
}

$database = Env::get('DB_DATABASE', 'eco_metrics_db');
fwrite(STDOUT, "Connected to database: {$database}\n\n");

// ---------------------------------------------------------------------------
// Tables to clear, ordered to respect foreign key dependencies.
// Child tables first, parent tables last.
// ---------------------------------------------------------------------------
$clearOrder = [
    'appliance_usage_records',
    'consumption_snapshots',
    'consumption_records',
    'notifications',
    'consumption_thresholds',
    'audit_logs',
    'usage_pauses',
    'appliances',
    'electricity_rates',
    'system_settings',
    'user_permissions',
];

$deletedCounts = [];

try {
    // Disable foreign key checks so we can delete in any safe order
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

    // Start a transaction for atomicity
    $pdo->beginTransaction();

    foreach ($clearOrder as $table) {
        // Verify table exists before attempting deletion
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = ? AND table_name = ?"
        );
        $stmt->execute([$database, $table]);
        $exists = (int) $stmt->fetchColumn() > 0;

        if (!$exists) {
            fwrite(STDOUT, "  [SKIP] {$table} (table does not exist)\n");
            continue;
        }

        // Get row count before deletion
        $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$table}`");
        $before = (int) $countStmt->fetchColumn();

        // Delete all rows
        $delStmt = $pdo->prepare("DELETE FROM `{$table}`");
        $delStmt->execute();
        $deleted = $delStmt->rowCount();

        $deletedCounts[$table] = $deleted;
        fwrite(STDOUT, "  [OK]   {$table}: {$deleted} row(s) deleted\n");
    }

    $pdo->commit();
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

} catch (\Throwable $e) {
    try {
        $pdo->rollBack();
    } catch (\Throwable $rollbackErr) {
        // ignore rollback errors
    }
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    } catch (\Throwable $fkErr) {
        // ignore
    }
    fwrite(STDERR, "\nERROR: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Transaction rolled back. Foreign key checks re-enabled.\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
$total = array_sum($deletedCounts);
fwrite(STDOUT, "\n=== Clear Complete ===\n");
fwrite(STDOUT, "Total rows deleted: {$total}\n");
fwrite(STDOUT, "Preserved tables: roles, users, campuses, offices\n");
