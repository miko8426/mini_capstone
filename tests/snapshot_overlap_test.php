<?php

declare(strict_types=1);

/**
 * Snapshot overlap tests.
 *
 * The recorded side of the reporting window: a snapshot that reaches outside
 * the selected dates contributes only the days that overlap them. These tests
 * run the real WINDOW_SHARE expression from App\Models\ConsumptionSnapshot
 * against in-memory SQLite, with LEAST/GREATEST/DATEDIFF registered as user
 * functions so the MySQL predicate executes unchanged.
 *
 * Run: php tests/snapshot_overlap_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\ConsumptionSnapshot;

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

// MySQL date helpers the overlap predicate relies on, for SQLite.
$pdo->sqliteCreateFunction('LEAST', static fn (...$values) => min($values), -1);
$pdo->sqliteCreateFunction('GREATEST', static fn (...$values) => max($values), -1);
$pdo->sqliteCreateFunction('DATEDIFF', static function ($a, $b): ?float {
    if ($a === null || $b === null) {
        return null;
    }
    $from = new DateTimeImmutable(substr((string) $b, 0, 10));
    $to = new DateTimeImmutable(substr((string) $a, 0, 10));
    $days = $from->diff($to)->days * ($to < $from ? -1 : 1);

    // MySQL divides decimals, while SQLite divides two integers as integers.
    // Returning a real keeps "overlap days / period days" a fraction here too.
    return $days * 1.0;
}, 2);

$pdo->exec(<<<'SQL'
CREATE TABLE consumption_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appliance_id INTEGER NULL,
    campus_id INTEGER NULL,
    office_id INTEGER NULL,
    recorded_by INTEGER NULL,
    period_type TEXT NOT NULL DEFAULT 'monthly',
    period_start TEXT NOT NULL,
    period_end TEXT NOT NULL,
    appliance_name TEXT NOT NULL,
    category_name TEXT NOT NULL,
    campus_name TEXT NOT NULL,
    office_name TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    wattage DECIMAL(10,2) NOT NULL,
    daily_operating_hours DECIMAL(5,2) NOT NULL,
    days_in_period INTEGER NOT NULL,
    total_kwh DECIMAL(14,4) NOT NULL,
    rate_per_kwh DECIMAL(10,4) NOT NULL,
    electricity_cost DECIMAL(14,2) NOT NULL,
    emission_factor DECIMAL(10,6) NOT NULL,
    co2_kg DECIMAL(14,4) NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
SQL);

$snapshots = new ConsumptionSnapshot($pdo);

/** @param array<string, mixed> $data */
$addSnapshot = static function (array $data) use ($snapshots): int {
    return $snapshots->create(array_merge([
        'campus_id' => 1,
        'office_id' => 1,
        'recorded_by' => null,
        'period_type' => 'monthly',
        'category_name' => 'Equipment',
        'campus_name' => 'Main Campus',
        'office_name' => 'EE Lab',
        'quantity' => 1,
        'wattage' => 1000,
        'daily_operating_hours' => 10,
        'rate_per_kwh' => 10,
        'emission_factor' => 0.5,
    ], $data));
};

// A whole October, a single day in November, and a week straddling the boundary.
$october = $addSnapshot([
    'appliance_name' => 'October Ledger',
    'period_start' => '2026-10-01',
    'period_end' => '2026-10-31',
    'days_in_period' => 31,
    'total_kwh' => 310,
    'electricity_cost' => 3100,
    'co2_kg' => 155,
]);
$addSnapshot([
    'appliance_name' => 'Single Day',
    'period_type' => 'daily',
    'period_start' => '2026-11-05',
    'period_end' => '2026-11-05',
    'days_in_period' => 1,
    'total_kwh' => 10,
    'electricity_cost' => 100,
    'co2_kg' => 5,
]);
$addSnapshot([
    'appliance_name' => 'Boundary Week',
    'period_type' => 'weekly',
    'period_start' => '2026-10-29',
    'period_end' => '2026-11-04',
    'days_in_period' => 7,
    'total_kwh' => 70,
    'electricity_cost' => 700,
    'co2_kg' => 35,
]);

echo "Snapshots that overlap the window\n";
$all = $snapshots->totals();
check('no dates counts everything in full', $all['records'] === 3 && closeTo($all['total_kwh'], 390.0));
check('cost and emissions stay proportional', closeTo($all['total_cost'], 3900.0, 0.01) && closeTo($all['total_co2'], 195.0));

$octoberTotals = $snapshots->totals(['date_from' => '2026-10-01', 'date_to' => '2026-10-31']);
check('a month window takes the whole month and the overlapping week', $octoberTotals['records'] === 2);
check('October totals include the 3 days of the boundary week', closeTo($octoberTotals['total_kwh'], 340.0));

$halfOctober = $snapshots->totals(['date_from' => '2026-10-16', 'date_to' => '2026-10-31']);
check('half a month counts half its kWh', closeTo($halfOctober['total_kwh'], 190.0));
check('the boundary week contributes 3 of its 7 days', closeTo($halfOctober['total_co2'], 95.0));

$oneDay = $snapshots->totals(['date_from' => '2026-10-01', 'date_to' => '2026-10-01']);
check('one day of a monthly snapshot is 1/31 of it', closeTo($oneDay['total_kwh'], 10.0));

$novemberTotals = $snapshots->totals(['date_from' => '2026-11-01', 'date_to' => '2026-11-30']);
check('November excludes October and takes 4 days of the week', closeTo($novemberTotals['total_kwh'], 50.0));

echo "\nAdjacent and outside windows\n";
$adjacent = $snapshots->totals(['date_from' => '2026-11-06', 'date_to' => '2026-11-30']);
check('a window starting the day after a snapshot excludes it', $adjacent['records'] === 0 && closeTo($adjacent['total_kwh'], 0.0));
$before = $snapshots->totals(['date_from' => '2026-09-01', 'date_to' => '2026-09-30']);
check('a window before all records is empty', $before['records'] === 0);

echo "\nOpen-ended windows\n";
$fromOnly = $snapshots->totals(['date_from' => '2026-10-30']);
check('date_from alone leaves the end open', $fromOnly['records'] === 3 && closeTo($fromOnly['total_kwh'], 90.0));
check('the monthly snapshot contributes its last 2 days', closeTo($fromOnly['total_cost'], 900.0, 0.01));

$toOnly = $snapshots->totals(['date_to' => '2026-10-02']);
check('date_to alone leaves the start open', $toOnly['records'] === 1 && closeTo($toOnly['total_kwh'], 20.0));

echo "\nTotals are additive across adjacent windows\n";
$firstHalf = $snapshots->totals(['date_from' => '2026-10-01', 'date_to' => '2026-10-15']);
$secondHalf = $snapshots->totals(['date_from' => '2026-10-16', 'date_to' => '2026-10-31']);
check(
    'two halves add up to the whole month',
    closeTo($firstHalf['total_kwh'] + $secondHalf['total_kwh'], $octoberTotals['total_kwh'])
);
check(
    'no day is counted twice',
    closeTo($firstHalf['total_cost'] + $secondHalf['total_cost'], $octoberTotals['total_cost'], 0.01)
);

$wideWindow = $snapshots->totals(['date_from' => '2026-01-01', 'date_to' => '2026-12-31']);
check('a window covering every snapshot counts it once', closeTo($wideWindow['total_kwh'], 390.0));

echo "\nRow-level share\n";
$rows = $snapshots->all(['date_from' => '2026-10-16', 'date_to' => '2026-10-31']);
$byName = [];
foreach ($rows as $row) {
    $byName[$row['appliance_name']] = $row;
}
check('only overlapping snapshots are listed', count($rows) === 2);
check(
    'a partly covered row reports its share of the window',
    closeTo((float) ($byName['October Ledger']['window_share'] ?? 0), 16 / 31, 1e-6)
);
check(
    'the row kWh is scaled to that share',
    closeTo((float) ($byName['October Ledger']['window_kwh'] ?? 0), 160.0)
    && closeTo((float) ($byName['October Ledger']['window_cost'] ?? 0), 1600.0, 0.01)
    && closeTo((float) ($byName['October Ledger']['window_co2'] ?? 0), 80.0)
);
check(
    'the visible period still names the stored period',
    ($byName['October Ledger']['period_start'] ?? '') === '2026-10-01'
    && ($byName['October Ledger']['period_end'] ?? '') === '2026-10-31'
    && (int) ($byName['October Ledger']['id'] ?? 0) === $october
);

$wholeRows = $snapshots->all();
$wholeShare = array_map(static fn (array $row): float => (float) $row['window_share'], $wholeRows);
check('an unfiltered listing counts every snapshot whole', $wholeShare === [1.0, 1.0, 1.0]);
check(
    'unfiltered rows keep their stored totals',
    closeTo((float) $wholeRows[0]['window_kwh'], (float) $wholeRows[0]['total_kwh'])
);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
