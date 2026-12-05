<?php

declare(strict_types=1);

/**
 * Month-scoped usage recording tests.
 *
 * Covers the month key, the figures an appliance is recorded with, and that an
 * appliance which already holds a record for the month is corrected instead of
 * being recorded a second time.
 *
 * Uses an in-memory SQLite database. Run: php tests/usage_import_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\UsageImportService;

$failures = 0;
$checks = 0;

function check(string $label, bool $condition): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "  PASS  {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL  {$label}\n";
}

function closeTo(float $actual, float $expected, float $epsilon = 0.0001): bool
{
    return abs($actual - $expected) <= $epsilon;
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

$pdo->exec(<<<'SQL'
CREATE TABLE campuses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    code TEXT NOT NULL
);
CREATE TABLE offices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    campus_id INTEGER NOT NULL,
    room_number TEXT NOT NULL,
    name TEXT NOT NULL,
    floor_level INTEGER DEFAULT 1
);
CREATE TABLE appliances (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    office_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    brand_model TEXT NULL,
    serial_number TEXT NULL,
    year_purchased INTEGER NULL,
    remarks TEXT NULL,
    voltage DECIMAL(8,2) NOT NULL DEFAULT 220,
    wattage DECIMAL(10,2) NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    daily_operating_hours DECIMAL(5,2) NOT NULL DEFAULT 0,
    days_per_month DECIMAL(4,2) NULL DEFAULT NULL,
    status TEXT DEFAULT 'active',
    archived_at TIMESTAMP NULL,
    status_changed_on DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE electricity_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    effective_date DATE NOT NULL,
    rate_per_kwh DECIMAL(10,4) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE consumption_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appliance_id INTEGER NULL,
    campus_id INTEGER NULL,
    office_id INTEGER NULL,
    recorded_by INTEGER NULL,
    period_type TEXT NOT NULL DEFAULT 'monthly',
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    appliance_name TEXT NOT NULL,
    campus_name TEXT NOT NULL,
    office_name TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    wattage DECIMAL(10,2) NOT NULL,
    daily_operating_hours DECIMAL(5,2) NOT NULL,
    days_per_month DECIMAL(4,2) NULL DEFAULT NULL,
    days_in_period DECIMAL(6,2) NOT NULL,
    total_kwh DECIMAL(14,4) NOT NULL,
    rate_per_kwh DECIMAL(10,4) NOT NULL,
    electricity_cost DECIMAL(14,2) NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE appliance_usage_records (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appliance_id INTEGER NOT NULL,
    recorded_by INTEGER NULL,
    hours_per_day DECIMAL(5,2) NOT NULL,
    days_per_week DECIMAL(3,1) NOT NULL,
    usage_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL);

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");
$pdo->exec("INSERT INTO appliances (id, office_id, name, wattage, quantity, daily_operating_hours) VALUES\n    (1, 1, 'Server Rack', 1000, 1, 10)");
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");

$service = new UsageImportService($pdo);

echo "Month selection\n";
check('a month key becomes its first and last day', UsageImportService::monthRange('2026-10') === ['2026-10-01', '2026-10-31']);
check('February follows the leap year', UsageImportService::monthRange('2028-02') === ['2028-02-01', '2028-02-29']);
check('a month outside the calendar is rejected', UsageImportService::monthRange('2026-13') === null);
check('a partial month is rejected', UsageImportService::monthRange('2026-1') === null);
check('an empty month is rejected', UsageImportService::monthRange('') === null);

echo "\nThe appliance payload a record needs\n";
$payload = $service->applianceData(1, 10.0, 7.0);
check('the payload carries the appliance figures', $payload !== null
    && $payload['appliance_name'] === 'Server Rack'
    && $payload['office_name'] === 'EE Lab'
    && $payload['campus_name'] === 'Main Campus'
    && (int) $payload['quantity'] === 1);
check('an unknown appliance has no payload', $service->applianceData(999, 10.0, 7.0) === null);

echo "\nSaving a month\n";
$created = $service->saveMonth($payload, '2026-10', 1, 'october.csv', 18);
check('the month record is created', $created === 'created');

$snapshot = $pdo->query('SELECT * FROM consumption_snapshots')->fetch();
check('the period is the whole selected month', $snapshot['period_start'] === '2026-10-01'
    && $snapshot['period_end'] === '2026-10-31');
check('the total uses quantity x watts x hours x days', closeTo((float) $snapshot['total_kwh'], 180.0));
check('the cost follows the recorded rate', closeTo((float) $snapshot['electricity_cost'], 1800.0, 0.01));
check('the record remembers where it came from', str_contains((string) $snapshot['notes'], 'october.csv'));
check('the usage log has one row', (int) $pdo->query('SELECT COUNT(*) FROM appliance_usage_records')->fetchColumn() === 1);

echo "\nThe same appliance and month overwrites instead of duplicating\n";
$shorter = $service->applianceData(1, 8.0, 7.0);
check('the second save overwrites', $service->saveMonth($shorter, '2026-10', 1, 'october-fixed.csv', 18) === 'overwritten');
check('no second record was added', (int) $pdo->query('SELECT COUNT(*) FROM consumption_snapshots')->fetchColumn() === 1);

$updated = $pdo->query('SELECT * FROM consumption_snapshots')->fetch();
check('the total follows the new hours', closeTo((float) $updated['total_kwh'], 144.0));
check('the cost follows the new total', closeTo((float) $updated['electricity_cost'], 1440.0, 0.01));
check('the usage log still has one row', (int) $pdo->query('SELECT COUNT(*) FROM appliance_usage_records')->fetchColumn() === 1);
check('the usage log follows the corrected hours', closeTo((float) $pdo->query('SELECT hours_per_day FROM appliance_usage_records')->fetchColumn(), 8.0));

echo "\nA different month is a different record\n";
check('the next month is created', $service->saveMonth($payload, '2026-11', 1, 'november.csv', 30) === 'created');
check('the next month adds its own record', (int) $pdo->query('SELECT COUNT(*) FROM consumption_snapshots')->fetchColumn() === 2);

echo "\nAn unusable month writes nothing\n";
check('a month outside the calendar is skipped', $service->saveMonth($payload, '2026-13', 1) === 'skipped');
check('nothing was written for it', (int) $pdo->query('SELECT COUNT(*) FROM consumption_snapshots')->fetchColumn() === 2);

$pdo->exec('DELETE FROM electricity_rates');
check('a month with no rate is skipped', $service->saveMonth($payload, '2026-12', 1) === 'skipped');
check('no record was written without a rate', (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start = '2026-12-01'")->fetchColumn() === 0);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
