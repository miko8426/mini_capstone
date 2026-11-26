<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ConsumptionSnapshot;

/**
 * The recorded-vs-estimated split for the current month.
 *
 * A month can have both figures and they measure different things: the recorded
 * total only covers what someone logged, while the estimate projects every
 * active appliance up to the current second. The Dashboard, Analytics and
 * History all report that open month, so this service is the single place that
 * decides whether there is anything to contrast and in which shape the pages
 * receive it.
 */
class MonthlyBasisService
{
    private ConsumptionSnapshot $snapshots;
    private ApplianceEstimateService $estimates;

    public function __construct(?ConsumptionSnapshot $snapshots = null, ?ApplianceEstimateService $estimates = null)
    {
        $this->snapshots = $snapshots ?? new ConsumptionSnapshot();
        $this->estimates = $estimates ?? new ApplianceEstimateService();
    }

    /**
     * Both bases for the open month: what was recorded, and what the active
     * inventory projects to. Null when the month has nothing to contrast, i.e.
     * no recorded snapshot or nothing to project.
     *
     * @param array<string, mixed> $filters Scope or selection (campus_id, office_id, ...).
     * @param array<string, mixed>|null $estimate Already computed `live()` result, to avoid repeating the projection.
     * @return array{month: string, records: int,
     *               recorded: array{total_kwh: float, total_cost: float, total_co2: float},
     *               estimate: array{period_start: string, period_end: string,
     *                               kwh: float, cost: float, co2: float}}|null
     */
    public function summary(array $filters = [], ?array $estimate = null): ?array
    {
        $month = date('Y-m');
        $recorded = $this->snapshots->monthlyTotals($filters, $month);
        if ($recorded['records'] < 1) {
            return null;
        }

        $estimate ??= $this->estimates->live($filters);
        if ((float) $estimate['kwh'] <= 0.0) {
            return null;
        }

        return [
            'month' => $month,
            'records' => $recorded['records'],
            'recorded' => [
                'total_kwh' => $recorded['total_kwh'],
                'total_cost' => $recorded['total_cost'],
                'total_co2' => $recorded['total_co2'],
            ],
            'estimate' => [
                'period_start' => (string) $estimate['period_start'],
                'period_end' => (string) $estimate['period_end'],
                'kwh' => (float) $estimate['kwh'],
                'cost' => (float) $estimate['cost'],
                'co2' => (float) $estimate['co2'],
            ],
        ];
    }
}
