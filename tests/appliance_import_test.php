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
    days_per_month DECIMAL(4,2) NULL DEFAULT NULL,
    status TEXT DEFAULT 'active',
    archived_at TIMESTAMP NULL,
    status_changed_on DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL);

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");

$service = new ApplianceImportService(new Appliance($pdo), new Organization($pdo), $pdo);

$parseCsv = static function (string $csv): array {
    $path = tempnam(sys_get_temp_dir(), 'eco_import_') . '.csv';
    file_put_contents($path, $csv);
    $parsed = (new ApplianceImportService())->parse($path, 'test.csv');
    unlink($path);

    return $parsed;
};

echo "Template\n";
$template = $service->templateCsv();
$templateHeader = str_getcsv((string) strtok(substr($template, 3), "\r\n"), ',', '"', '');
check('the template header is the column list', $templateHeader === array_values(ApplianceImportService::COLUMNS));
check('the template follows the campus sheet table, then its own fields', array_slice($templateHeader, 0, 12) === [
    'Office Equipment Type', 'Brand / Model', 'Serial Number', 'Status', 'Quantity',
    'Rating (Watts)', 'Year Purchase', 'Operation Hours per Day', 'Days per Month',
    'Campus', 'Assigned Location', 'Remarks',
]);

echo "\nTemplate has no sample rows\n";
$templatePath = tempnam(sys_get_temp_dir(), 'eco_tpl_') . '.csv';
file_put_contents($templatePath, $template);
$templateParsed = (new ApplianceImportService())->parse($templatePath, 'template.csv');
unlink($templatePath);
check('the template carries headings only', $templateParsed['rows'] === []
    && str_contains(implode(' ', $templateParsed['errors']), 'No data rows'));
check('the template has a single line', count(preg_split('/\r\n|\n/', trim(substr($template, 3)))) === 1);

echo "\nOlder files\n";
$oldCsv = <<<'CSV'
Appliance Name,Campus,Office,Category,Quantity,Voltage (V),Wattage (W),Daily Hours
Old Lamp,Main Campus,EE Lab,Air Conditioning,1,220,40,8
CSV;
$oldParsed = $parseCsv($oldCsv);
$oldValidated = $service->validate($oldParsed['rows'], []);
check('a file without the newer columns still imports', $oldValidated['valid'] === 1);

echo "\nAn unknown office is created on import\n";
$singleCampus = $service->validate($parseCsv(<<<'CSV'
Appliance Name,Office,Quantity,Voltage (V),Wattage (W),Hours per Day
Stand Fan,Storage Room,1,220,60,8
CSV)['rows'], []);
check('a sheet without a Campus column uses the only campus', ($singleCampus['rows'][0]['data']['_new_office'] ?? '') === 'Storage Room'
    && ($singleCampus['rows'][0]['data']['_new_office_campus'] ?? '') === 'Main Campus');

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (2, 'North Campus', 'NC')");
$noCampus = $service->validate($parseCsv(<<<'CSV'
Appliance Name,Office,Quantity,Voltage (V),Wattage (W),Hours per Day
Monitor,Library Office,1,220,30,8
CSV)['rows'], []);
check('with several campuses an unknown office still asks for one', $noCampus['rows'][0]['data'] === null
    && str_contains(implode(' ', $noCampus['rows'][0]['errors']), 'cannot be created without a campus'));
$chosenCampus = $service->validate($parseCsv(<<<'CSV'
Appliance Name,Office,Quantity,Voltage (V),Wattage (W),Hours per Day
Monitor,Library Office,1,220,30,8
CSV)['rows'], [], 2);
check('the campus chosen on the import page files the new office', ($chosenCampus['rows'][0]['data']['_new_office_campus'] ?? '') === 'North Campus'
    && (int) ($chosenCampus['rows'][0]['data']['campus_id'] ?? 0) === 2);
$pdo->exec("DELETE FROM campuses WHERE id = 2");

$newOfficeCsv = <<<'CSV'
Appliance Name,Campus,Office,Quantity,Voltage (V),Wattage (W),Hours per Day,Days per Month
Projector,Main Campus,Research Office,2,220,300,6,20
Router,Main Campus,Research Office,1,220,15,24,30
CSV;
$newOfficeValidated = $service->validate($parseCsv($newOfficeCsv)['rows'], []);
check('an office that is not registered yet no longer fails validation', $newOfficeValidated['valid'] === 2
    && $newOfficeValidated['invalid'] === 0);
check('the row records the office it will create', ($newOfficeValidated['rows'][0]['data']['_new_office'] ?? '') === 'Research Office'
    && ($newOfficeValidated['rows'][0]['data']['_new_office_campus'] ?? '') === 'Main Campus');

$newOfficeSaved = $service->persist($newOfficeValidated['rows'], null);
check('the import reports the office it created', $newOfficeSaved['offices'] === 1
    && $newOfficeSaved['inserted'] === 2 && $newOfficeSaved['errors'] === []);
$researchOffice = $pdo->query("SELECT * FROM offices WHERE name = 'Research Office'")->fetch();
check('the office is created once for the rows that share it', $researchOffice !== false
    && (int) $pdo->query("SELECT COUNT(*) FROM offices WHERE name = 'Research Office'")->fetchColumn() === 1);
check('the office belongs to the row campus and waits for its room', (int) $researchOffice['campus_id'] === 1
    && $researchOffice['room_number'] === 'Unassigned');
check('both appliances are assigned to the new office', (int) $pdo->query(
    'SELECT COUNT(*) FROM appliances WHERE office_id = ' . (int) $researchOffice['id']
)->fetchColumn() === 2);

$reimported = $service->validate($parseCsv($newOfficeCsv)['rows'], []);
check('importing the same sheet again finds the created office', ($reimported['rows'][0]['data']['_new_office'] ?? 'x') === ''
    && (int) ($reimported['rows'][0]['data']['office_id'] ?? 0) === (int) $researchOffice['id']);
$reimportedSaved = $service->persist($reimported['rows'], null);
check('the second import creates no second office', $reimportedSaved['offices'] === 0
    && $reimportedSaved['updated'] === 2 && $reimportedSaved['errors'] === []);

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
