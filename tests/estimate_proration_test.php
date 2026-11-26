<?php

declare(strict_types=1);

/**
 * Estimate proration tests.
 *
 * Covers the arithmetic behind the month-to-date Dashboard figure: how many
 * days an appliance accrues inside a window, where its accrual starts and
 * stops, how the open month is clamped to today, and how a day that is still
 * running (including a 25-hour DST day) is capped at one day.
 *
 * Uses an in-memory SQLite database so the projection can be checked without a
 * running MySQL server. Run: php tests/estimate_proration_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\ElectricityRate;
use App\Models\EmissionFactor;
use App\Services\ApplianceEstimateService;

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

/** @param array<string, mixed> $result */
function applianceRow(array $result, string $name): ?array
{
    foreach ($result['appliances'] as $row) {
        if ($row['name'] === $name) {
            return $row;
        }
    }

    return null;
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
CREATE TABLE appliance_categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE appliances (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    category_id INTEGER NOT NULL,
    office_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    brand_model TEXT NULL,
    voltage DECIMAL(8,2) NOT NULL DEFAULT 220,
    wattage DECIMAL(10,2) NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    daily_operating_hours DECIMAL(5,2) NOT NULL DEFAULT 0,
    usage_frequency TEXT NOT NULL DEFAULT 'daily',
    status TEXT DEFAULT 'active',
    archived_at TIMESTAMP NULL,
    status_changed_on DATE NULL,
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE electricity_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    effective_date DATE NOT NULL,
    rate_per_kwh DECIMAL(10,4) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE emission_factors (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    effective_date DATE NOT NULL,
    kg_co2_per_kwh DECIMAL(10,6) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
SQL);

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");
$pdo->exec("INSERT INTO appliance_categories (id, name) VALUES (1, 'Equipment')");
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");
$pdo->exec("INSERT INTO emission_factors (effective_date, kg_co2_per_kwh, is_active) VALUES ('2026-01-01', 0.500000, 1)");

/**
 * Every fixture appliance runs on 10 hours and one unit, so wattage / 100
 * gives the daily kWh the assertions below are written against.
 *
 * @param array<string, mixed> $overrides
 */
$addAppliance = static function (string $name, int $wattage, array $overrides = []) use ($pdo): void {
    $data = array_merge([
        'name' => $name,
        'wattage' => $wattage,
        'quantity' => 1,
        'daily_operating_hours' => 10,
        'status' => 'active',
        'archived_at' => null,
        'status_changed_on' => null,
        'created_at' => '2026-01-01 00:00:00',
    ], $overrides);

    $stmt = $pdo->prepare(
        'INSERT INTO appliances
            (category_id, office_id, name, wattage, quantity, daily_operating_hours,
             status, archived_at, status_changed_on, created_at)
         VALUES (1, 1, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $data['name'],
        $data['wattage'],
        $data['quantity'],
        $data['daily_operating_hours'],
        $data['status'],
        $data['archived_at'],
        $data['status_changed_on'],
        $data['created_at'],
    ]);
};

$addAppliance('Split AC', 1000, ['created_at' => '2026-01-05 08:00:00']);           // 10 kWh/day
$addAppliance('New Lamp', 100, ['created_at' => '2026-11-26 09:00:00']);            //  1 kWh/day, added today
$addAppliance('Retired PC', 500, [                                                  //  5 kWh/day
    'created_at' => '2026-01-01 00:00:00',
    'status' => 'decommissioned',
    'status_changed_on' => '2026-11-10',
]);
$addAppliance('Undated Fan', 200, ['created_at' => null]);                           // cannot be placed
$addAppliance('Archived Dispenser', 200, ['archived_at' => '2026-10-20 10:00:00']);  // retired in October

$service = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    new EmissionFactor($pdo)
);

echo "Open month is clamped to today\n";
$asOf = '2026-11-26 12:00:00';
$november = $service->range([], null, null, $asOf);
check('window starts on the 1st when no dates are given', $november['period_start'] === '2026-11-01');
check('window ends today, not the end of the month', $november['period_end'] === '2026-11-26');
check('completed days count whole, today counts half at noon', closeTo($november['total_kwh'], 305.5));
check('cost uses the rate in force', closeTo($november['total_cost'], 3055.0, 0.01));
check('emissions use the factor in force', closeTo($november['total_co2'], 152.75));
check('three appliances are projected', count($november['appliances']) === 3);

$splitAc = applianceRow($november, 'Split AC') ?? [];
check('25 whole days plus half of today', closeTo((float) ($splitAc['total_kwh'] ?? 0), 255.0));
check('accrual runs from the start of the month', ($splitAc['active_from'] ?? '') === '2026-11-01');
check('accrual runs to today', ($splitAc['active_to'] ?? '') === '2026-11-26');

$retired = applianceRow($november, 'Retired PC') ?? [];
check('retired appliance stops on its retirement day', ($retired['active_to'] ?? '') === '2026-11-10');
check('retirement day itself is included', closeTo((float) ($retired['total_kwh'] ?? 0), 50.0));

echo "\nAppliance added today\n";
$newLamp = applianceRow($november, 'New Lamp') ?? [];
check('accrual starts today, not on the 1st', ($newLamp['active_from'] ?? '') === '2026-11-26');
check('only the elapsed part of today counts', closeTo((float) ($newLamp['total_kwh'] ?? 0), 0.5));
check('an appliance added in the future is not in the window', applianceRow($november, 'Archived Dispenser') === null);

echo "\nUnknown dates are reported, never guessed\n";
check('appliance without a creation date is skipped', count($november['skipped']) === 1);
check('the skip names the appliance', ($november['skipped'][0]['name'] ?? '') === 'Undated Fan');
check(
    'the skip gives a reason',
    str_contains((string) ($november['skipped'][0]['reason'] ?? ''), 'creation date')
);

echo "\nMonth boundary and closed periods\n";
$october = $service->range([], '2026-10-01', '2026-10-31', $asOf);
check('a closed month is not clamped to today', $october['period_end'] === '2026-10-31');
check('October total counts whole days only', closeTo($october['total_kwh'], 505.0));
check('archived appliance counts up to its archive day', closeTo((float) (applianceRow($october, 'Archived Dispenser')['total_kwh'] ?? 0), 40.0));

$boundary = $service->range([], '2026-10-31', '2026-11-01', $asOf);
check('a window across the month boundary counts both days', closeTo($boundary['total_kwh'], 30.0));
check('the archived appliance is outside that window', applianceRow($boundary, 'Archived Dispenser') === null);

echo "\nA DST day never counts as more than one day\n";
$newYork = new DateTimeZone('America/New_York');
$dstNow = new DateTimeImmutable('2026-11-01 23:30:00', $newYork);
$elapsedHours = ($dstNow->getTimestamp() - $dstNow->setTime(0, 0)->getTimestamp()) / 3600;
check('the fall-back day really is 25 hours long', closeTo($elapsedHours, 24.5, 0.01));

$fallBack = $service->range([], '2026-11-01', '2026-11-01', '2026-11-01 23:30:00 America/New_York');
check(
    '25 elapsed hours still count as one day (capped at 1.0)',
    closeTo($fallBack['total_kwh'], 15.0)
);

echo "\nAccrual window per appliance\n";
check(
    'added today: one day, today',
    $service->accrual(['created_at' => '2026-11-26 09:00:00', 'status' => 'active'], '2026-11-01', '2026-11-26')
        === ['from' => '2026-11-26', 'to' => '2026-11-26', 'reason' => null]
);
check(
    'resumed mid-month: restarts on the return day, no backfill',
    $service->accrual(
        ['created_at' => '2026-01-01 00:00:00', 'status' => 'active', 'status_changed_on' => '2026-11-20'],
        '2026-11-01',
        '2026-11-30'
    )['from'] === '2026-11-20'
);
check(
    'resumed before the window: starts with the window',
    $service->accrual(
        ['created_at' => '2026-01-01 00:00:00', 'status' => 'active', 'status_changed_on' => '2025-01-01'],
        '2026-11-01',
        '2026-11-30'
    )['from'] === '2026-11-01'
);
check(
    'the earlier of archive and status-change date ends accrual',
    $service->accrual(
        ['created_at' => '2026-01-01 00:00:00', 'status' => 'decommissioned', 'archived_at' => '2026-11-05', 'status_changed_on' => '2026-11-10'],
        '2026-11-01',
        '2026-11-30'
    )['to'] === '2026-11-05'
);
check(
    'retired without any date is skipped with a reason',
    str_contains(
        (string) ($service->accrual(['created_at' => '2026-01-01', 'status' => 'decommissioned'], '2026-11-01', '2026-11-30')['reason'] ?? ''),
        'no retirement date'
    )
);
check(
    'created after the window falls outside it',
    $service->accrual(['created_at' => '2026-12-05', 'status' => 'active'], '2026-11-01', '2026-11-30')
        === ['from' => null, 'to' => null, 'reason' => null]
);

echo "\nDay arithmetic\n";
$accruedDays = new ReflectionMethod(ApplianceEstimateService::class, 'accruedDays');
$days = static fn (string $from, string $to, float $fraction): float => (float) $accruedDays->invoke(
    $service,
    new DateTimeImmutable($from),
    new DateTimeImmutable($to),
    $fraction
);
check('a single whole day', closeTo($days('2026-11-01', '2026-11-01', 1.0), 1.0));
check('a single day up to noon', closeTo($days('2026-11-01', '2026-11-01', 0.5), 0.5));
check('a single day not started yet', closeTo($days('2026-11-01', '2026-11-01', 0.0), 0.0));
check('a closed month of 31 days', closeTo($days('2026-10-01', '2026-10-31', 1.0), 31.0));
check('February 2026 is 28 days', closeTo($days('2026-02-01', '2026-02-28', 1.0), 28.0));
check('month boundary counts both days', closeTo($days('2026-10-31', '2026-11-01', 1.0), 2.0));
check('a partial final day is added, not rounded', closeTo($days('2026-04-01', '2026-04-30', 0.5), 29.5));
check('an inverted window counts nothing', closeTo($days('2026-11-03', '2026-11-02', 1.0), 0.0));
check(
    'the spring-forward day is counted by the calendar, not by hours',
    closeTo($days('2026-03-08', '2026-03-09', 1.0), 2.0)
);

echo "\nLive ticker\n";
$live = $service->live([], $asOf);
check('live total matches the month-to-date range', closeTo((float) $live['kwh'], 305.5));
check(
    'per-second rate covers only appliances active today',
    closeTo((float) $live['kwh_per_second'], round(11 / 86400, 8), 1e-9)
);
check('cost and carbon rates follow the same daily figure', closeTo((float) $live['cost_per_second'], round((11 / 86400) * 10, 8), 1e-9)
    && closeTo((float) $live['co2_per_second'], round((11 / 86400) * 0.5, 8), 1e-9));
check('server time is epoch milliseconds', (int) $live['server_time'] === (int) ((new DateTimeImmutable($asOf))->getTimestamp() * 1000));
check('skipped appliances reach the page', count($live['skipped']) === 1);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
