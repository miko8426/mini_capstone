<?php

use App\Helpers\View;

/**
 * A4 report sheet for one filtered period.
 *
 * @var array<string, mixed> $report
 */
$basisBadge = match ((string) $report['basis']) {
    'recorded' => 'success',
    'estimated' => 'warning',
    default => 'secondary',
};
$basisLabel = (string) $report['basis_label'];
$rowBasis = match ((string) $report['basis']) {
    'recorded' => 'Recorded',
    'estimated' => 'Estimated',
    default => 'None',
};
$amount = static fn (float $value, int $decimals = 2): string => number_format($value, $decimals);
$snapshots = (int) $report['snapshots'];
$emptyCampus = $report['campuses'] === [];
$emptyOffice = $report['offices'] === [];
?>
<style>
    @page { size: A4; margin: 14mm; }

    .report-sheet {
        max-width: 190mm; margin: 0 auto; background: #fff; color: #212529;
        border: 1px solid #dee2e6; border-radius: 0.5rem; padding: 1.5rem 1.75rem;
    }
    .report-sheet h4, .report-sheet h6 { color: #2d5a27; }
    .report-meta { font-size: 0.85rem; }
    .report-basis { background: #f8f9fa; }
    .report-sheet .table { font-size: 0.88rem; }
    .report-sheet .table th { font-weight: 600; }

    @media print {
        body { background: #fff; }
        .report-sheet {
            max-width: none; margin: 0; padding: 0; border: 0; border-radius: 0;
        }
        .report-sheet .table { font-size: 9pt; }
        .report-sheet .table thead { display: table-header-group; }
        .report-sheet .table tr { break-inside: avoid; }
        .report-sheet header, .report-basis { break-inside: avoid; }
        /* Never clip the right-hand columns on paper: an overflow container
           prints as a scroll box, so let the table use the full sheet width. */
        .report-sheet .table-responsive { overflow: visible !important; }
        .report-basis { background: #fff !important; border-color: #6c757d !important; }
        .report-basis .badge { border: 1px solid #6c757d; color: #000 !important; background: #fff !important; }
        a[href] { color: inherit; text-decoration: none; }
    }
</style>

<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3 d-print-none">
    <div>
        <h5 class="mb-1">Period consumption report</h5>
        <p class="text-muted mb-0">The filtered period on one A4 page: totals with the basis they were measured on, per-campus and per-office breakdown, and the snapshot count.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="/analytics?<?= View::e($report['query']) ?>"><i class="bi bi-graph-up me-1"></i>Analytics</a>
        <a class="btn btn-outline-success" href="/reports/period.csv?<?= View::e($report['query']) ?>"><i class="bi bi-filetype-csv me-1"></i>Export CSV</a>
        <button class="btn btn-success" type="button" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button>
    </div>
</div>

<div class="report-sheet">
    <header class="d-flex flex-wrap justify-content-between align-items-start gap-3 border-bottom pb-3 mb-4">
        <div>
            <div class="text-uppercase report-meta text-muted">Eco Metrics · CHMSU energy monitoring</div>
            <h4 class="mb-1">Period consumption report</h4>
            <div class="report-meta"><?= View::e($report['period_text']) ?></div>
            <div class="report-meta text-muted"><?= View::e($report['filter_text']) ?></div>
        </div>
        <div class="report-meta text-muted text-end">
            <div>Generated <?= View::e($report['generated_at']) ?></div>
            <div>By <?= View::e($report['generated_by']) ?></div>
        </div>
    </header>

    <div class="report-basis border rounded p-3 mb-4 report-block">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="badge text-bg-<?= $basisBadge ?>">Basis</span>
            <strong><?= View::e($basisLabel) ?></strong>
            <span class="report-meta text-muted">
                <?= number_format($snapshots) ?> snapshot<?= $snapshots === 1 ? '' : 's' ?> in period
                <?php if ((string) $report['basis'] === 'estimated'): ?>
                    · <?= number_format((int) $report['appliances']) ?> appliance<?= (int) $report['appliances'] === 1 ? '' : 's' ?> counted
                <?php endif; ?>
            </span>
        </div>
        <p class="mb-0 report-meta"><?= View::e($report['basis_note']) ?></p>
        <?php if ($report['skipped'] !== []): ?>
            <p class="mb-0 report-meta text-muted">
                <?= count($report['skipped']) ?> appliance<?= count($report['skipped']) === 1 ? '' : 's' ?> left out because its dates are unknown:
                <?= View::e(implode(', ', array_map(static fn (array $row): string => (string) $row['name'], $report['skipped']))) ?>.
            </p>
        <?php endif; ?>
    </div>

    <section class="report-block mb-4">
        <h6 class="fw-semibold mb-2">Totals</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead class="table-light">
                    <tr><th>Metric</th><th class="text-end">Value</th><th>Basis</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Electricity consumption</td>
                        <td class="text-end"><?= $amount((float) $report['totals']['total_kwh']) ?> kWh</td>
                        <td><?= View::e($basisLabel) ?></td>
                    </tr>
                    <tr>
                        <td>Electricity cost</td>
                        <td class="text-end">PHP <?= $amount((float) $report['totals']['total_cost']) ?></td>
                        <td><?= View::e($basisLabel) ?></td>
                    </tr>
                    <tr>
                        <td>Carbon emissions</td>
                        <td class="text-end"><?= $amount((float) $report['totals']['total_co2']) ?> kg CO2e</td>
                        <td><?= View::e($basisLabel) ?></td>
                    </tr>
                    <tr>
                        <td>Snapshots in period</td>
                        <td class="text-end"><?= number_format($snapshots) ?></td>
                        <td>Recorded</td>
                    </tr>
                    <?php if ((string) $report['basis'] === 'estimated'): ?>
                        <tr>
                            <td>Appliances counted</td>
                            <td class="text-end"><?= number_format((int) $report['appliances']) ?></td>
                            <td>Estimated</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="report-block mb-4">
        <h6 class="fw-semibold mb-2">Breakdown by campus</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Campus</th>
                        <th class="text-end">Consumption (kWh)</th>
                        <th class="text-end">Cost (PHP)</th>
                        <th class="text-end">Emissions (kg CO2e)</th>
                        <th class="text-end">Share of kWh</th>
                        <th>Basis</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($emptyCampus): ?>
                        <tr><td colspan="6" class="text-center text-muted">No campus figure falls inside this period.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($report['campuses'] as $row): ?>
                        <tr>
                            <td><?= View::e($row['name']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_kwh']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_cost']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_co2']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['share']) ?>%</td>
                            <td><?= View::e($rowBasis) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="report-block mb-4">
        <h6 class="fw-semibold mb-2">Breakdown by office</h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Office</th>
                        <th>Campus</th>
                        <th class="text-end">Consumption (kWh)</th>
                        <th class="text-end">Cost (PHP)</th>
                        <th class="text-end">Emissions (kg CO2e)</th>
                        <th class="text-end">Share of kWh</th>
                        <th>Basis</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($emptyOffice): ?>
                        <tr><td colspan="7" class="text-center text-muted">No office figure falls inside this period.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($report['offices'] as $row): ?>
                        <tr>
                            <td><?= View::e($row['name']) ?></td>
                            <td><?= View::e($row['campus_name']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_kwh']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_cost']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['total_co2']) ?></td>
                            <td class="text-end"><?= $amount((float) $row['share']) ?>%</td>
                            <td><?= View::e($rowBasis) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <footer class="border-top pt-2 report-meta text-muted">
        <div>Basis is stated per row: <strong>Recorded</strong> figures are immutable snapshots of filed usage, frozen with the rate and emission factor in force when they were written; <strong>Estimated</strong> figures are projected from the active appliance inventory. The two are never merged in a total.</div>
        <div class="mt-1">Eco Metrics · generated from the database at <?= View::e($report['generated_at']) ?> · period <?= View::e($report['from']) ?> to <?= View::e($report['to']) ?>.</div>
    </footer>
</div>
