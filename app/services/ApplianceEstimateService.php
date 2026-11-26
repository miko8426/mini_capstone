<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Appliance;
use App\Models\ElectricityRate;
use App\Models\EmissionFactor;
use DateTimeImmutable;

/**
 * Live consumption estimate for the appliance inventory.
 *
 * Unlike ConsumptionSnapshot (which only knows about usage that was explicitly
 * recorded), this projects consumption for every appliance that existed during
 * the period. Each appliance accrues from the later of the range start, the day
 * it was added and the day it last returned to the active inventory, through
 * the range end or the day it was retired/archived, whichever comes first.
 *
 * An appliance whose dates cannot be established - no creation date, or retired
 * with no retirement date - is left out of the totals and reported in `skipped`
 * instead of being given an invented start or end.
 *
 * Daily consumption formula (same as CalculationService):
 *   (quantity x wattage x daily operating hours) / 1000
 */
class ApplianceEstimateService
{
    private Appliance $appliances;
    private ElectricityRate $rates;
    private EmissionFactor $factors;

    public function __construct(
        ?Appliance $appliances = null,
        ?ElectricityRate $rates = null,
        ?EmissionFactor $factors = null
    ) {
        $this->appliances = $appliances ?? new Appliance();
        $this->rates = $rates ?? new ElectricityRate();
        $this->factors = $factors ?? new EmissionFactor();
    }

    /**
     * Real-time projection of the current month for the dashboard ticker.
     *
     * It is `range()` for the 1st of the month through now, so the dashboard
     * and the monthly Analytics/History estimates report the same figure. The
     * per-second rates let the UI keep recomputing it between page loads
     * instead of polling the server.
     *
     * @param array<string, mixed> $filters Scope/filters applied to the inventory.
     * @return array<string, float|int|string|array<int, array<string, mixed>>> `server_time` is epoch milliseconds.
     */
    public function live(array $filters = [], ?string $asOf = null): array
    {
        $now = new DateTimeImmutable($asOf ?? 'now');
        $today = $now->format('Y-m-d');
        $monthStart = $now->format('Y-m-01');

        // Same accrual as every other page: whole days before today plus today
        // up to this second. The returned totals are therefore identical to the
        // Analytics and History month-to-date estimates at this instant.
        $month = $this->range($filters, $monthStart, $today, $now->format('Y-m-d H:i:s.u'));

        // Only appliances that count today keep ticking; one retired earlier
        // this month has already stopped accruing.
        $dailyKwh = 0.0;
        foreach ($month['appliances'] as $row) {
            if ((string) ($row['active_to'] ?? '') >= $today) {
                $dailyKwh += (float) $row['daily_kwh'];
            }
        }

        $ratePerKwh = (float) $month['rate_per_kwh'];
        $emissionFactor = (float) $month['emission_factor'];
        $kwhPerSecond = $dailyKwh / 86400;

        return [
            'period_start' => $month['period_start'],
            'period_end' => $month['period_end'],
            'kwh' => $month['total_kwh'],
            'cost' => $month['total_cost'],
            'co2' => $month['total_co2'],
            'kwh_per_second' => round($kwhPerSecond, 8),
            'cost_per_second' => round($kwhPerSecond * $ratePerKwh, 8),
            'co2_per_second' => round($kwhPerSecond * $emissionFactor, 8),
            'server_time' => (int) round((float) $now->format('U.u') * 1000),
            'skipped' => $month['skipped'],
        ];
    }

    /**
     * Estimate for an arbitrary inclusive date range.
     *
     * A window that runs up to today is still in progress, so today counts
     * only up to the current instant (see `accruedDays()`). Closed periods are
     * counted in whole days as before.
     *
     * @param array<string, mixed> $filters Scope/filters applied to the inventory (campus_id, office_id, ...).
     * @return array{period_start: string, period_end: string,
     *               total_kwh: float, total_cost: float, total_co2: float,
     *               rate_per_kwh: float, emission_factor: float,
     *               appliances: array<int, array<string, mixed>>,
     *               skipped: array<int, array{id: int, name: string, reason: string}>}
     */
    public function range(array $filters = [], ?string $from = null, ?string $to = null, ?string $asOf = null): array
    {
        $now = new DateTimeImmutable($asOf ?? 'now');
        $today = $now->setTime(0, 0);
        $todayKey = $today->format('Y-m-d');
        $windowStart = new DateTimeImmutable($from !== null && $from !== '' ? $from : $today->format('Y-m-01'));
        $windowEnd = new DateTimeImmutable($to !== null && $to !== '' ? $to : $todayKey);

        if ($windowEnd < $windowStart) {
            [$windowStart, $windowEnd] = [$windowEnd, $windowStart];
        }
        if ($windowEnd > $today) {
            $windowEnd = $today;
        }

        // Fraction of the window's final day that has elapsed. It stays 1 when
        // that day is already over, so closed windows count whole days.
        $lastDayFraction = 1.0;
        if ($windowEnd->format('Y-m-d') === $todayKey) {
            $elapsed = (float) ($now->getTimestamp() - $today->getTimestamp())
                + ((float) $now->format('u') / 1000000);
            $lastDayFraction = max(0.0, min(1.0, $elapsed / 86400));
        }

        $rate = $this->rates->applicableOn($windowEnd->format('Y-m-d'));
        $factor = $this->factors->applicableOn($windowEnd->format('Y-m-d'));
        $ratePerKwh = (float) ($rate['rate_per_kwh'] ?? 0.0);
        $emissionFactor = (float) ($factor['kg_co2_per_kwh'] ?? 0.0);

        $result = [
            'period_start' => $windowStart->format('Y-m-d'),
            'period_end' => $windowEnd->format('Y-m-d'),
            'total_kwh' => 0.0,
            'total_cost' => 0.0,
            'total_co2' => 0.0,
            'rate_per_kwh' => $ratePerKwh,
            'emission_factor' => $emissionFactor,
            'appliances' => [],
            'skipped' => [],
        ];

        // Retired appliances are included so their accrual can end on the day
        // they stopped counting rather than disappearing from the month.
        foreach (
            $this->appliances->lifecycle($windowStart->format('Y-m-d'), $windowEnd->format('Y-m-d'), $filters)
            as $appliance
        ) {
            $accrual = $this->accrual($appliance, $windowStart->format('Y-m-d'), $windowEnd->format('Y-m-d'));
            if ($accrual['from'] === null || $accrual['to'] === null) {
                if ($accrual['reason'] !== null) {
                    $result['skipped'][] = [
                        'id' => (int) $appliance['id'],
                        'name' => (string) $appliance['name'],
                        'reason' => $accrual['reason'],
                    ];
                }

                continue;
            }

            $startsOn = new DateTimeImmutable($accrual['from']);
            $endsOn = new DateTimeImmutable($accrual['to']);
            $days = $this->accruedDays(
                $startsOn,
                $endsOn,
                $accrual['to'] === $todayKey ? $lastDayFraction : 1.0
            );
            $dailyKwh = CalculationService::dailyKwh(
                (int) $appliance['quantity'],
                (float) $appliance['wattage'],
                (float) $appliance['daily_operating_hours']
            );
            $kwh = $dailyKwh * $days;

            $result['appliances'][] = [
                'id' => (int) $appliance['id'],
                'name' => (string) $appliance['name'],
                'campus_id' => (int) ($appliance['campus_id'] ?? 0),
                'campus_name' => (string) ($appliance['campus_name'] ?? ''),
                'office_id' => (int) ($appliance['office_id'] ?? 0),
                'office_name' => (string) ($appliance['office_name'] ?? ''),
                'category_id' => (int) ($appliance['category_id'] ?? 0),
                'category_name' => (string) ($appliance['category_name'] ?? ''),
                'daily_kwh' => round($dailyKwh, 4),
                'active_from' => $accrual['from'],
                'active_to' => $accrual['to'],
                'total_kwh' => round($kwh, 4),
                'total_cost' => round($kwh * $ratePerKwh, 2),
                'total_co2' => round($kwh * $emissionFactor, 4),
            ];

            $result['total_kwh'] += $kwh;
            $result['total_cost'] += $kwh * $ratePerKwh;
            $result['total_co2'] += $kwh * $emissionFactor;
        }

        $result['total_kwh'] = round($result['total_kwh'], 4);
        $result['total_cost'] = round($result['total_cost'], 2);
        $result['total_co2'] = round($result['total_co2'], 4);

        usort($result['appliances'], static fn (array $a, array $b): int => $b['total_kwh'] <=> $a['total_kwh']);

        return $result;
    }

    /**
     * The inclusive dates an appliance counted inside a window.
     *
     * `from` and `to` are null when it did not count at all; `reason` explains
     * why when that is because a date is unknown, rather than because the
     * appliance simply falls outside the window.
     *
     * @param array<string, mixed> $appliance
     * @return array{from: string|null, to: string|null, reason: string|null}
     */
    public function accrual(array $appliance, string $windowStart, string $windowEnd): array
    {
        $added = $this->day($appliance['created_at'] ?? null);
        if ($added === null) {
            return [
                'from' => null,
                'to' => null,
                'reason' => 'no creation date is recorded, so its usage cannot be placed on the calendar',
            ];
        }

        $start = $added > $windowStart ? $added : $windowStart;
        $end = $windowEnd;

        if ($this->isActive($appliance)) {
            // Back in the inventory after a retirement: this run starts when it
            // returned, never retroactively at the start of the period.
            $resumed = $this->day($appliance['status_changed_on'] ?? null);
            if ($resumed !== null && $resumed > $start) {
                $start = $resumed;
            }
        } else {
            $retired = $this->retiredOn($appliance);
            if ($retired === false) {
                return [
                    'from' => null,
                    'to' => null,
                    'reason' => 'it is no longer active but no retirement date is recorded, '
                        . 'so it is left out rather than counted for the whole period',
                ];
            }
            if ($retired !== null && $retired < $end) {
                $end = $retired;
            }
        }

        if ($start > $end) {
            return ['from' => null, 'to' => null, 'reason' => null];
        }

        return ['from' => $start, 'to' => $end, 'reason' => null];
    }

    /**
     * Days an appliance accrued inside the window: every whole day before the
     * final day, plus `$lastDayFraction` of the final day itself. The fraction
     * is 1 for a day that is already over and the elapsed part of today for a
     * window still in progress, so no page counts today as a finished day.
     */
    private function accruedDays(DateTimeImmutable $from, DateTimeImmutable $end, float $lastDayFraction): float
    {
        if ($end < $from) {
            return 0.0;
        }

        $lastFullDay = $end->modify('-1 day');
        $fullDays = $lastFullDay >= $from
            ? (float) CalculationService::daysInPeriod($from->format('Y-m-d'), $lastFullDay->format('Y-m-d'))
            : 0.0;

        return $fullDays + $lastDayFraction;
    }

    /**
     * Whether the appliance is in the active inventory right now.
     *
     * @param array<string, mixed> $appliance
     */
    private function isActive(array $appliance): bool
    {
        return (string) ($appliance['status'] ?? 'active') === 'active'
            && $this->day($appliance['archived_at'] ?? null) === null;
    }

    /**
     * Last day the appliance counted: the archive date, the day its status left
     * "active", or the earlier of the two. Null while nothing has ended yet,
     * false when it is retired but no date was recorded.
     *
     * @param array<string, mixed> $appliance
     */
    private function retiredOn(array $appliance): string|false|null
    {
        $archived = $this->day($appliance['archived_at'] ?? null);
        $changed = $this->day($appliance['status_changed_on'] ?? null);

        if ($archived === null && $changed === null) {
            return false;
        }
        if ($archived === null) {
            return $changed;
        }
        if ($changed === null) {
            return $archived;
        }

        return $archived < $changed ? $archived : $changed;
    }

    /**
     * Normalize a timestamp/date column to Y-m-d, or null when it is empty or
     * unparseable. Nothing is ever guessed from a missing value.
     */
    private function day(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value)
            ?: DateTimeImmutable::createFromFormat('Y-m-d', substr($value, 0, 10));

        return $date instanceof DateTimeImmutable ? $date->format('Y-m-d') : null;
    }
}
