<?php

declare(strict_types=1);

/**
 * Month-scoped appliance import tests.
 *
 * Covers the monthly recording date, the rule that an existing description is
 * overwritten instead of duplicated, and that the imported month's usage is
 * stored once per appliance and replaced on a second import.
 *
 * Uses an in-memory SQLite database. Run: php tests/appliance_month_import_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\Organization;
use App\Services\ApplianceImportService;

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
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");
$pdo->exec("INSERT INTO appliances (id, office_id, name, wattage, quantity, daily_operating_hours)
            VALUES (1, 1, 'Split AC 2HP', 1000, 1, 8)");

$service = new ApplianceImportService(
    new Appliance($pdo),
    new Organization($pdo),
    $pdo
);

$parseCsv = static function (string $csv): array {
    $path = tempnam(sys_get_temp_dir(), 'eco_appliance_') . '.csv';
    file_put_contents($path, $csv);
    $parsed = (new ApplianceImportService())->parse($path, 'test.csv');
    unlink($path);

    return $parsed;
};

$csv = <<<'CSV'
Appliance Name,Campus,Office,Category,Quantity,Voltage (V),Wattage (W),Daily Hours
Split AC 2HP,Main Campus,EE Lab,Air Conditioning,1,220,1200,6
Ceiling Fan,Main Campus,EE Lab,Air Conditioning,2,220,80,10
CSV;

echo "An existing description is an overwrite, not an error\n";
$parsed = $parseCsv($csv);
check('the file parses', $parsed['errors'] === [] && count($parsed['rows']) === 2);

$validated = $service->validate($parsed['rows'], []);
check('both rows pass validation', $validated['valid'] === 2 && $validated['invalid'] === 0);
check('the existing appliance is marked as an overwrite', $validated['rows'][0]['existing'] === true);
check('the new appliance is not', $validated['rows'][1]['existing'] === false);

$withoutMonth = $service->persist($validated['rows']);
check('a missing month still saves the inventory', $withoutMonth['inserted'] === 1 && $withoutMonth['updated'] === 1);
check('without a month no usage is recorded', $withoutMonth['months'] === 0);

echo "\nImporting for a month, with a repeated description\n";
$pdo->exec("DELETE FROM appliances WHERE id <> 1");
$pdo->exec("UPDATE appliances SET wattage = 1000, daily_operating_hours = 8 WHERE id = 1");
$pdo->exec('DELETE FROM consumption_snapshots');
$pdo->exec('DELETE FROM appliance_usage_records');

$validated = $service->validate($parseCsv($csv)['rows'], []);
$saved = $service->persist($validated['rows'], '2026-10', 1, 'october.csv');
check('the import saves without errors', $saved['errors'] === []);
check('one appliance is updated and one is created', $saved['updated'] === 1 && $saved['inserted'] === 1);
check('no duplicate appliance was added', (int) $pdo->query('SELECT COUNT(*) FROM appliances')->fetchColumn() === 2);
check('the existing description keeps its id', (int) $pdo->query("SELECT COUNT(*) FROM appliances WHERE name = 'Split AC 2HP'")->fetchColumn() === 1);
check('the existing appliance takes the file values', closeTo((float) $pdo->query('SELECT wattage FROM appliances WHERE id = 1')->fetchColumn(), 1200.0));
check('the existing appliance keeps its hours from the file', closeTo((float) $pdo->query('SELECT daily_operating_hours FROM appliances WHERE id = 1')->fetchColumn(), 6.0));
check('both appliances record the month', $saved['months'] === 2);
check('two snapshots exist for the month', (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start = '2026-10-01'")->fetchColumn() === 2);

$october = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_id = 1")->fetch();
check('the month total uses the imported hours', closeTo((float) $october['total_kwh'], 223.2));
check('the month cost follows the total', closeTo((float) $october['electricity_cost'], 2232.0, 0.01));
check('the snapshot notes the source file', str_contains((string) $october['notes'], 'october.csv'));
check('one usage log row per appliance', (int) $pdo->query('SELECT COUNT(*) FROM appliance_usage_records')->fetchColumn() === 2);

echo "\nRe-importing the same month replaces it\n";
$again = $service->validate($parseCsv(<<<'CSV'
Appliance Name,Campus,Office,Category,Quantity,Voltage (V),Wattage (W),Daily Hours
Split AC 2HP,Main Campus,EE Lab,Air Conditioning,1,220,1200,8
CSV)['rows'], []);
$savedAgain = $service->persist($again['rows'], '2026-10', 1, 'october-fixed.csv');
check('the appliance is updated, not duplicated', $savedAgain['updated'] === 1 && $savedAgain['inserted'] === 0);
check('the appliance count stays the same', (int) $pdo->query('SELECT COUNT(*) FROM appliances')->fetchColumn() === 2);
check('the month still has one record for that appliance', (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE appliance_id = 1 AND period_start = '2026-10-01'")->fetchColumn() === 1);

$updated = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_id = 1")->fetch();
check('the overwritten total follows the new hours', closeTo((float) $updated['total_kwh'], 297.6));
check('the usage log is corrected, not appended', (int) $pdo->query("SELECT COUNT(*) FROM appliance_usage_records WHERE appliance_id = 1 AND usage_date = '2026-10-01'")->fetchColumn() === 1);
check('the usage log holds the new hours', closeTo((float) $pdo->query("SELECT hours_per_day FROM appliance_usage_records WHERE appliance_id = 1")->fetchColumn(), 8.0));

echo "\nA different month is a separate record\n";
$november = $service->validate($parseCsv(<<<'CSV'
Appliance Name,Campus,Office,Category,Quantity,Voltage (V),Wattage (W),Daily Hours
Split AC 2HP,Main Campus,EE Lab,Air Conditioning,1,220,1200,8
CSV)['rows'], []);
$pdo->exec("DELETE FROM consumption_snapshots WHERE period_start = '2026-11-01'");
$novemberSaved = $service->persist($november['rows'], '2026-11', 1, 'november.csv');
check('November is written separately', $novemberSaved['months'] === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start = '2026-11-01'")->fetchColumn() === 1);

echo "\nA month with no rate keeps the inventory but records no usage\n";
$pdo->exec('DELETE FROM electricity_rates');
$noRate = $service->validate($parseCsv($csv)['rows'], []);
$noRateSaved = $service->persist($noRate['rows'], '2026-12', 1, 'december.csv');
check('the inventory is still saved', $noRateSaved['inserted'] === 0 && $noRateSaved['updated'] === 2);
check('the missing rate is reported', $noRateSaved['warnings'] !== []);
check('nothing is recorded for that month', (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start = '2026-12-01'")->fetchColumn() === 0);

echo "\nAn invalid month is refused\n";
$bad = $service->persist($noRate['rows'], '2026-13', 1);
check('an invalid month writes nothing', $bad['errors'] !== [] && $bad['inserted'] === 0 && $bad['updated'] === 0);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
