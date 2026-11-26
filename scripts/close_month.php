#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Closes a finished reporting month: one immutable snapshot per active
 * appliance, so recorded history stays complete without manual entry.
 *
 * Usage:
 *   php scripts/close_month.php                 # close the previous month
 *   php scripts/close_month.php 2026-10         # close a specific month
 *   php scripts/close_month.php --dry-run       # show what would be written
 *   php scripts/close_month.php 2026-10 --dry-run
 *
 * Schedule it monthly (Laragon → Task Scheduler, or Windows Task Scheduler) so
 * the 1st of each month closes the one before it:
 *   "C:\laragon\bin\php\php-8.x\php.exe" "C:\laragon\www\mini_capstone\scripts\close_month.php"
 *
 * Safe to run repeatedly: an appliance that already has a snapshot for the
 * period is skipped, and a unique index on (appliance_id, period_start,
 * period_end) backs that check up. The exit status is 0 on success and 1 when
 * the month could not be closed.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Helpers\Audit;
use App\Services\MonthCloseService;
use App\Services\NotificationService;

$arguments = array_slice($argv, 1);

if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
    fwrite(STDOUT, "Usage: php scripts/close_month.php [YYYY-MM] [--dry-run]\n");
    exit(0);
}

$dryRun = in_array('--dry-run', $arguments, true) || in_array('-n', $arguments, true);

$month = null;
foreach ($arguments as $argument) {
    if (!str_starts_with($argument, '-')) {
        $month = $argument;
    }
}

$result = (new MonthCloseService())->close($month, $dryRun);

if ($result['period_start'] !== '') {
    printf(
        "%s %s (%s to %s)%s\n",
        $dryRun ? 'Dry run for' : 'Closing',
        $result['month'],
        $result['period_start'],
        $result['period_end'],
        $dryRun ? ': nothing will be written' : ''
    );
}

if ($result['rows'] !== []) {
    printf("\n%-32s %-23s %5s %12s %13s %10s  %s\n", 'Appliance', 'Period', 'Days', 'kWh', 'Cost (PHP)', 'CO2e (kg)', 'Status');
    foreach ($result['rows'] as $row) {
        printf(
            "%-32s %-23s %5d %12s %13s %10s  %s\n",
            $row['appliance_name'],
            $row['period_start'] . ' to ' . $row['period_end'],
            (int) $row['days'],
            number_format((float) $row['total_kwh'], 2),
            number_format((float) $row['cost'], 2),
            number_format((float) $row['co2_kg'], 2),
            $row['status']
        );
    }
    printf(
        "\n%d snapshot(s) %s, %d skipped. Totals: %s kWh / PHP %s / %s kg CO2e.\n",
        $result['created'],
        $dryRun ? 'would be written' : 'written',
        $result['skipped'],
        number_format($result['kwh'], 2),
        number_format($result['cost'], 2),
        number_format($result['co2'], 2)
    );
}

if ($result['created'] === 0 && $result['skipped'] === 0 && $result['errors'] === []) {
    printf("\nNothing to close: no appliance existed during %s.\n", $result['month']);
}

if ($result['errors'] !== []) {
    fwrite(STDERR, "\nMonth close aborted:\n");
    foreach ($result['errors'] as $error) {
        fwrite(STDERR, '  - ' . $error . "\n");
    }
    exit(1);
}

if (!$dryRun && $result['created'] > 0) {
    // Same follow-up the web "Record usage" action performs, so auto-closed
    // months raise threshold alerts too.
    $alerts = (new NotificationService())->evaluate($result['month']);
    printf("Threshold alerts created: %d\n", (int) $alerts['created']);
    Audit::record(
        'CREATE',
        'consumption_snapshots',
        null,
        sprintf('Closed month %s: %d snapshot(s)', $result['month'], $result['created'])
    );
}

exit(0);
