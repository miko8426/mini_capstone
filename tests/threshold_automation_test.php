<?php

declare(strict_types=1);

/**
 * Automatic threshold tests.
 *
 * A threshold can be generated from the appliance inventory instead of being
 * typed by hand. These tests cover the baseline arithmetic (units, wattage,
 * daily hours, days in the month), what is excluded, the tolerance, the sync
 * that creates and refreshes automatic thresholds, that manual thresholds are
 * never overwritten, and that alert evaluation uses the generated limit.
 *
 * Uses an in-memory SQLite database so the behaviour can be checked without a
 * running MySQL server. Run: php tests/threshold_automation_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\ConsumptionSnapshot;
use App\Models\ElectricityRate;
use App\Models\Notification;
use App\Models\Threshold;
use App\Models\UsagePause;
use App\Services\ApplianceEstimateService;
use App\Services\NotificationService;
use App\Services\ThresholdAutomationService;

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

// Threshold::scopeName() builds its office label with MySQL's CONCAT().
$pdo->sqliteCreateFunction('CONCAT', static fn (...$parts): string => implode('', array_map('strval', $parts)), -1);

$pdo->exec(<<<'SQL'
CREATE TABLE roles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL
);
CREATE TABLE users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    role_id INTEGER NOT NULL,
    first_name TEXT NOT NULL,
    last_name TEXT NOT NULL,
    email TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    deleted_at TIMESTAMP NULL,
    campus_id INTEGER NULL,
    office_id INTEGER NULL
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
    name TEXT NOT NULL
);
CREATE TABLE appliances (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    office_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    wattage DECIMAL(10,2) NOT NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    daily_operating_hours DECIMAL(5,2) NOT NULL DEFAULT 0,
    days_per_month DECIMAL(4,2) NULL DEFAULT NULL,
    status TEXT DEFAULT 'active',
    archived_at TIMESTAMP NULL,
    created_at TIMESTAMP NULL
);
CREATE TABLE consumption_thresholds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scope_type TEXT NOT NULL,
    scope_id INTEGER NOT NULL,
    mode TEXT NOT NULL DEFAULT 'manual',
    monthly_kwh_limit DECIMAL(12,2) NOT NULL,
    alert_percentage DECIMAL(5,2) DEFAULT 80.00,
    tolerance_percentage DECIMAL(5,2) NOT NULL DEFAULT 10.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE consumption_snapshots (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    appliance_id INTEGER NULL,
    campus_id INTEGER NULL,
    office_id INTEGER NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    total_kwh DECIMAL(14,4) NOT NULL
);
CREATE TABLE notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    threshold_id INTEGER NULL,
    period_key TEXT NULL,
    title TEXT NOT NULL,
    message TEXT NOT NULL,
    type TEXT DEFAULT 'info',
    is_read INTEGER DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
CREATE UNIQUE INDEX uk_notification_dedupe ON notifications (user_id, threshold_id, period_key);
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

$pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'Admin'), (2, 'Campus Director'), (3, 'Staff')");
$pdo->exec("INSERT INTO users (id, role_id, first_name, last_name, email, status) VALUES (1, 1, 'Ada', 'Admin', 'admin@example.test', 'active')");
$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC'), (2, 'North Campus', 'NC')");
$pdo->exec(<<<'SQL'
INSERT INTO offices (id, campus_id, room_number, name) VALUES
    (1, 1, 'SH-101', 'EE Lab'),
    (2, 1, 'AD-201', 'Admin'),
    (3, 2, 'LB-101', 'Library')
SQL);

$addAppliance = static function (
    string $name,
    int $officeId,
    int $quantity,
    float $wattage,
    float $hours,
    string $status = 'active',
    ?string $archivedAt = null
) use ($pdo): void {
    $stmt = $pdo->prepare(
        'INSERT INTO appliances (office_id, name, wattage, quantity, daily_operating_hours, status, archived_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$officeId, $name, $wattage, $quantity, $hours, $status, $archivedAt]);
};

$addAppliance('Lab AC', 1, 2, 1000, 8);                          // 16 kWh/day
$addAppliance('Lab Fan', 1, 1, 100, 10);                         //  1 kWh/day
$addAppliance('Admin PC', 2, 3, 200, 10);                        //  6 kWh/day
$addAppliance('Library Lamp', 3, 1, 20, 0);                      //  0 kWh/day
$addAppliance('Old AC', 1, 1, 2000, 24, 'active', '2026-01-01'); // archived
$addAppliance('Dead Fan', 1, 5, 100, 10, 'decommissioned');      // not active

$thresholds = new Threshold($pdo);
$automation = new ThresholdAutomationService($pdo, $thresholds);

echo "Baseline from the inventory\n";
$campus = $automation->baseline('campus', 1, '2028-02');
check('campus baseline counts only active, unarchived appliances', $campus['records'] === 3 && $campus['units'] === 6);
check('daily kWh is quantity x watts x hours', closeTo($campus['daily_kwh'], 23.0));
check('February 2028 has 29 days', $campus['days'] === 29);
check('baseline is daily kWh x days', closeTo($campus['baseline_kwh'], 667.0));
check('a February with 28 days is shorter', closeTo($automation->baseline('campus', 1, '2026-02')['baseline_kwh'], 644.0));

$office = $automation->baseline('office', 1, '2026-02');
check('an office baseline only counts its own appliances', closeTo($office['daily_kwh'], 17.0)
    && closeTo($office['baseline_kwh'], 476.0));
check('an appliance scope uses that appliance only', closeTo($automation->baseline('appliance', 3, '2026-02')['daily_kwh'], 6.0));

echo "\nTolerance and limits\n";
check('the limit adds the tolerance to the baseline', closeTo((float) $automation->limitFor('campus', 1, '2026-02', 10.0), 708.4, 0.01));
check('zero tolerance keeps the baseline', closeTo((float) $automation->limitFor('campus', 1, '2026-02', 0.0), 644.0, 0.01));
check('a scope with no consumption has no automatic limit', $automation->limitFor('campus', 2, '2026-02') === null);

echo "\nGenerating thresholds\n";
$manualId = $thresholds->create('office', 1, 999.0, 70.0); // administrator's own figure
$result = $automation->sync('2026-02');
check('a threshold is created for each campus and office with appliances', $result['created'] === 2);
check('the manual threshold is kept as it was', $result['kept'] === 1);

$campusAuto = $thresholds->findByScope('campus', 1);
check('the generated threshold is automatic', ($campusAuto['mode'] ?? '') === 'automatic');
check('the generated limit is the inventory baseline plus tolerance', closeTo((float) ($campusAuto['monthly_kwh_limit'] ?? 0), 708.4, 0.01));
check('the default alert share is stored', closeTo((float) ($campusAuto['alert_percentage'] ?? 0), 80.0));
check('the default tolerance is stored', closeTo((float) ($campusAuto['tolerance_percentage'] ?? 0), 10.0));

$manual = $thresholds->find((int) $manualId);
check('the manual threshold keeps its own limit', closeTo((float) ($manual['monthly_kwh_limit'] ?? 0), 999.0)
    && ($manual['mode'] ?? '') === 'manual');

$again = $automation->sync('2026-02');
check('a second run creates nothing new', $again['created'] === 0 && $again['updated'] === 2);
check('no duplicate thresholds exist', (int) $pdo->query('SELECT COUNT(*) FROM consumption_thresholds')->fetchColumn() === 3);

// A re-rated appliance moves the generated limit on the next run.
$pdo->exec("UPDATE appliances SET wattage = 300 WHERE name = 'Admin PC'");
$automation->sync('2026-02');
$campusAuto = $thresholds->findByScope('campus', 1);
check('a changed appliance refreshes the generated limit', closeTo((float) ($campusAuto['monthly_kwh_limit'] ?? 0), 800.8, 0.01));

echo "\nEvaluation uses the generated limit\n";
$pdo->exec(<<<'SQL'
INSERT INTO consumption_snapshots (appliance_id, campus_id, office_id, period_start, period_end, total_kwh) VALUES
    (NULL, 1, NULL, '2026-02-01', '2026-02-28', 700.0),
    (3, NULL, 2, '2026-02-01', '2026-02-28', 250.0),
    (1, NULL, 1, '2026-02-01', '2026-02-28', 100.0)
SQL);

$estimates = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    new UsagePause($pdo)
);
$notifications = new Notification($pdo);
$service = new NotificationService(
    $thresholds,
    new ConsumptionSnapshot($pdo),
    $notifications,
    $estimates,
    $pdo,
    $automation
);

$evaluated = $service->evaluate('2026-02');
check('every threshold is checked', $evaluated['checked'] === 3);
check('the campus and office automatic limits are exceeded, the manual one is not', count($evaluated['exceeded']) === 2);

$campusExceeded = null;
foreach ($evaluated['exceeded'] as $row) {
    if (($row['threshold']['scope_type'] ?? '') === 'campus') {
        $campusExceeded = $row;
    }
}
check('the campus percentage uses the generated limit', $campusExceeded !== null
    && closeTo((float) $campusExceeded['percentage'], 87.41, 0.01));
check('the generated limit is named in the alert', $campusExceeded !== null
    && str_contains((string) $campusExceeded['threshold']['scope_name'], 'Main Campus'));
check('one alert per recipient is written', $evaluated['created'] === 2);
$message = (string) $pdo->query('SELECT message FROM notifications ORDER BY id LIMIT 1')->fetchColumn();
check('the alert explains the limit comes from the inventory', str_contains($message, 'generated from the active appliance inventory'));

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
