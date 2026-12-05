<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Appliance;
use App\Models\ElectricityRate;
use App\Models\UsagePause;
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
 *
 * Cost is priced day by day. The window is split at every rate effective date,
 * so a change effective on the 15th prices the 15th onward and never reprices
 * the days before it. The reported `rate_per_kwh` is the effective average
 * actually paid across the window, while `tariff_segments` carries the split
 * behind it.
 *
 * Brownout pauses (usage_pauses) are subtracted from every appliance: while a
 * pause is open nothing accrues, and the recorded interval keeps it excluded
 * after usage is resumed.
 */
class ApplianceEstimateService
{
    private Appliance $appliances;
    private ElectricityRate $rates;
    private UsagePause $pauses;

    public function __construct(
        ?Appliance $appliances = null,
        ?ElectricityRate $rates = null,
        ?UsagePause $pauses = null
    ) {
        $this->appliances = $appliances ?? new Appliance();
        $this->rates = $rates ?? new ElectricityRate();
        $this->pauses = $pauses ?? new UsagePause();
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
            if ((string) ($row['accrual_to'] ?? '') >= $today) {
                $dailyKwh += (float) $row['daily_kwh'];
            }
        }

        // Seconds from now on accrue at today's values, i.e. the final tariff
        // segment, not at the window's blended average.
        $segments = $month['tariff_segments'] ?? [];
        $current = $segments === [] ? [] : $segments[count($segments) - 1];
        $ratePerKwh = (float) ($current['rate_per_kwh'] ?? $month['rate_per_kwh']);
        $kwhPerSecond = $dailyKwh / 86400;

        // While the brownout pause is open nothing ticks: the totals already
        // exclude the paused part of today, and they must not creep forward
        // until usage is resumed.
        $paused = $this->pauses->isPausedAt($now->format('Y-m-d H:i:s'));

        return [
            'period_start' => $month['period_start'],
            'period_end' => $month['period_end'],
            'kwh' => $month['total_kwh'],
            'cost' => $month['total_cost'],
            'kwh_per_second' => $paused ? 0.0 : round($kwhPerSecond, 8),
            'cost_per_second' => $paused ? 0.0 : round($kwhPerSecond * $ratePerKwh, 8),
            'paused' => $paused,
            'paused_days' => $month['paused_days'],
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
     *               total_kwh: float, total_cost: float,
     *               rate_per_kwh: float,
     *               tariff_segments: array<int, array{from: string, to: string,
     *                                                 rate_per_kwh: float}>,
     *               appliances: array<int, array<string, mixed>>, paused_days: float,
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

        // Values in force on the final day, used as the fallback for a window
        // with nothing to price. The figures themselves are priced per day:
        // a rate effective mid-window never applies to the days before it.
        $closingRate = $this->rates->applicableOn($windowEnd->format('Y-m-d'));
        $ratePerKwh = (float) ($closingRate['rate_per_kwh'] ?? 0.0);
        $segments = $this->tariffSegments($windowStart->format('Y-m-d'), $windowEnd->format('Y-m-d'));

        // Brownout pauses: every appliance stops accruing for exactly the time
        // the power was out, including the part of today already paused.
        $pauses = $this->pauses->intervals(
            $windowStart->format('Y-m-d') . ' 00:00:00',
            $windowEnd->format('Y-m-d') . ' 23:59:59'
        );

        $result = [
            'period_start' => $windowStart->format('Y-m-d'),
            'period_end' => $windowEnd->format('Y-m-d'),
            'total_kwh' => 0.0,
            'total_cost' => 0.0,
            'rate_per_kwh' => $ratePerKwh,
            'tariff_segments' => $segments,
            'appliances' => [],
            // Wall-clock days the window lost to brownouts. Per-appliance rows
            // carry their own share (an appliance added later loses less), so
            // summing the rows would count the same outage once per appliance.
            'paused_days' => round($this->pausedSeconds(
                $pauses,
                (int) strtotime($windowStart->format('Y-m-d') . ' 00:00:00'),
                $windowEnd->format('Y-m-d') === $todayKey
                    ? $now->getTimestamp()
                    : (int) strtotime($windowEnd->format('Y-m-d') . ' 23:59:59') + 1
            ) / 86400, 4),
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

            $dailyKwh = CalculationService::dailyKwh(
                (int) $appliance['quantity'],
                (float) $appliance['wattage'],
                (float) $appliance['daily_operating_hours']
            );
            $priced = $this->priceAcross(
                $dailyKwh,
                $accrual['from'],
                $accrual['to'],
                $segments,
                $todayKey,
                $lastDayFraction,
                $pauses,
                $now
            );
            $kwh = $priced['kwh'];

            $result['appliances'][] = [
                'id' => (int) $appliance['id'],
                'name' => (string) $appliance['name'],
                'campus_id' => (int) ($appliance['campus_id'] ?? 0),
                'campus_name' => (string) ($appliance['campus_name'] ?? ''),
                'office_id' => (int) ($appliance['office_id'] ?? 0),
                'office_name' => (string) ($appliance['office_name'] ?? ''),
                'daily_kwh' => round($dailyKwh, 4),
                // The dates this appliance actually accrued over in the period.
                'accrual_from' => $accrual['from'],
                'accrual_to' => $accrual['to'],
                'total_kwh' => round($kwh, 4),
                'total_cost' => round($priced['cost'], 2),
                // Days removed from this period by a brownout pause.
                'paused_days' => round($priced['paused_days'], 4),
                // What this appliance averaged over its own accrual days, which
                // differs from the closing rate when a change fell inside them.
                'rate_per_kwh' => $kwh > 0 ? round($priced['cost'] / $kwh, 4) : $ratePerKwh,
            ];

            $result['total_kwh'] += $kwh;
            $result['total_cost'] += $priced['cost'];
        }

        // The headline rate is the effective average paid across the window;
        // `tariff_segments` holds the per-day values behind it.
        $result['rate_per_kwh'] = $result['total_kwh'] > 0
            ? round($result['total_cost'] / $result['total_kwh'], 4)
            : round($ratePerKwh, 4);

        $result['total_kwh'] = round($result['total_kwh'], 4);
        $result['total_cost'] = round($result['total_cost'], 2);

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
     * Split a window at every rate change.
     *
     * A change takes effect on its effective date, so the day before it still
     * belongs to the previous segment. Each segment is priced by the rate in
     * force on its own first day; later effective dates are never consulted for
     * earlier days, which is what keeps a mid-window change from repricing the
     * part of the window that came before it.
     *
     * @return array<int, array{from: string, to: string, rate_per_kwh: float}>
     */
    private function tariffSegments(string $windowStart, string $windowEnd): array
    {
        $boundaries = $this->rates->effectiveDatesBetween($windowStart, $windowEnd);
        $boundaries = array_values(array_unique($boundaries));
        sort($boundaries);

        $segments = [];
        $cursor = new DateTimeImmutable($windowStart);
        $end = new DateTimeImmutable($windowEnd);

        foreach ($boundaries as $boundary) {
            $startsOn = new DateTimeImmutable($boundary);
            if ($startsOn <= $cursor || $startsOn > $end) {
                continue;
            }

            $segments[] = $this->tariff($cursor, $startsOn->modify('-1 day'));
            $cursor = $startsOn;
        }

        if ($cursor <= $end) {
            $segments[] = $this->tariff($cursor, $end);
        }

        // A boundary where the applicable rate did not actually change (an
        // effective date that predates every other rate, for instance) is not a
        // price change: fold it into its neighbour so the page never lists two
        // segments quoting the same rate.
        $merged = [];
        foreach ($segments as $segment) {
            $last = $merged === [] ? null : $merged[count($merged) - 1];
            if (
                $last !== null
                && $last['rate_per_kwh'] == $segment['rate_per_kwh']
            ) {
                $merged[count($merged) - 1]['to'] = $segment['to'];
                continue;
            }

            $merged[] = $segment;
        }

        return $merged;
    }

    /**
     * The rate in force on a segment's first day.
     *
     * @return array{from: string, to: string, rate_per_kwh: float}
     */
    private function tariff(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $key = $from->format('Y-m-d');
        $rate = $this->rates->applicableOn($key);

        return [
            'from' => $key,
            'to' => $to->format('Y-m-d'),
            'rate_per_kwh' => (float) ($rate['rate_per_kwh'] ?? 0.0),
        ];
    }

    /**
     * Cost for a daily consumption figure spread over an appliance's accrual
     * window, each day priced with its segment's rate. kWh itself is
     * rate-independent, so the total is unchanged by the split; only the money
     * moves.
     *
     * @param array<int, array{from: string, to: string, rate_per_kwh: float}> $segments
     * @param array<int, array{start: int, end: int}> $pauses
     * @return array{kwh: float, cost: float, paused_days: float}
     */
    private function priceAcross(
        float $dailyKwh,
        string $from,
        string $to,
        array $segments,
        string $todayKey,
        float $lastDayFraction,
        array $pauses,
        DateTimeImmutable $now
    ): array {
        $kwh = 0.0;
        $cost = 0.0;
        $pausedDays = 0.0;

        foreach ($segments as $segment) {
            $startsOn = $from > $segment['from'] ? $from : $segment['from'];
            $endsOn = $to < $segment['to'] ? $to : $segment['to'];
            if ($startsOn > $endsOn) {
                continue;
            }

            $days = $this->accruedDays(
                new DateTimeImmutable($startsOn),
                new DateTimeImmutable($endsOn),
                $endsOn === $todayKey ? $lastDayFraction : 1.0
            );

            // Paused time is wall-clock time: everything stops for the same
            // interval, whatever the appliance's daily hours are. The overlap
            // is clipped to this segment so a pause spanning several tariff
            // days is never counted twice.
            $paused = $this->pausedDaysInSegment($startsOn, $endsOn, $todayKey, $now, $pauses);
            $paused = min($paused, $days);
            $days -= $paused;
            $pausedDays += $paused;

            $segmentKwh = $dailyKwh * $days;
            $kwh += $segmentKwh;
            $cost += $segmentKwh * $segment['rate_per_kwh'];
        }

        return ['kwh' => $kwh, 'cost' => $cost, 'paused_days' => $pausedDays];
    }

    /**
     * Days a set of pause intervals removed from one tariff segment. The
     * interval is clipped to the segment's accrual time: whole days, and only
     * up to "now" for the segment that contains today.
     *
     * @param array<int, array{start: int, end: int}> $pauses
     */
    private function pausedDaysInSegment(
        string $from,
        string $to,
        string $todayKey,
        DateTimeImmutable $now,
        array $pauses
    ): float {
        $startTs = (float) strtotime($from . ' 00:00:00');
        $endTs = $to === $todayKey
            ? (float) $now->getTimestamp() + ((float) $now->format('u') / 1000000)
            : (float) strtotime($to . ' 23:59:59') + 1;

        if ($endTs <= $startTs) {
            return 0.0;
        }

        return $this->pausedSeconds($pauses, $startTs, $endTs) / 86400;
    }

    /**
     * Paused days inside an inclusive date range. The month close uses this so
     * a brownout is never added back into a finished month's snapshot.
     */
    public function pausedDaysBetween(string $from, string $to): float
    {
        $startTs = (int) strtotime($from . ' 00:00:00');
        $endTs = (int) strtotime($to . ' 23:59:59') + 1;

        if ($endTs <= $startTs) {
            return 0.0;
        }

        $pauses = $this->pauses->intervals($from . ' 00:00:00', $to . ' 23:59:59');

        return $this->pausedSeconds($pauses, $startTs, $endTs) / 86400;
    }

    /**
     * Overlap of pause intervals with [$startTs, $endTs), in seconds.
     *
     * @param array<int, array{start: int, end: int}> $pauses
     */
    private function pausedSeconds(array $pauses, float $startTs, float $endTs): float
    {
        $seconds = 0.0;

        foreach ($pauses as $pause) {
            $from = max($startTs, (float) $pause['start']);
            $to = min($endTs, (float) $pause['end']);
            if ($to > $from) {
                $seconds += $to - $from;
            }
        }

        return $seconds;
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
