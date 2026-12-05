<?php

declare(strict_types=1);

/**
 * Monthly equipment sheet import tests.
 *
 * The sheet used by the campus is laid out as: Office Equipment Type,
 * Brand/Model, Serial Number, Status, Quantity, Rating (Watts), Year Purchase,
 * Operation Hours per Day, Days per Month, Assigned Location, Remarks, Watts,
 * Hours per Day, Consumption per Day and a Total Consumption column. This
 * checks that those headings are read, that Operational/Non-Operational and
 * N/A cells are handled, that the sheet's kWh figures are verified, and that
 * the recorded month uses the days the unit actually ran.
 *
 * Uses an in-memory SQLite database. Run: php tests/appliance_sheet_import_test.php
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

function closeTo(float $actual, float $expected, float $epsilon = 0.001): bool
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

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'CHMSU_TALISAY(MAIN-CAMPUS)', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES
    (1, 1, 'SH-101', 'Dean Office'),
    (2, 1, 'SH-102', 'BSIS FACULTY OFFICE'),
    (3, 1, 'SH-103', 'REGISTRAR OFFICE')");
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");

$service = new ApplianceImportService(
    new Appliance($pdo),
    new Organization($pdo),
    $pdo
);

$parseCsv = static function (string $csv): array {
    $path = tempnam(sys_get_temp_dir(), 'eco_sheet_') . '.csv';
    file_put_contents($path, $csv);
    $parsed = (new ApplianceImportService())->parse($path, 'sheet.csv');
    unlink($path);

    return $parsed;
};

$sheet = <<<'CSV'
MONTH OF : JANUARY 2026,,,,,,,,,,,,,,
OFFICE EQUIPMENT TYPE,BRAND/MODEL,Serial Number,STATUS,QUANTITY,RATING (WATTS),YEAR PURCHASE,OPERATION HOURS PER DAY,DAYS PER MONTH,ASSIGNED LOCATION,Remarks,WATTS,HOURS PER DAY,CONSUMPTION PER DAY (kWh),TOTAL CONSUMPTION JANUARY (kWh)
LAPTOP,ACER ASPIRE 3414-33,SN-001,OPERATIONAL,1,45W,2024,8,18,BSIS FACULTY OFFICE,,45,8,0.360,6.480
AIRCON,SECURE,NSN,NON-OPERATIONAL,2,100W,2022,N/A,N/A,REGISTRAR OFFICE,for repair,100,N/A,0.000,0.000
PRINTER,EPSON L3210,X8ZJ6T48,OPERATIONAL,1,20,2023,8,18,BSIS FACULTY OFFICE,,20,8,0.160,2.880
CSV;

echo "The sheet's own headings are read\n";
$parsed = $parseCsv($sheet);
check('the title row above the headings is skipped', $parsed['errors'] === [] && count($parsed['rows']) === 3);

$validated = $service->validate($parsed['rows'], []);
$rows = $validated['rows'];
check('all three rows pass validation', $validated['valid'] === 3 && $validated['invalid'] === 0);

check('the brand/model becomes the appliance description', ($rows[0]['data']['name'] ?? '') === 'ACER ASPIRE 3414-33');
check('Operational maps to the active status', ($rows[0]['data']['status'] ?? '') === 'active');
check('the sheet hours and days are kept', closeTo((float) ($rows[0]['data']['daily_operating_hours'] ?? 0), 8.0)
    && closeTo((float) ($rows[0]['data']['days_per_month'] ?? 0), 18.0));
check('the watts value ignores its unit', closeTo((float) ($rows[0]['data']['wattage'] ?? 0), 45.0));
check('the sheet location picks the registered office', (int) ($rows[0]['data']['office_id'] ?? 0) === 2);

check('Non-Operational maps to under maintenance', ($rows[1]['data']['status'] ?? '') === 'under_maintenance');
check('N/A hours become zero for a unit that is not running', closeTo((float) ($rows[1]['data']['daily_operating_hours'] ?? -1), 0.0));
check('N/A days become zero as well', closeTo((float) ($rows[1]['data']['days_per_month'] ?? -1), 0.0));

echo "\nThe sheet's kWh columns are checked\n";
$mismatch = $service->validate($parseCsv(str_replace('0.360,6.480', '0.900,6.480', $sheet))['rows'], []);
check('a wrong Consumption per Day is rejected', $mismatch['rows'][0]['data'] === null
    && str_contains(implode(' ', $mismatch['rows'][0]['errors']), 'does not match quantity x watts x hours'));

$badTotal = $service->validate($parseCsv(str_replace('0.360,6.480', '0.360,9.999', $sheet))['rows'], []);
check('a wrong Total Consumption is rejected', $badTotal['rows'][0]['data'] === null
    && str_contains(implode(' ', $badTotal['rows'][0]['errors']), 'does not match consumption per day x days per month'));

$badStatus = $service->validate($parseCsv(str_replace('OPERATIONAL,1,45W', 'BROKEN,1,45W', $sheet))['rows'], []);
check('an unknown status is rejected', $badStatus['rows'][0]['data'] === null
    && str_contains(implode(' ', $badStatus['rows'][0]['errors']), 'Status "BROKEN" is not valid'));

$badYear = $service->validate($parseCsv(str_replace(',2024,8', ',1899,8', $sheet))['rows'], []);
check('an impossible purchase year is rejected', $badYear['rows'][0]['data'] === null
    && str_contains(implode(' ', $badYear['rows'][0]['errors']), 'Year Purchase'));

echo "\nThe month's total uses the sheet's days\n";
$validated = $service->validate($parseCsv($sheet)['rows'], []);
$saved = $service->persist($validated['rows'], '2026-01', 1, 'JANUARY-2026-HSHS-1.csv');
check('both running units are recorded for the month', $saved['months'] === 3 && $saved['errors'] === []);

$laptop = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_name = 'ACER ASPIRE 3414-33'")->fetch();
check('the month total matches the sheet total', closeTo((float) $laptop['total_kwh'], 6.48));
check('the cost follows the recorded rate', closeTo((float) $laptop['electricity_cost'], 64.80, 0.01));
check('the recorded period counts the days the unit ran', closeTo((float) $laptop['days_in_period'], 18.0));

$aircon = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_name = 'SECURE'")->fetch();
check('a unit that is not running records zero', closeTo((float) $aircon['total_kwh'], 0.0));

echo "\nThe item details are stored, not discarded\n";
$laptopItem = $pdo->query("SELECT * FROM appliances WHERE name = 'ACER ASPIRE 3414-33'")->fetch();
check('the serial number is stored', ($laptopItem['serial_number'] ?? null) === 'SN-001');
check('the purchase year is stored', (int) ($laptopItem['year_purchased'] ?? 0) === 2024);

$airconItem = $pdo->query("SELECT * FROM appliances WHERE name = 'SECURE'")->fetch();
check('the remarks are stored', ($airconItem['remarks'] ?? null) === 'for repair');
check('a blank remark is stored as nothing', array_key_exists('remarks', $laptopItem) && $laptopItem['remarks'] === null);

echo "\nTwo units of the same model stay separate\n";
$duplicateModel = <<<'CSV'
OFFICE EQUIPMENT TYPE,BRAND/MODEL,Serial Number,STATUS,QUANTITY,RATING (WATTS),OPERATION HOURS PER DAY,DAYS PER MONTH,ASSIGNED LOCATION
DESKTOP,ACER ASPIRE C24-11,SN-A,OPERATIONAL,1,50W,8,18,BSIS FACULTY OFFICE
DESKTOP,ACER ASPIRE C24-11,SN-B,OPERATIONAL,1,50W,8,18,BSIS FACULTY OFFICE
CSV;
$sameModel = $service->validate($parseCsv($duplicateModel)['rows'], []);
check('both serials pass validation', $sameModel['valid'] === 2 && $sameModel['invalid'] === 0);
$sameModelSaved = $service->persist($sameModel['rows'], '2026-01', 1, 'two-units.csv');
check('each serial becomes its own appliance', $sameModelSaved['inserted'] === 2 && $sameModelSaved['errors'] === []);

$sameModelAgain = $service->validate($parseCsv($duplicateModel)['rows'], []);
check('re-importing them overwrites instead of adding more', $sameModelAgain['rows'][0]['existing'] === true
    && $sameModelAgain['rows'][1]['existing'] === true);

echo "\nIdentical serial-less rows count as units of one appliance\n";
$unitsCsv = <<<'CSV'
OFFICE EQUIPMENT TYPE,BRAND/MODEL,Serial Number,STATUS,QUANTITY,RATING (WATTS),OPERATION HOURS PER DAY,DAYS PER MONTH,ASSIGNED LOCATION
UPS,APC,,OPERATIONAL,1,65W,8,18,BSIS FACULTY OFFICE
UPS,APC,,OPERATIONAL,1,65W,8,18,BSIS FACULTY OFFICE
UPS,APC,,OPERATIONAL,1,65W,8,18,BSIS FACULTY OFFICE
CSV;
$units = $service->validate($parseCsv($unitsCsv)['rows'], []);
check('the repeated rows become one valid appliance', $units['valid'] === 1 && $units['merged'] === 2 && $units['invalid'] === 0);
check('the appliance holds all three units', (int) ($units['rows'][0]['data']['quantity'] ?? 0) === 3);
check('the folded rows point back at the first row', ($units['rows'][1]['merged_into'] ?? 0) === ($units['rows'][0]['line'] ?? -1)
    && ($units['rows'][2]['merged_into'] ?? 0) === ($units['rows'][0]['line'] ?? -1));
$unitsSaved = $service->persist($units['rows'], '2026-01', 1, 'three-ups.csv');
check('only one appliance is stored for the three rows', $unitsSaved['inserted'] === 1 && $unitsSaved['errors'] === []);
$upsItem = $pdo->query("SELECT * FROM appliances WHERE name = 'APC'")->fetch();
check('the stored appliance counts three units', (int) ($upsItem['quantity'] ?? 0) === 3);
$upsMonth = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_name = 'APC'")->fetch();
check('the month total covers all three units', closeTo((float) ($upsMonth['total_kwh'] ?? 0), 28.08));

$sameSerial = $service->validate($parseCsv(<<<'CSV'
OFFICE EQUIPMENT TYPE,BRAND/MODEL,Serial Number,STATUS,QUANTITY,RATING (WATTS),OPERATION HOURS PER DAY,DAYS PER MONTH,ASSIGNED LOCATION
UPS,APC,SN-SAME,OPERATIONAL,1,65W,8,18,BSIS FACULTY OFFICE
UPS,APC,SN-SAME,OPERATIONAL,1,65W,8,18,BSIS FACULTY OFFICE
CSV)['rows'], []);
check('the same serial number is still a duplicate row', $sameSerial['valid'] === 1 && $sameSerial['merged'] === 0
    && str_contains(implode(' ', $sameSerial['rows'][1]['errors'] ?? []), 'listed twice'));

echo "\nOne file can be recorded for a range of months\n";
$rangeRows = $service->validate($parseCsv($sheet)['rows'], []);
$rangeSaved = $service->persist($rangeRows['rows'], ['2026-02', '2026-03'], 1, 'feb-mar.csv');
check('every appliance is recorded for both months', $rangeSaved['months'] === 6 && $rangeSaved['errors'] === []);
check('each month gets its own record', (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start = '2026-03-01'")->fetchColumn() === 3);
$marchLaptop = $pdo->query("SELECT * FROM consumption_snapshots WHERE appliance_name = 'ACER ASPIRE 3414-33' AND period_start = '2026-03-01'")->fetch();
check('the figures are the sheet figures for each month', closeTo((float) ($marchLaptop['total_kwh'] ?? 0), 6.48)
    && closeTo((float) ($marchLaptop['days_in_period'] ?? 0), 18.0));
$rangeAgain = $service->persist($rangeRows['rows'], ['2026-02', '2026-03'], 1, 'feb-mar.csv');
check('re-importing the range overwrites instead of adding records', $rangeAgain['months'] === 6
    && (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start IN ('2026-02-01', '2026-03-01')")->fetchColumn() === 6);

$badRange = $service->persist($rangeRows['rows'], ['2026-02', '2026-13'], 1, 'bad.csv');
check('an impossible month in the range writes nothing', $badRange['errors'] !== []
    && (int) $pdo->query("SELECT COUNT(*) FROM consumption_snapshots WHERE period_start IN ('2026-02-01', '2026-03-01')")->fetchColumn() === 6);

echo "\nA second import of the same month replaces the figures\n";
$again = $service->validate($parseCsv(str_replace('0.360,6.480', '0.360,6.480', $sheet))['rows'], []);
$before = (int) $pdo->query('SELECT COUNT(*) FROM consumption_snapshots')->fetchColumn();
$service->persist($again['rows'], '2026-01', 1, 'JANUARY-2026-HSHS-1.csv');
$after = (int) $pdo->query('SELECT COUNT(*) FROM consumption_snapshots')->fetchColumn();
check('no second record is added for the same month', $before === $after);

echo "\nAn unregistered location is queued for creation\n";
$unknownOffice = $service->validate($parseCsv(str_replace('BSIS FACULTY OFFICE', 'UNKNOWN OFFICE', $sheet))['rows'], []);
check('an unregistered location is accepted and marked for creation', $unknownOffice['valid'] === 3
    && $unknownOffice['invalid'] === 0
    && ($unknownOffice['rows'][0]['data']['_new_office'] ?? '') === 'UNKNOWN OFFICE');
check('the new office takes the campus the sheet is filed under',
    ($unknownOffice['rows'][0]['data']['_new_office_campus'] ?? '') === 'CHMSU_TALISAY(MAIN-CAMPUS)');

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
