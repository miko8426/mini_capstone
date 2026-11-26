<?php

declare(strict_types=1);

/**
 * Effective-date pricing tests.
 *
 * A rate or emission-factor change takes effect on its own effective date. An
 * estimate must price the days before the change with the old values and the
 * days from the change onward with the new ones, instead of repricing the whole
 * window with whatever is in force at its end.
 *
 * Uses an in-memory SQLite database, like the other estimate suites.
 * Run: php tests/rate_effective_date_test.php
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
function segmentRow(array $result, int $index): array
{
    return $result['tariff_segments'][$index] ?? [];
}

/** @param array<string, mixed> $segment */
function segmentRate(array $segment): float
{
    return (float) ($segment['rate_per_kwh'] ?? 0.0);
}

/** @param array<string, mixed> $segment */
function segmentFactor(array $segment): float
{
    return (float) ($segment['emission_factor'] ?? 0.0);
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

// One change inside November: rate on the 15th, factor on the 20th. The
// inactive 99 rate and the December rate must never price a November day.
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES
    ('2026-01-01', 10.0000, 1),
    ('2026-11-10', 99.0000, 0),
    ('2026-11-15', 12.0000, 1),
    ('2026-11-25', 12.0000, 1),
    ('2026-12-01', 20.0000, 1)");
$pdo->exec("INSERT INTO emission_factors (effective_date, kg_co2_per_kwh, is_active) VALUES
    ('2026-01-01', 0.500000, 1),
    ('2026-11-20', 0.600000, 1)");

// 1000 W for 10 hours a day, so wattage / 100 is the daily kWh below.
$stmt = $pdo->prepare(
    'INSERT INTO appliances
        (category_id, office_id, name, wattage, quantity, daily_operating_hours, status, created_at)
     VALUES (1, 1, ?, ?, ?, ?, ?, ?)'
);
$stmt->execute(['Server Rack', 1000, 1, 10, 'active', '2026-01-01 00:00:00']);

$service = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    new EmissionFactor($pdo)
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
// 19 days at 0.50 (95) + 11 days at 0.60 (66).
check('the factor change applies only from its own day', closeTo($november['total_co2'], 161.0, 0.01));
check('the headline rate is the effective average', closeTo($november['rate_per_kwh'], 11.0667, 0.0001));
check('the headline factor is the effective average', closeTo($november['emission_factor'], 0.536667, 0.000001));

echo "\nThe window is split at every change\n";
check('two changes inside the window make three segments', count($november['tariff_segments']) === 3);
check(
    'an effective date with unchanged values is not a price change',
    count($november['tariff_segments']) === 3
        && (segmentRow($november, 2)['to'] ?? '') === '2026-11-30'
);

$first = segmentRow($november, 0);
check(
    'the first segment runs from the window start to the day before the rate change',
    ($first['from'] ?? '') === '2026-11-01' && ($first['to'] ?? '') === '2026-11-14'
);
check(
    'the first segment keeps the old rate and factor',
    closeTo(segmentRate($first), 10.0) && closeTo(segmentFactor($first), 0.5)
);

$second = segmentRow($november, 1);
check(
    'the second segment starts on the rate effective date',
    ($second['from'] ?? '') === '2026-11-15' && ($second['to'] ?? '') === '2026-11-19'
);
check(
    'the second segment carries the new rate but the old factor',
    closeTo(segmentRate($second), 12.0) && closeTo(segmentFactor($second), 0.5)
);

$third = segmentRow($november, 2);
check(
    'the third segment starts on the factor effective date',
    ($third['from'] ?? '') === '2026-11-20' && ($third['to'] ?? '') === '2026-11-30'
);
check(
    'the third segment carries both new values',
    closeTo(segmentRate($third), 12.0) && closeTo(segmentFactor($third), 0.6)
);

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

$factorOnly = $service->range([], '2026-11-19', '2026-11-21', $asOf);
check('a factor-only change still splits the window', count($factorOnly['tariff_segments']) === 2);
check('the factor split prices cost at one rate and carbon at two', closeTo($factorOnly['total_cost'], 360.0, 0.01)
    && closeTo($factorOnly['total_co2'], 17.0, 0.01));

echo "\nAn open month prices today at today's values\n";
$openAsOf = '2026-11-20 12:00:00';
$open = $service->range([], null, null, $openAsOf);
check('the open month ends today', $open['period_end'] === '2026-11-20');
check('the open month counts completed days plus half of today', closeTo($open['total_kwh'], 195.0));
check('the open month cost uses each day\'s rate', closeTo($open['total_cost'], 2060.0, 0.01));
check('the open month carbon uses each day\'s factor', closeTo($open['total_co2'], 98.0, 0.01));

$live = $service->live([], $openAsOf);
check('the ticker total matches the month-to-date range', closeTo((float) $live['kwh'], 195.0));
check('the ticker carbon matches the range', closeTo((float) $live['co2'], 98.0, 0.01));
check(
    'the ticker charges new seconds at today\'s rate, not the month average',
    closeTo((float) $live['cost_per_second'], round((10 / 86400) * 12, 8), 1e-9)
);
check(
    'the ticker charges new seconds at today\'s factor',
    closeTo((float) $live['co2_per_second'], round((10 / 86400) * 0.6, 8), 1e-9)
);

echo "\nA later effective date waits for its own window\n";
$december = $service->range([], '2026-12-01', '2026-12-31', '2027-01-05 09:00:00');
check('December is priced at the December rate', closeTo($december['total_cost'], 6200.0, 0.01));
check(
    'December uses the latest rate and factor',
    closeTo(segmentRate(segmentRow($december, 0)), 20.0) && closeTo(segmentFactor(segmentRow($december, 0)), 0.6)
);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
