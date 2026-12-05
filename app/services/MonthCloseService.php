<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Appliance;
use App\Models\ConsumptionSnapshot;
use App\Models\ElectricityRate;
use DateTimeImmutable;
use PDOException;

/**
 * Closes a finished reporting month by writing one immutable snapshot per
 * appliance that existed during it, so recorded history stays complete without
 * anyone pressing "Record usage".
 *
 * The projection follows ApplianceEstimateService: daily kWh from the
 * appliance's own specification, accrued from the later of the month start, the
 * day the appliance was added and the day it last returned to the inventory,
 * through the month end or the day it was retired/archived, whichever comes
 * first. Brownout pauses are removed from the day count, so a month that lost
 * power for a few hours is closed with those hours excluded. The electricity
 * rate applicable on the month's last day is frozen into the record. A month
 * that has already been closed is skipped, so running the job
 * again (or a scheduler retry) writes nothing new.
 *
 * An appliance whose dates cannot be established is left out and reported, not
 * given an invented start or end.
 */
class MonthCloseService
{
    /** SQLSTATE for a duplicate key, used as a backstop to the existing-row check. */
    private const SQLSTATE_DUPLICATE = '23000';

    private ConsumptionSnapshot $snapshots;
    private Appliance $appliances;
    private ElectricityRate $rates;
    private ApplianceEstimateService $estimates;

    public function __construct(
        ?ConsumptionSnapshot $snapshots = null,
        ?Appliance $appliances = null,
        ?ElectricityRate $rates = null,
        ?ApplianceEstimateService $estimates = null
    ) {
        $this->snapshots = $snapshots ?? new ConsumptionSnapshot();
        $this->appliances = $appliances ?? new Appliance();
        $this->rates = $rates ?? new ElectricityRate();
        // The same accrual window the live estimate uses, so a closed month
        // records exactly what the estimate showed for it.
        $this->estimates = $estimates ?? new ApplianceEstimateService($this->appliances, $this->rates);
    }

    /**
     * Close one month, or describe what closing it would write.
     *
     * @param string|null $monthKey YYYY-MM; defaults to the previous month.
     * @return array{month: string, period_start: string, period_end: string,
     *               created: int, skipped: int,
     *               kwh: float, cost: float,
     *               errors: array<int, string>,
     *               rows: array<int, array<string, mixed>>}
     */
    public function close(?string $monthKey = null, bool $dryRun = false): array
    {
        $month = trim((string) ($monthKey ?? ''));
        if ($month === '') {
            $month = (new DateTimeImmutable('first day of last month'))->format('Y-m');
        }

        $result = [
            'month' => $month,
            'period_start' => '',
            'period_end' => '',
            'created' => 0,
            'skipped' => 0,
            'kwh' => 0.0,
            'cost' => 0.0,
            'errors' => [],
            'rows' => [],
        ];

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            $result['errors'][] = 'Month must look like YYYY-MM, for example 2026-10.';

            return $result;
        }

        [$start, $end] = CalculationService::monthRange($month);
        $result['period_start'] = $start;
        $result['period_end'] = $end;

        if ($end >= (new DateTimeImmutable('today'))->format('Y-m-d')) {
            $result['errors'][] = sprintf('%s has not finished yet; only completed months can be closed.', $month);

            return $result;
        }

        $rate = $this->rates->applicableOn($end);
        if ($rate === null) {
            $result['errors'][] = 'No active electricity rate covers ' . $end . '.';
        }
        if ($result['errors'] !== []) {
            return $result;
        }

        $ratePerKwh = (float) $rate['rate_per_kwh'];

        // Retired appliances are included: one that was in service for part of
        // the month still gets a snapshot for the days it counted.
        foreach ($this->appliances->lifecycle($start, $end) as $appliance) {
            $accrual = $this->estimates->accrual($appliance, $start, $end);
            if ($accrual['from'] === null || $accrual['to'] === null) {
                if ($accrual['reason'] !== null) {
                    // Reported, not guessed: no snapshot can be dated for it.
                    $result['skipped']++;
                    $result['rows'][] = [
                        'appliance_name' => (string) $appliance['name'],
                        'period_start' => $start,
                        'period_end' => $end,
                        'days' => 0,
                        'total_kwh' => 0.0,
                        'cost' => 0.0,
                        'status' => 'skipped: ' . $accrual['reason'],
                    ];
                }

                continue;
            }

            $from = $accrual['from'];
            $to = $accrual['to'];

            // A brownout pause removes wall-clock time, not whole days, so the
            // day count stays fractional in the snapshot (30.79 days, say).
            $days = max(0.0, (float) CalculationService::daysInPeriod($from, $to)
                - $this->estimates->pausedDaysBetween($from, $to));
            $dailyKwh = CalculationService::dailyKwh(
                (int) $appliance['quantity'],
                (float) $appliance['wattage'],
                (float) $appliance['daily_operating_hours']
            );
            $totalKwh = $dailyKwh * $days;

            $row = [
                'appliance_name' => (string) $appliance['name'],
                'period_start' => $from,
                'period_end' => $to,
                'days' => round($days, 2),
                'total_kwh' => round($totalKwh, 4),
                'cost' => CalculationService::cost($totalKwh, $ratePerKwh),
            ];

            $applianceId = (int) $appliance['id'];
            if ($this->snapshots->existsForPeriod($applianceId, $from, $to)) {
                $result['skipped']++;
                $result['rows'][] = $row + ['status' => 'skipped'];

                continue;
            }

            if (!$dryRun) {
                try {
                    $this->snapshots->create([
                        'appliance_id' => $applianceId,
                        'campus_id' => (int) ($appliance['campus_id'] ?? 0),
                        'office_id' => (int) ($appliance['office_id'] ?? 0),
                        'recorded_by' => null,
                        'period_type' => 'monthly',
                        'period_start' => $from,
                        'period_end' => $to,
                        'appliance_name' => (string) $appliance['name'],
                        'campus_name' => (string) $appliance['campus_name'],
                        'office_name' => (string) $appliance['office_name'],
                        'quantity' => (int) $appliance['quantity'],
                        'wattage' => (float) $appliance['wattage'],
                        'daily_operating_hours' => (float) $appliance['daily_operating_hours'],
                        'days_in_period' => round($days, 2),
                        'total_kwh' => $row['total_kwh'],
                        'rate_per_kwh' => $ratePerKwh,
                        'electricity_cost' => $row['cost'],
                        'notes' => 'Closed automatically for ' . $month,
                    ]);
                } catch (PDOException $e) {
                    // The unique period index caught a race the check above did not.
                    if ((string) $e->getCode() === self::SQLSTATE_DUPLICATE) {
                        $result['skipped']++;
                        $result['rows'][] = $row + ['status' => 'skipped'];

                        continue;
                    }

                    $result['errors'][] = sprintf(
                        '%s (%s to %s) could not be closed: %s',
                        $appliance['name'],
                        $from,
                        $to,
                        $e->getMessage()
                    );

                    continue;
                }
            }

            $result['created']++;
            $result['kwh'] += $row['total_kwh'];
            $result['cost'] += $row['cost'];
            $result['rows'][] = $row + ['status' => $dryRun ? 'would create' : 'created'];
        }

        return $result;
    }
}
