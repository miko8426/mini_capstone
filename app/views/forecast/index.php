<?php
use App\Helpers\View;

$json = static fn ($data): string => json_encode($data, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]';
$monthLabel = static function (string $month): string {
    $date = DateTimeImmutable::createFromFormat('!Y-m', $month);

    return $date instanceof DateTimeImmutable ? $date->format('M Y') : $month;
};
$signed = static function (?float $value, string $suffix = '%'): string {
    if ($value === null) {
        return '—';
    }
    $sign = $value > 0 ? '+' : ($value < 0 ? '-' : '');

    return $sign . number_format(abs($value), 2) . $suffix;
};

$growthRate = $growthRate ?? null;
$startMonth = $startMonth ?? null;
$historyStart = $historyStart ?? null;
$historyEnd = $historyEnd ?? null;
$firstProjection = $forecast[0] ?? null;

// History and projection share one table and one chart so the trend the
// figures came from is visible next to what was read off it.
$rows = [];
$previousKwh = null;
foreach ($history as $row) {
    $kwh = (float) $row['total_kwh'];
    $change = $previousKwh !== null && $previousKwh > 0.0 ? ($kwh - $previousKwh) / $previousKwh * 100 : null;
    $rows[] = ['month' => (string) $row['month'], 'basis' => 'Recorded', 'kwh' => $kwh, 'cost' => (float) $row['total_cost'], 'change' => $change];
    $previousKwh = $kwh;
}
foreach ($forecast as $row) {
    $kwh = (float) $row['total_kwh'];
    $change = $previousKwh !== null && $previousKwh > 0.0 ? ($kwh - $previousKwh) / $previousKwh * 100 : null;
    $rows[] = ['month' => (string) $row['month'], 'basis' => 'Projected', 'kwh' => $kwh, 'cost' => (float) $row['total_cost'], 'change' => $change];
    $previousKwh = $kwh;
}

$historyKwh = array_map(static fn (array $row): float => round((float) $row['total_kwh'], 2), $history);
$historyCost = array_map(static fn (array $row): float => round((float) $row['total_cost'], 2), $history);
$forecastKwh = array_map(static fn (array $row): float => round((float) $row['total_kwh'], 2), $forecast);
$forecastCost = array_map(static fn (array $row): float => round((float) $row['total_cost'], 2), $forecast);
$labels = array_merge(array_column($history, 'month'), array_column($forecast, 'month'));

// The dashed series starts on the last recorded point so the projection joins
// the history instead of floating beside it.
$connect = static function (array $historySeries, array $forecastSeries): array {
    if ($historySeries === []) {
        return $forecastSeries;
    }

    return array_merge(
        array_fill(0, count($historySeries) - 1, null),
        [$historySeries[count($historySeries) - 1]],
        $forecastSeries
    );
};
$pad = static fn (array $series, int $length): array => array_merge($series, array_fill(0, max(0, $length - count($series)), null));

$chartData = [
    'labels' => $labels,
    'kwhHistory' => $pad($historyKwh, count($labels)),
    'kwhForecast' => $connect($historyKwh, $forecastKwh),
    'costHistory' => $pad($historyCost, count($labels)),
    'costForecast' => $connect($historyCost, $forecastCost),
];
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
    <div>
        <h5 class="mb-1">Consumption Forecast</h5>
        <p class="text-muted mb-0">A straight-line projection from recorded monthly totals<?= $startMonth !== null ? ', starting ' . View::e($monthLabel($startMonth)) : '' ?>. Planning aid only — it extends the recorded trend and does not model weather, enrolment or new equipment.</p>
    </div>
    <a class="btn btn-outline-success" href="/analytics"><i class="bi bi-graph-up me-1"></i>Analytics</a>
</div>

<form class="card card-body mb-4" method="get" action="/forecast">
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="forecastCampus">Campus</label>
            <select name="campus_id" class="form-select" id="forecastCampus">
                <option value="">All campuses</option>
                <?php foreach ($campuses as $campus): ?>
                    <option value="<?= (int) $campus['id'] ?>" <?= (int) $filters['campus_id'] === (int) $campus['id'] ? 'selected' : '' ?>><?= View::e($campus['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label small text-muted mb-1" for="forecastOffice">Office</label>
            <select name="office_id" class="form-select" id="forecastOffice">
                <option value="">All offices</option>
                <?php foreach ($offices as $office): ?>
                    <option value="<?= (int) $office['id'] ?>" data-campus="<?= (int) $office['campus_id'] ?>" <?= (int) $filters['office_id'] === (int) $office['id'] ? 'selected' : '' ?>><?= View::e($office['name']) ?> (<?= View::e($office['campus_name']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small text-muted mb-1" for="forecastHorizon">Horizon</label>
            <select name="horizon" class="form-select" id="forecastHorizon">
                <?php foreach ($horizons as $option): ?>
                    <option value="<?= (int) $option ?>" <?= $horizon === (int) $option ? 'selected' : '' ?>><?= (int) $option ?> months</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-auto">
            <button class="btn btn-outline-success"><i class="bi bi-funnel me-1"></i>Apply filters</button>
            <a href="/forecast" class="btn btn-outline-secondary">Reset</a>
        </div>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const campus = document.getElementById('forecastCampus');
    const office = document.getElementById('forecastOffice');
    const filterOffices = () => {
        if (!campus || !office) return;
        const campusId = campus.value;
        Array.from(office.options).forEach((opt) => {
            if (!opt.value) return;
            const matches = !campusId || opt.dataset.campus === campusId;
            opt.hidden = !matches;
            opt.disabled = !matches;
        });
        const currentOpt = office.selectedOptions[0];
        if (currentOpt && currentOpt.value && campusId && currentOpt.dataset.campus !== campusId) {
            office.value = '';
        }
    };
    campus?.addEventListener('change', () => {
        office.value = '';
        filterOffices();
    });
    filterOffices();
});
</script>

<?php if ($history === []): ?>
    <div class="card"><div class="card-body text-center text-muted py-5">
        <i class="bi bi-graph-up-arrow fs-1 d-block mb-2"></i>
        Forecasting needs recorded monthly consumption to project from, and there are no recorded snapshots for this scope yet.
        Record usage or close a month to build a history.
    </div></div>
<?php else: ?>
    <div class="row g-3 mb-4">
        <?php if ($firstProjection !== null): ?>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="card-body">
                <h6 class="text-muted mb-1">Projected — <?= View::e($monthLabel((string) $firstProjection['month'])) ?></h6>
                <h4 class="mb-0"><?= number_format((float) $firstProjection['total_kwh'], 2) ?> kWh</h4>
                <div class="text-muted small mt-1">PHP <?= number_format((float) $firstProjection['total_cost'], 2) ?></div>
            </div></div></div>
            <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="card-body">
                <h6 class="text-muted mb-1">Projected over <?= (int) $horizon ?> months</h6>
                <h4 class="mb-0"><?= number_format((float) $projectedKwh, 2) ?> kWh</h4>
                <div class="text-muted small mt-1">PHP <?= number_format((float) $projectedCost, 2) ?></div>
            </div></div></div>
        <?php endif; ?>
        <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="card-body">
            <h6 class="text-muted mb-1">Monthly trend</h6>
            <h4 class="mb-0"><?= View::e($signed($growthRate)) ?></h4>
            <div class="text-muted small mt-1">per month, against the average recorded month</div>
        </div></div></div>
        <div class="col-sm-6 col-xl-3"><div class="card stat-card"><div class="card-body">
            <h6 class="text-muted mb-1">Recorded months used</h6>
            <h4 class="mb-0"><?= (int) $monthsUsed ?></h4>
            <div class="text-muted small mt-1">
                <?= $historyStart !== null && $historyEnd !== null ? View::e($monthLabel((string) $historyStart)) . ' – ' . View::e($monthLabel((string) $historyEnd)) : 'No history' ?>
            </div>
        </div></div></div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="fw-semibold">Recorded and projected consumption</span>
            <span class="text-muted small">Solid line: recorded · dashed line: projected</span>
        </div>
        <div class="card-body" style="height:340px"><canvas id="forecastChart"></canvas></div>
    </div>

    <div class="card mb-4">
        <div class="card-header bg-white fw-semibold">Month by month</div>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr>
                    <th>Month</th><th>Basis</th><th class="text-end">Consumption (kWh)</th>
                    <th class="text-end">Cost (PHP)</th><th class="text-end">Change in kWh</th>
                </tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= View::e($monthLabel($row['month'])) ?></td>
                        <td><span class="badge <?= $row['basis'] === 'Recorded' ? 'text-bg-secondary' : 'text-bg-success' ?>"><?= View::e($row['basis']) ?></span></td>
                        <td class="text-end"><?= number_format($row['kwh'], 2) ?></td>
                        <td class="text-end"><?= number_format($row['cost'], 2) ?></td>
                        <td class="text-end"><?= View::e($signed($row['change'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header bg-white fw-semibold">How this forecast is calculated</div>
        <div class="card-body">
            <p class="mb-2">A straight line is fitted by least squares to the monthly kWh totals of the last <?= (int) $monthsUsed ?> recorded month<?= (int) $monthsUsed === 1 ? '' : 's' ?>, and each future month is read off that line. Cost is projected the same way from the recorded monthly cost. A month without a recorded total contributes no point, and a projection that would fall below zero is shown as zero.</p>
            <p class="text-muted small mb-0">
                Recorded history: <?= $historyStart !== null && $historyEnd !== null ? View::e($monthLabel((string) $historyStart)) . ' to ' . View::e($monthLabel((string) $historyEnd)) : '—' ?>.
                <?php if ($startMonth !== null): ?>Projection starts <?= View::e($monthLabel($startMonth)) ?>.<?php endif; ?>
                <?php if ((int) $monthsUsed === 1): ?>Only one month is recorded, so the projection is flat.<?php endif; ?>
            </p>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const canvas = document.getElementById('forecastChart');
        if (!canvas) return;
        const data = <?= $json($chartData) ?>;
        const palette = {kwh: '#2d5a27', kwhForecast: '#50c878', cost: '#0f766e', costForecast: '#84cc16'};
        const peso = (value) => 'PHP ' + Number(value).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const kwh = (value) => Number(value).toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' kWh';

        new Chart(canvas, {
            type: 'line',
            data: {
                labels: data.labels,
                datasets: [
                    {label: 'kWh (recorded)', data: data.kwhHistory, borderColor: palette.kwh, backgroundColor: 'rgba(45,90,39,0.12)', fill: true, tension: 0.25, pointRadius: 2, spanGaps: false, yAxisID: 'y'},
                    {label: 'kWh (projected)', data: data.kwhForecast, borderColor: palette.kwhForecast, backgroundColor: 'transparent', borderDash: [6, 4], tension: 0.25, pointRadius: 2, spanGaps: false, yAxisID: 'y'},
                    {label: 'Cost (recorded)', data: data.costHistory, borderColor: palette.cost, backgroundColor: 'transparent', tension: 0.25, pointRadius: 2, spanGaps: false, yAxisID: 'y1'},
                    {label: 'Cost (projected)', data: data.costForecast, borderColor: palette.costForecast, backgroundColor: 'transparent', borderDash: [6, 4], tension: 0.25, pointRadius: 2, spanGaps: false, yAxisID: 'y1'},
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {mode: 'index', intersect: false},
                plugins: {
                    tooltip: {callbacks: {label: (ctx) => ' ' + ctx.dataset.label + ': ' + (ctx.dataset.yAxisID === 'y1' ? peso(ctx.parsed.y) : kwh(ctx.parsed.y))}},
                },
                scales: {
                    y: {beginAtZero: true, title: {display: true, text: 'kWh'}},
                    y1: {beginAtZero: true, position: 'right', grid: {drawOnChartArea: false}, title: {display: true, text: 'PHP'}},
                },
            },
        });
    });
    </script>
<?php endif; ?>
