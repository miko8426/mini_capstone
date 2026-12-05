<?php

declare(strict_types=1);

/**
 * Monthly forecast tests.
 *
 * The forecast extends the trend in the recorded monthly totals; it never
 * replaces a recorded month, never projects a negative figure, and starts
 * after the latest record (or later, when the caller asks for the current
 * month onward).
 *
 * Run: php tests/forecast_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\ForecastService;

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

function closeTo(float $actual, float $expected, float $epsilon = 0.01): bool
{
    return abs($actual - $expected) <= $epsilon;
}

/** @param array<string, mixed> $result */
function forecastRow(array $result, int $index): array
{
    return $result['forecast'][$index] ?? [];
}

$service = new ForecastService();

echo "A steady rise is extended month by month\n";
$result = $service->forecast([
    ['month' => '2026-01', 'total_kwh' => 100, 'total_cost' => 1000],
    ['month' => '2026-02', 'total_kwh' => 200, 'total_cost' => 2000],
    ['month' => '2026-03', 'total_kwh' => 300, 'total_cost' => 3000],
], 3);
check('three recorded months feed the fit', $result['months_used'] === 3);
check('the projection starts the month after the last record', ($result['start_month'] ?? '') === '2026-04');
check('the next month continues the trend', closeTo((float) (forecastRow($result, 0)['total_kwh'] ?? 0), 400.0));
check('the month after that continues it again', closeTo((float) (forecastRow($result, 1)['total_kwh'] ?? 0), 500.0));
check('cost is projected on the same line', closeTo((float) (forecastRow($result, 2)['total_cost'] ?? 0), 6000.0));
check('the horizon total sums the projected months', closeTo((float) $result['total_kwh'], 1500.0));
check('the recorded months are returned unchanged', count($result['history']) === 3);
check('growth is the slope against the average month', closeTo((float) $result['growth_rate'], 50.0));

echo "\nHistory is ordered, limited and gaps are respected\n";
$result = $service->forecast([
    ['month' => '2026-03', 'total_kwh' => 300, 'total_cost' => 3000],
    ['month' => '2026-01', 'total_kwh' => 100, 'total_cost' => 1000],
    ['month' => 'not-a-month', 'total_kwh' => 999, 'total_cost' => 999],
], 2);
check('rows are sorted into calendar order', ($result['history'][0]['month'] ?? '') === '2026-01');
check('a malformed month is ignored', $result['months_used'] === 2);
check('the gap is not invented as a recorded month', count($result['history']) === 2);
check('the projection starts the month after the latest record', ($result['forecast'][0]['month'] ?? '') === '2026-04');
check('the projection then runs consecutively', ($result['forecast'][1]['month'] ?? '') === '2026-05');
check('the fitted line accounts for the missing month', closeTo((float) ($result['forecast'][1]['total_kwh'] ?? 0), 500.0));

$many = [];
for ($month = 0; $month < 18; $month++) {
    $many[] = [
        'month' => (new DateTimeImmutable('2025-01-01'))->modify('+' . $month . ' months')->format('Y-m'),
        'total_kwh' => 100,
        'total_cost' => 1000,
    ];
}
$result = $service->forecast($many, 3);
check('only the latest twelve months are fitted', $result['months_used'] === 12);

echo "\nA flat or falling history never produces a negative figure\n";
$result = $service->forecast([['month' => '2026-05', 'total_kwh' => 250, 'total_cost' => 2500]], 3);
check('a single month projects a flat line', closeTo((float) (forecastRow($result, 2)['total_kwh'] ?? 0), 250.0));
check('a single month has no growth rate to report', $result['growth_rate'] === null);

$falling = $service->forecast([
    ['month' => '2026-01', 'total_kwh' => 300, 'total_cost' => 3000],
    ['month' => '2026-02', 'total_kwh' => 200, 'total_cost' => 2000],
    ['month' => '2026-03', 'total_kwh' => 100, 'total_cost' => 1000],
], 6);
$negative = array_filter($falling['forecast'], static fn (array $row): bool => $row['total_kwh'] < 0 || $row['total_cost'] < 0);
check('a projection below zero is clamped', $negative === []);

echo "\nThe projection never overlaps recorded history\n";
$result = $service->forecast([
    ['month' => '2026-09', 'total_kwh' => 100, 'total_cost' => 1000],
    ['month' => '2026-10', 'total_kwh' => 200, 'total_cost' => 2000],
], 3, '2026-10');
check('a start month inside the recorded history is pushed forward', ($result['forecast'][0]['month'] ?? '') === '2026-11');

$result = $service->forecast([
    ['month' => '2026-09', 'total_kwh' => 100, 'total_cost' => 1000],
    ['month' => '2026-10', 'total_kwh' => 200, 'total_cost' => 2000],
], 3, '2026-12');
check('the current month can start the projection', ($result['forecast'][0]['month'] ?? '') === '2026-12');
check('the projection rolls into the next year', ($result['forecast'][2]['month'] ?? '') === '2027-02');

echo "\nNo history means no invented forecast\n";
$result = $service->forecast([], 6);
check('an empty history returns nothing to project', $result['forecast'] === []);
check('an empty history reports no months used', $result['months_used'] === 0);

echo "\n----------------------------------------\n";
echo "{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
