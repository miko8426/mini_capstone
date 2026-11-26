<?php

declare(strict_types=1);

/**
 * Burn-rate alert tests.
 *
 * The live month-to-date estimate is projected to the end of the month and
 * checked against the configured campus/office thresholds. These tests cover
 * the projection arithmetic, which thresholds are watched, who is notified,
 * the once-per-threshold-per-month dedupe, and that a projected alert never
 * blocks (or is blocked by) the confirmed alert for the same month.
 *
 * Uses an in-memory SQLite database so the behaviour can be checked without a
 * running MySQL server. Run: php tests/burn_rate_alert_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Models\Appliance;
use App\Models\ConsumptionSnapshot;
use App\Models\ElectricityRate;
use App\Models\EmissionFactor;
use App\Models\Notification;
use App\Models\Threshold;
use App\Services\ApplianceEstimateService;
use App\Services\NotificationService;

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
CREATE TABLE consumption_thresholds (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    scope_type TEXT NOT NULL,
    scope_id INTEGER NOT NULL,
    monthly_kwh_limit DECIMAL(12,2) NOT NULL,
    alert_percentage DECIMAL(5,2) DEFAULT 80.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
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
SQL);

$pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'Super Admin'), (2, 'Campus Manager'), (3, 'Department Auditor')");
$pdo->exec("INSERT INTO campuses (id, name, code) VALUES (1, 'Main Campus', 'MC'), (2, 'North Campus', 'NC')");
$pdo->exec(<<<'SQL'
INSERT INTO offices (id, campus_id, room_number, name) VALUES
    (1, 1, 'SH-101', 'EE Lab'),
    (2, 1, 'AD-201', 'Admin'),
    (3, 2, 'LB-101', 'Library')
SQL);
$pdo->exec(<<<'SQL'
INSERT INTO users (id, role_id, first_name, last_name, email, status, campus_id, office_id) VALUES
    (1, 1, 'Ada', 'Admin', 'admin@example.test', 'active', NULL, NULL),
    (2, 2, 'Cora', 'Campus', 'campus@example.test', 'active', 1, NULL),
    (3, 2, 'Nate', 'North', 'north@example.test', 'active', 2, NULL),
    (4, 3, 'Owen', 'Office', 'office@example.test', 'active', 1, 1),
    (5, 2, 'Gone', 'User', 'gone@example.test', 'inactive', 1, NULL)
SQL);
$pdo->exec("INSERT INTO appliance_categories (id, name) VALUES (1, 'Equipment')");
$pdo->exec("INSERT INTO electricity_rates (effective_date, rate_per_kwh, is_active) VALUES ('2026-01-01', 10.0000, 1)");
$pdo->exec("INSERT INTO emission_factors (effective_date, kg_co2_per_kwh, is_active) VALUES ('2026-01-01', 0.500000, 1)");

/**
 * 10 operating hours and one unit, so wattage / 100 is the daily kWh.
 */
$addAppliance = static function (string $name, int $officeId, int $wattage) use ($pdo): void {
    $stmt = $pdo->prepare(
        'INSERT INTO appliances
            (category_id, office_id, name, wattage, quantity, daily_operating_hours,
             status, created_at)
         VALUES (1, ?, ?, ?, 1, 10, ?, ?)'
    );
    $stmt->execute([$officeId, $name, $wattage, 'active', '2026-01-01 00:00:00']);
};

$addAppliance('Lab AC', 1, 1000);   // 10 kWh/day, campus 1 / office 1
$addAppliance('Admin Lamp', 2, 200); // 2 kWh/day, campus 1 / office 2
$addAppliance('Library Fan', 3, 500); // 5 kWh/day, campus 2 / office 3

$pdo->exec(<<<'SQL'
INSERT INTO consumption_thresholds (id, scope_type, scope_id, monthly_kwh_limit, alert_percentage) VALUES
    (1, 'campus', 1, 300.00, 80.00),
    (2, 'office', 1, 350.00, 80.00),
    (3, 'office', 2, 100.00, 90.00),
    (4, 'appliance', 2, 10.00, 50.00),
    (5, 'campus', 2, 1000.00, 80.00)
SQL);

$estimates = new ApplianceEstimateService(
    new Appliance($pdo),
    new ElectricityRate($pdo),
    new EmissionFactor($pdo)
);
$notifications = new Notification($pdo);
$service = new NotificationService(
    new Threshold($pdo),
    new ConsumptionSnapshot($pdo),
    $notifications,
    $estimates,
    $pdo
);

echo "Projection from the live month-to-date estimate\n";
// Half of the month has elapsed: 180 kWh on campus 1 projects to 360 kWh.
$november = $service->evaluateProjection([], '2026-11-16 00:00:00');
check('every campus/office threshold in scope is checked', $november['checked'] === 4);
check('only the two thresholds on course to cross alert', count($november['projected']) === 2);
check('campus projection is the month-to-date figure scaled to the full month', closeTo((float) ($november['projected'][0]['projected_kwh'] ?? 0), 360.0));
check('projection is a percentage of the monthly limit', closeTo((float) ($november['projected'][0]['percentage'] ?? 0), 120.0));
check('crossing the limit is critical', ($november['projected'][0]['type'] ?? '') === 'critical');
check('the office that only reaches its alert share is a warning', ($november['projected'][1]['type'] ?? '') === 'warning');
check("the office's own projection uses only its appliances", closeTo((float) ($november['projected'][1]['projected_kwh'] ?? 0), 300.0));
check('elapsed days are reported with the projection', closeTo((float) ($november['projected'][0]['days_elapsed'] ?? 0), 15.0, 0.01));
check('the appliance threshold is not part of the projected schedule', array_filter(
    $november['projected'],
    static fn (array $row): bool => $row['scope_type'] === 'appliance'
) === []);
check('a threshold below its alert share creates nothing', $november['created'] === 6);

echo "\nRecipients of a projected alert\n";
$rows = $pdo->query('SELECT user_id, threshold_id, period_key, title, message, type FROM notifications ORDER BY id')->fetchAll();
$byUser = array_count_values(array_map(static fn (array $row): int => (int) $row['user_id'], $rows));
check('six alerts are written (three recipients on each of two thresholds)', count($rows) === 6);
check('the administrator is told about both thresholds', ($byUser[1] ?? 0) === 2);
check('the campus manager of the campus is told', ($byUser[2] ?? 0) === 2);
check('the office user inside the office is told', ($byUser[4] ?? 0) === 2);
check('a manager of another campus is not told', !isset($byUser[3]));
check('an inactive account is not told', !isset($byUser[5]));
check('every alert is keyed to the projected period', count(array_filter(
    $rows,
    static fn (array $row): bool => $row['period_key'] === '2026-11:projected'
)) === 6);
check('the title says it is a projection', str_contains((string) $rows[0]['title'], 'projected'));
check('the message names the basis of the figure', str_contains((string) $rows[0]['message'], 'live estimate'));
check('the message gives days elapsed and the limit', str_contains((string) $rows[0]['message'], '15.0 of 30 day(s) elapsed'));

echo "\nOnce per threshold per month\n";
$repeat = $service->evaluateProjection([], '2026-11-26 09:00:00');
check('a later check the same month writes nothing new', $repeat['created'] === 0);
check('the thresholds are still evaluated', $repeat['checked'] === 4);
check('the table still holds one alert per recipient and threshold', (int) $pdo->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === 6);

$december = $service->evaluateProjection([], '2026-12-05 00:00:00');
check('the next month alerts again under its own period key', $december['created'] === 6);
check('December rows are separate from November', (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE period_key = '2026-12:projected'")->fetchColumn() === 6);

echo "\nA projected alert does not replace the confirmed one\n";
check('a confirmed alert for the same threshold and month can still be written', $notifications->createOnce(1, 1, '2026-11', 'Confirmed', 'Recorded month exceeded'));
check('the confirmed alert is not deduplicated away by the projection', (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE user_id = 1 AND threshold_id = 1 AND period_key = '2026-11'")->fetchColumn() === 1);
check('the confirmed alert itself is still deduplicated', $notifications->createOnce(1, 1, '2026-11', 'Confirmed', 'Recorded month exceeded') === false);
check('a repeat projection check leaves both rows alone', $service->evaluateProjection([], '2026-11-26 09:00:00')['created'] === 0);

echo "\nScope limits what is evaluated\n";
$north = $service->evaluateProjection(['campus_id' => 2], '2026-12-20 00:00:00');
check('a campus-scoped check only evaluates that campus', $north['checked'] === 1);
check('a campus with no crossing threshold creates nothing', $north['created'] === 0);
$office = $service->evaluateProjection(['office_id' => 1], '2026-12-20 00:00:00');
check('an office-scoped check skips campus-wide thresholds', $office['checked'] === 1);
check('the office threshold was already alerted this month', $office['created'] === 0);
$unassigned = $service->evaluateProjection(['campus_id' => -1], '2026-12-20 00:00:00');
check('an unassigned account evaluates nothing', $unassigned['checked'] === 0 && $unassigned['created'] === 0);

echo "\nNo burn rate before a full day has elapsed\n";
$firstDay = $service->evaluateProjection([], '2026-11-01 12:00:00');
check('a half day of the 1st is not projected', $firstDay['checked'] === 0 && $firstDay['created'] === 0);
check('nothing was written for that moment', (int) $pdo->query("SELECT COUNT(*) FROM notifications WHERE period_key = '2026-11:projected'")->fetchColumn() === 6);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
