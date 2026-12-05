<?php

declare(strict_types=1);

/**
 * Inventory CSV export tests.
 *
 * Covers which appliances the export includes, the headings it writes, how
 * numbers are formatted, and that the file parses back
 * through bulk import with the same values.
 *
 * Uses an in-memory SQLite database so the export can be checked without a
 * running MySQL server. Run: php tests/appliance_export_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\Organization;
use App\Services\ApplianceExportService;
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
    usage_frequency TEXT NOT NULL DEFAULT 'daily',
    status TEXT DEFAULT 'active',
    archived_at TIMESTAMP NULL,
    status_changed_on DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL);

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC'), (2, 'North Campus', 'NC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab'), (2, 2, 'AD-201', 'Admin')");

$appliances = new Appliance($pdo);

$splitAc = $appliances->create([
    'office_id' => 1,
    'name' => 'Split AC, "Big"',
    'brand_model' => 'Carrier 2.0',
    'quantity' => 2,
    'voltage' => 220,
    'wattage' => 1500,
    'daily_operating_hours' => 9.5,
    'usage_frequency' => 'daily',
    'status' => 'active',
]);

$deskLamp = $appliances->create([
    'office_id' => 2,
    'name' => 'Desk Lamp',
    'brand_model' => '',
    'quantity' => 3,
    'voltage' => 220,
    'wattage' => 20,
    'daily_operating_hours' => 4,
    'usage_frequency' => 'occasional',
    'status' => 'under_maintenance',
]);

$oldFan = $appliances->create([
    'office_id' => 1,
    'name' => 'Old Fan',
    'brand_model' => '',
    'quantity' => 1,
    'voltage' => 220,
    'wattage' => 60,
    'daily_operating_hours' => 6,
    'usage_frequency' => 'daily',
    'status' => 'active',
]);
$appliances->archive($oldFan);

$export = new ApplianceExportService();

$parseCsv = static function (string $csv): array {
    $path = tempnam(sys_get_temp_dir(), 'eco_export_') . '.csv';
    file_put_contents($path, $csv);
    $parsed = (new ApplianceImportService())->parse($path, 'export.csv');
    unlink($path);

    return $parsed;
};

$byName = static function (array $rows, string $name): ?array {
    foreach ($rows as $row) {
        if (($row['values']['name'] ?? '') === $name) {
            return $row;
        }
    }

    return null;
};

echo "Which rows are exported\n";
$rows = $appliances->exportRows([]);
check('the active inventory is exported', count($rows) === 2);
check('archived appliances are left out', !in_array('Old Fan', array_column($rows, 'name'), true));
check('a campus filter narrows the file', count($appliances->exportRows(['campus_id' => 2])) === 1);
check('an office filter narrows the file', count($appliances->exportRows(['office_id' => 1])) === 1);
check('the archived filter exports archived rows', array_column($appliances->exportRows(['status' => 'archived']), 'name') === ['Old Fan']);
check('a search term narrows the file', array_column($appliances->exportRows(['search' => 'Desk']), 'name') === ['Desk Lamp']);
check('rows are grouped by campus, then office, then name', array_column($rows, 'name') === ['Split AC, "Big"', 'Desk Lamp']);

echo "\nFile format\n";
$csv = $export->csv($rows);
check('the file starts with a UTF-8 BOM for Excel', str_starts_with($csv, "\xEF\xBB\xBF"));

$lines = preg_split("/\r\n|\n/", trim(substr($csv, 3))) ?: [];
check(
    'the header row is the import template headings',
    str_getcsv($lines[0] ?? '', ',', '"', '') === array_values(ApplianceImportService::COLUMNS)
);
check('one line per appliance follows the header', count($lines) === 3);
check('headings cover every importable column', str_contains($lines[0] ?? '', 'Daily Hours')
    && str_contains($lines[0] ?? '', 'Wattage (W)')
    && str_contains($lines[0] ?? '', 'Frequency'));

$empty = $export->csv([]);
check('an empty inventory still exports the header row', substr_count(trim(substr($empty, 3)), "\n") === 0);

echo "\nValues read back by the importer\n";
$parsed = $parseCsv($csv);
check('the exported file parses as an import file', $parsed['errors'] === [] && count($parsed['rows']) === 2);

$split = $byName($parsed['rows'], 'Split AC, "Big"');
check('a name with commas and quotes survives the round trip', $split !== null);
check('campus and office are written by name', ($split['values']['campus'] ?? '') === 'Main Campus'
    && ($split['values']['office'] ?? '') === 'EE Lab');
check('whole numbers have no trailing zeros', ($split['values']['voltage'] ?? '') === '220'
    && ($split['values']['wattage'] ?? '') === '1500'
    && ($split['values']['quantity'] ?? '') === '2');
check('half hours keep their decimal', ($split['values']['daily_operating_hours'] ?? '') === '9.5');
$lamp = $byName($parsed['rows'], 'Desk Lamp');
check('an empty brand stays empty', ($lamp['values']['brand_model'] ?? null) === '');
check('frequency and status carry their stored values', ($lamp['values']['usage_frequency'] ?? '') === 'occasional'
    && ($lamp['values']['status'] ?? '') === 'under_maintenance');

echo "\nRound trip through import validation\n";
$pdo->exec('DELETE FROM appliances');
$importService = new ApplianceImportService(new Appliance($pdo), new Organization($pdo));
$validated = $importService->validate($parsed['rows'], []);

check('every exported row imports without an error', $validated['valid'] === 2 && $validated['invalid'] === 0);

$data = [];
foreach ($validated['rows'] as $row) {
    if (is_array($row['data'])) {
        $data[$row['data']['name']] = $row['data'];
    }
}
check('the numbers read back unchanged', ($data['Split AC, "Big"']['wattage'] ?? 0.0) === 1500.0
    && ($data['Split AC, "Big"']['daily_operating_hours'] ?? 0.0) === 9.5
    && ($data['Desk Lamp']['quantity'] ?? 0) === 3);
check('the office resolves to the same record', ($data['Desk Lamp']['office_id'] ?? 0) === 2);
check('frequency and status read back unchanged', ($data['Desk Lamp']['usage_frequency'] ?? '') === 'occasional'
    && ($data['Desk Lamp']['status'] ?? '') === 'under_maintenance');

echo "\nNumber formatting\n";
check('220.00 becomes 220', ApplianceExportService::number(220.0) === '220');
check('9.50 becomes 9.5', ApplianceExportService::number(9.5) === '9.5');
check('0.25 keeps both decimals', ApplianceExportService::number(0.25) === '0.25');
check('0 stays 0', ApplianceExportService::number(0.0) === '0');

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
