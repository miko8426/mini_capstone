<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;

/**
 * Straight-line consumption forecast from recorded monthly totals.
 *
 * The recorded months are fitted with least squares (they are the only data
 * the system holds about the past), and each future month is read off that
 * line. Months without a recorded total simply do not contribute a point; no
 * figure is invented for them. A projection that falls below zero is reported
 * as zero, because negative consumption does not exist.
 *
 * This is a planning aid, not a measurement: it extends the recorded trend and
 * does not model weather, enrolment, new equipment or tariff changes.
 */
class ForecastService
{
    /** How many recorded months may feed the fit. */
    public const MAX_HISTORY = 12;

    /** Horizons the page offers, in months. */
    public const HORIZONS = [3, 6, 12];

    /**
     * @param array<int, array<string, mixed>> $rows monthlyTrend() rows (month, total_kwh, total_cost)
     * @param int $horizon number of months to project; anything outside HORIZONS falls back to 6
     * @param string|null $startMonth first month to project (YYYY-MM); defaults to the month after the last record
     * @return array{
     *     history: array<int, array{month: string, total_kwh: float, total_cost: float}>,
     *     forecast: array<int, array{month: string, total_kwh: float, total_cost: float}>,
     *     months_used: int,
     *     slope_kwh: float,
     *     growth_rate: float|null,
     *     total_kwh: float,
     *     total_cost: float,
     *     start_month: string|null,
     *     history_start: string|null,
     *     history_end: string|null
     * }
     */
    public function forecast(array $rows, int $horizon = 6, ?string $startMonth = null): array
    {
        $history = $this->normaliseHistory($rows);
        $horizon = in_array($horizon, self::HORIZONS, true) ? $horizon : 6;

        $empty = [
            'history' => [],
            'forecast' => [],
            'months_used' => 0,
            'slope_kwh' => 0.0,
            'growth_rate' => null,
            'total_kwh' => 0.0,
            'total_cost' => 0.0,
            'start_month' => null,
            'history_start' => null,
            'history_end' => null,
        ];

        if ($history === []) {
            return $empty;
        }

        $origin = $history[0]['month'];
        $x = [];
        $kwh = [];
        $cost = [];
        foreach ($history as $row) {
            $x[] = $this->monthIndex($row['month'], $origin);
            $kwh[] = $row['total_kwh'];
            $cost[] = $row['total_cost'];
        }

        [$kwhAtOrigin, $kwhSlope] = $this->fit($x, $kwh);
        [$costAtOrigin, $costSlope] = $this->fit($x, $cost);

        // The projection never rewrites a recorded month: it starts with the
        // month after the latest record, or later when the caller asks for the
        // current month onward.
        $lastRecorded = $history[count($history) - 1]['month'];
        $afterHistory = $this->addMonths($lastRecorded, 1);
        $requested = $startMonth !== null ? $this->normaliseMonth($startMonth) : null;
        $start = $requested !== null && $requested > $afterHistory ? $requested : $afterHistory;

        $forecast = [];
        for ($step = 0; $step < $horizon; $step++) {
            $month = $this->addMonths($start, $step);
            $index = $this->monthIndex($month, $origin);
            $forecast[] = [
                'month' => $month,
                'total_kwh' => round(max(0.0, $kwhAtOrigin + $kwhSlope * $index), 2),
                'total_cost' => round(max(0.0, $costAtOrigin + $costSlope * $index), 2),
            ];
        }

        $totalKwh = 0.0;
        $totalCost = 0.0;
        foreach ($forecast as $row) {
            $totalKwh += $row['total_kwh'];
            $totalCost += $row['total_cost'];
        }

        $meanKwh = array_sum($kwh) / count($kwh);

        return [
            'history' => $history,
            'forecast' => $forecast,
            'months_used' => count($history),
            'slope_kwh' => round($kwhSlope, 2),
            // Change per month as a share of the average recorded month. A
            // single month gives the fit nothing to compare, so it has no rate.
            'growth_rate' => count($kwh) > 1 && $meanKwh > 0.0 ? round($kwhSlope / $meanKwh * 100, 2) : null,
            'total_kwh' => round($totalKwh, 2),
            'total_cost' => round($totalCost, 2),
            'start_month' => $start,
            'history_start' => $history[0]['month'],
            'history_end' => $lastRecorded,
        ];
    }

    /**
     * Keep only well-formed months, one row per month (duplicates are summed),
     * in calendar order, limited to the most recent MAX_HISTORY months.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array{month: string, total_kwh: float, total_cost: float}>
     */
    private function normaliseHistory(array $rows): array
    {
        $months = [];

        foreach ($rows as $row) {
            $month = $this->normaliseMonth((string) ($row['month'] ?? ''));
            if ($month === null) {
                continue;
            }

            if (!isset($months[$month])) {
                $months[$month] = ['month' => $month, 'total_kwh' => 0.0, 'total_cost' => 0.0];
            }

            $months[$month]['total_kwh'] += max(0.0, (float) ($row['total_kwh'] ?? 0));
            $months[$month]['total_cost'] += max(0.0, (float) ($row['total_cost'] ?? 0));
        }

        ksort($months);
        $months = array_slice(array_values($months), -self::MAX_HISTORY);

        foreach ($months as &$month) {
            $month['total_kwh'] = round($month['total_kwh'], 2);
            $month['total_cost'] = round($month['total_cost'], 2);
        }
        unset($month);

        return $months;
    }

    /**
     * Least-squares fit of y against x: returns [value at x = 0, slope].
     *
     * @param array<int, int> $x
     * @param array<int, float> $y
     * @return array{0: float, 1: float}
     */
    private function fit(array $x, array $y): array
    {
        $count = count($x);
        if ($count === 0) {
            return [0.0, 0.0];
        }
        if ($count === 1) {
            return [(float) $y[0], 0.0];
        }

        $sumX = 0.0;
        $sumY = 0.0;
        $sumXY = 0.0;
        $sumXX = 0.0;

        for ($i = 0; $i < $count; $i++) {
            $sumX += $x[$i];
            $sumY += $y[$i];
            $sumXY += $x[$i] * $y[$i];
            $sumXX += $x[$i] * $x[$i];
        }

        $denominator = $count * $sumXX - $sumX * $sumX;
        if (abs($denominator) < 1e-9) {
            return [$sumY / $count, 0.0];
        }

        $slope = ($count * $sumXY - $sumX * $sumY) / $denominator;

        return [($sumY - $slope * $sumX) / $count, $slope];
    }

    private function normaliseMonth(string $month): ?string
    {
        $month = trim($month);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m', $month);

        return $date instanceof DateTimeImmutable && $date->format('Y-m') === $month ? $month : null;
    }

    private function addMonths(string $month, int $offset): string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m', $month)
            ?: new DateTimeImmutable('first day of this month');

        return $date->modify(($offset >= 0 ? '+' : '') . $offset . ' months')->format('Y-m');
    }

    /**
     * Whole months between two YYYY-MM keys, so gaps in the recorded history
     * still place later months at their true distance on the trend line.
     */
    private function monthIndex(string $month, string $origin): int
    {
        $to = DateTimeImmutable::createFromFormat('!Y-m', $month) ?: new DateTimeImmutable($month . '-01');
        $from = DateTimeImmutable::createFromFormat('!Y-m', $origin) ?: new DateTimeImmutable($origin . '-01');

        return ((int) $to->format('Y') - (int) $from->format('Y')) * 12
            + ((int) $to->format('m') - (int) $from->format('m'));
    }
}
