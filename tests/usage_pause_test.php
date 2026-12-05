<?php

declare(strict_types=1);

/**
 * Brownout pause tests.
 *
 * Covers the global pause switch: opening and closing a pause, the single open
 * pause rule, the interval clipping used by the estimates, how paused time is
 * removed from the live month-to-date projection and its per-second tick, and
 * how a closed month records the fractional days a pause removed.
 *
 * Uses an in-memory SQLite database. Run: php tests/usage_pause_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\ConsumptionSnapshot;
use App\Models\ElectricityRate;
use App\Models\UsagePause;
use App\Services\ApplianceEstimateService;
use App\Services\MonthCloseService;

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
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    first_name TEXT NULL,
    last_name TEXT NULL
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
CREATE TABLE consumption_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appliance_id INTEGER NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL
);
SQL);

$pdo->exec("INSERT INTO users (id, first_name, last_name) VALUES (1, 'Admin', 'User')");
$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC')");
$pdo->exec("INSERT INTO offices (id, campus_id, room_number, name) VALUES (1, 1, 'SH-101', 'EE Lab')");
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");
$pdo->exec(
    "INSERT INTO appliances
        (office_id, name, wattage, quantity, daily_operating_hours, status, created_at)
     VALUES (1, 'Server Rack', 1000, 1, 10, 'active', '2026-01-01 00:00:00')"
);

$pauses = new UsagePause($pdo);

echo "Opening and closing a pause\n";
$id = $pauses->start(1, 'Brownout', '2026-11-02 10:00:00');
check('starting a pause returns its id', is_int($id) && $id > 0);
$active = $pauses->active();
check('the open pause is active', $active !== null && (string) $active['started_at'] === '2026-11-02 10:00:00');
check('a second pause is refused while one is open', $pauses->start(1, 'Brownout', '2026-11-02 10:30:00') === null);
check('inside the interval usage is paused', $pauses->isPausedAt('2026-11-02 10:00:01'));
check('before the interval usage is live', !$pauses->isPausedAt('2026-11-02 09:59:59'));
check('closing the pause succeeds', $pauses->stop(1, '2026-11-02 12:00:00'));
check('nothing is active after resuming', $pauses->active() === null);
check('exactly at resume usage is live again', !$pauses->isPausedAt('2026-11-02 12:00:00'));
check('closing again reports nothing to do', !$pauses->stop(1, '2026-11-02 12:30:00'));
check('duration reads as two hours', UsagePause::duration('2026-11-02 10:00:00', '2026-11-02 12:00:00') === '2 h');
check('a moment is formatted for the banner', str_contains(UsagePause::formatMoment('2026-11-02 10:00:00'), 'Nov 2, 2026'));

echo "\nIntervals are clipped to the window they are asked about\n";
$clipped = $pauses->intervals('2026-11-02 09:00:00', '2026-11-02 11:00:00');
check('only the overlap is returned', count($clipped) === 1);
check('the overlap is exactly one hour', closeTo((float) ($clipped[0]['end'] - $clipped[0]['start']), 3600.0));
check('a window before the pause has no interval', $pauses->intervals('2026-11-01 00:00:00', '2026-11-01 23:59:59') === []);

echo "\nThe month-to-date estimate excludes paused time\n";
$estimates = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    $pauses
);

// 10 kWh/day, three days of which the last is half elapsed at noon.
$asOf = '2026-11-03 12:00:00';
$baseline = $estimates->range([], '2026-11-05', '2026-11-07', '2026-11-07 12:00:00');
check('no pause: three days count in full', closeTo((float) $baseline['total_kwh'], 25.0));
check('no pause: no paused days are reported', closeTo((float) $baseline['paused_days'], 0.0));

$after = $estimates->range([], '2026-11-01', '2026-11-03', $asOf);
check('a two-hour pause removes an eighth of a day', closeTo((float) $after['paused_days'], 0.0833));
check('the paused time is 0.83 kWh', closeTo((float) $after['total_kwh'], 24.1667));
check('cost drops with the kWh', closeTo((float) $after['total_cost'], 241.67, 0.01));

echo "\nWhile a pause is open nothing ticks\n";
// A brownout that started at midnight today and has not been resumed.
$openId = $pauses->start(1, 'Brownout', '2026-11-03 00:00:00');
check('the new pause opens', $openId !== null);
$live = $estimates->live([], $asOf);
check('the live estimate says it is paused', ($live['paused'] ?? false) === true);
check('the per-second kWh tick is zero', closeTo((float) $live['kwh_per_second'], 0.0));
check('the per-second cost tick is zero', closeTo((float) $live['cost_per_second'], 0.0));
check('today has added nothing while paused', closeTo((float) $live['kwh'], 19.1667));
check('the open pause adds its half day to the earlier pause', closeTo((float) ($live['paused_days'] ?? 0.0), 0.5833));

$pauses->stop(1, '2026-11-03 12:00:00');
$resumed = $estimates->live([], $asOf);
check('after resuming the live estimate ticks again', ($resumed['paused'] ?? true) === false);
check('the tick is back at the install rate', closeTo((float) $resumed['kwh_per_second'], round(10 / 86400, 8), 1e-9));
check('resuming does not add the paused time back', closeTo((float) $resumed['kwh'], 19.1667));

echo "\nA pause inside one day never removes more than that day\n";
$pdo->exec("INSERT INTO usage_pauses (started_at, ended_at, note) VALUES ('2026-11-04 00:00:00', '2026-11-05 00:00:00', 'all day')");
$wholeDay = $estimates->range([], '2026-11-04', '2026-11-04', '2026-11-05 09:00:00');
check('a full day of pause counts as one day, not more', closeTo((float) $wholeDay['paused_days'], 1.0));
check('the whole day is removed from the estimate', closeTo((float) $wholeDay['total_kwh'], 0.0));

echo "\nA closed month records the fractional paused days\n";
$pdo->exec("INSERT INTO usage_pauses (started_at, ended_at, note) VALUES ('2026-10-10 10:00:00', '2026-10-10 15:00:00', 'brownout')");
$close = new MonthCloseService(
    new ConsumptionSnapshot($pdo),
    new Appliance($pdo),
    new ElectricityRate($pdo),
    $estimates
);
$october = $close->close('2026-10', true);
$row = $october['rows'][0] ?? [];
check('the dry run closes without errors', $october['errors'] === []);
check('the month counts its paused days as a fraction', closeTo((float) ($row['days'] ?? 0), 30.79, 0.001));
check('five paused hours are removed from the kWh', closeTo((float) ($row['total_kwh'] ?? 0), 307.9167, 0.001));
check('the cost follows the reduced kWh', closeTo((float) ($row['cost'] ?? 0), 3079.17, 0.01));

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
