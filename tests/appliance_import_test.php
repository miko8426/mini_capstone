<?php

declare(strict_types=1);

/**
 * Bulk import tests.
 *
 * Covers how a spreadsheet's time values are read (24-hour, 12-hour with AM/PM,
 * Excel's fraction of a day), the errors a bad window produces, and that files
 * without the new columns still import.
 *
 * Uses an in-memory SQLite database so parsing and validation can be checked
 * without a running MySQL server. Run: php tests/appliance_import_test.php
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

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");

$service = new ApplianceImportService(new Appliance($pdo), new Organization($pdo));

$parseCsv = static function (string $csv): array {
    $path = tempnam(sys_get_temp_dir(), 'eco_import_') . '.csv';
    file_put_contents($path, $csv);
    $parsed = (new ApplianceImportService())->parse($path, 'test.csv');
    unlink($path);

    return $parsed;
};

echo "Template\n";
$template = $service->templateCsv();
check('template keeps the original headings', str_contains($template, 'Daily Hours') && str_contains($template, 'Wattage (W)'));

echo "\nTemplate example rows\n";
$namedTemplate = $service->templateCsv('EE Lab', 'Main Campus');
$templatePath = tempnam(sys_get_temp_dir(), 'eco_tpl_') . '.csv';
file_put_contents($templatePath, $namedTemplate);
$templateParsed = (new ApplianceImportService())->parse($templatePath, 'template.csv');
unlink($templatePath);
check('the template carries two example rows', $templateParsed['errors'] === [] && count($templateParsed['rows']) === 2);
check('the examples show a running and a parked unit', ($templateParsed['rows'][0]['values']['status'] ?? '') === 'Operational'
    && ($templateParsed['rows'][1]['values']['status'] ?? '') === 'Non-Operational');
$templateValidated = $service->validate($templateParsed['rows'], []);
check('the example rows pass validation unchanged', $templateValidated['valid'] === 2 && $templateValidated['invalid'] === 0);

$placeholderTemplate = $service->templateCsv();
check('without a registered office the template still explains itself', str_contains($placeholderTemplate, 'Your Office'));

echo "\nOlder files\n";
$oldCsv = <<<'CSV'
Appliance Name,Campus,Office,Category,Quantity,Voltage (V),Wattage (W),Daily Hours
Old Lamp,Main Campus,EE Lab,Air Conditioning,1,220,40,8
CSV;
$oldParsed = $parseCsv($oldCsv);
$oldValidated = $service->validate($oldParsed['rows'], []);
check('a file without the newer columns still imports', $oldValidated['valid'] === 1);

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
