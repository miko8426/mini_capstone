<?php

declare(strict_types=1);

/**
 * Effective-date pricing tests.
 *
 * A rate change takes effect on its own effective date. An estimate must price
 * the days before the change with the old rate and the days from the change
 * onward with the new one, instead of repricing the whole window with whatever
 * is in force at its end.
 *
 * Uses an in-memory SQLite database, like the other estimate suites.
 * Run: php tests/rate_effective_date_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\ElectricityRate;
use App\Models\UsagePause;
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
function segmentRow(array $result, int $index): array
{
    return $result['tariff_segments'][$index] ?? [];
}

/** @param array<string, mixed> $segment */
function segmentRate(array $segment): float
{
    return (float) ($segment['rate_per_kwh'] ?? 0.0);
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
    created_at TIMESTAMP NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE electricity_rates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    effective_date DATE NOT NULL,
    rate_per_kwh DECIMAL(10,4) NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1
);
CREATE TABLE usage_pauses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    started_at DATETIME NOT NULL,
    ended_at DATETIME NULL,
    started_by INTEGER NULL,
    ended_by INTEGER NULL,
    note TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL);

$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");

// One change inside November, on the 15th. The inactive 99 rate, the repeat
// 12.00 rate on the 25th and the December rate must never price a November day.
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES
    ('2026-01-01', 10.0000, 1),
    ('2026-11-10', 99.0000, 0),
    ('2026-11-15', 12.0000, 1),
    ('2026-11-25', 12.0000, 1),
    ('2026-12-01', 20.0000, 1)");

// 1000 W for 10 hours a day, so wattage / 100 is the daily kWh below.
$stmt = $pdo->prepare(
    'INSERT INTO appliances
        (office_id, name, wattage, quantity, daily_operating_hours, status, created_at)
     VALUES (1, ?, ?, ?, ?, ?, ?)'
);
$stmt->execute(['Server Rack', 1000, 1, 10, 'active', '2026-01-01 00:00:00']);

$service = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    new UsagePause($pdo)
);

echo "A closed month is priced day by day\n";
$asOf = '2026-12-05 09:00:00';
$november = $service->range([], '2026-11-01', '2026-11-30', $asOf);

// 14 days x 10 kWh at 10.00 = 1400, then 16 days x 10 kWh at 12.00 = 1920.
check('kWh is unchanged by how it is priced', closeTo($november['total_kwh'], 300.0));
check('the days before the change keep the old rate', closeTo($november['total_cost'], 3320.0, 0.01));
check(
    'the month is not repriced at the closing rate',
    !closeTo($november['total_cost'], 3600.0, 0.01)
);
check('the headline rate is the effective average', closeTo($november['rate_per_kwh'], 11.0667, 0.0001));

echo "\nThe window is split at every change\n";
check('the one rate change inside the window makes two segments', count($november['tariff_segments']) === 2);
check(
    'an effective date with unchanged values is not a price change',
    count($november['tariff_segments']) === 2
        && (segmentRow($november, 1)['to'] ?? '') === '2026-11-30'
);

$first = segmentRow($november, 0);
check(
    'the first segment runs from the window start to the day before the rate change',
    ($first['from'] ?? '') === '2026-11-01' && ($first['to'] ?? '') === '2026-11-14'
);
check('the first segment keeps the old rate', closeTo(segmentRate($first), 10.0));

$second = segmentRow($november, 1);
check(
    'the second segment starts on the rate effective date and runs to the window end',
    ($second['from'] ?? '') === '2026-11-15' && ($second['to'] ?? '') === '2026-11-30'
);
check('the second segment carries the new rate', closeTo(segmentRate($second), 12.0));

check(
    'the inactive rate never prices a day',
    array_filter($november['tariff_segments'], static fn (array $segment): bool => closeTo(segmentRate($segment), 99.0)) === []
);
check(
    'the appliance row reports its own effective rate',
    closeTo((float) ($november['appliances'][0]['rate_per_kwh'] ?? 0), 11.0667, 0.0001)
);
check(
    'the appliance row cost equals the segmented total',
    closeTo((float) ($november['appliances'][0]['total_cost'] ?? 0), 3320.0, 0.01)
);

echo "\nWindows that stop before, on, or at a change\n";
$october = $service->range([], '2026-10-01', '2026-10-31', $asOf);
check('a window before any change has a single segment', count($october['tariff_segments']) === 1);
check('a window before any change is priced at the old rate', closeTo($october['total_cost'], 3100.0, 0.01));

$before = $service->range([], '2026-11-01', '2026-11-14', $asOf);
check('a window ending the day before a change never sees it', closeTo($before['total_cost'], 1400.0, 0.01));

$through = $service->range([], '2026-11-01', '2026-11-15', $asOf);
check('a window ending on the change date has two segments', count($through['tariff_segments']) === 2);
check('the change date itself is priced at the new rate', closeTo($through['total_cost'], 1520.0, 0.01));

$fromChange = $service->range([], '2026-11-15', '2026-11-15', $asOf);
check('a window starting on the change date uses only the new rate', closeTo($fromChange['total_cost'], 120.0, 0.01));

echo "\nAn open month prices today at today's values\n";
$openAsOf = '2026-11-20 12:00:00';
$open = $service->range([], null, null, $openAsOf);
check('the open month ends today', $open['period_end'] === '2026-11-20');
check('the open month counts completed days plus half of today', closeTo($open['total_kwh'], 195.0));
check('the open month cost uses each day\'s rate', closeTo($open['total_cost'], 2060.0, 0.01));

$live = $service->live([], $openAsOf);
check('the ticker total matches the month-to-date range', closeTo((float) $live['kwh'], 195.0));
check(
    'the ticker charges new seconds at today\'s rate, not the month average',
    closeTo((float) $live['cost_per_second'], round((10 / 86400) * 12, 8), 1e-9)
);
echo "\nA later effective date waits for its own window\n";
$december = $service->range([], '2026-12-01', '2026-12-31', '2027-01-05 09:00:00');
check('December is priced at the December rate', closeTo($december['total_cost'], 6200.0, 0.01));
check('December uses the latest rate', closeTo(segmentRate(segmentRow($december, 0)), 20.0));

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
