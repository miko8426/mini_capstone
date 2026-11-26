<?php
/**
 * Recorded vs estimated banner, shared by the Dashboard, Analytics and History.
 *
 * The figures arrive ready to format from App\Services\MonthlyBasisService,
 * which returns null unless the month has recorded usage and something to
 * project. Its locals are prefixed so requiring this partial cannot clobber the
 * page's own $records, $estimate or $totals.
 *
 * @var array{month: string, records: int,
 *            recorded: array{total_kwh: float, total_cost: float, total_co2: float},
 *            estimate: array{period_start: string, period_end: string,
 *                            kwh: float, cost: float, co2: float}}|null $monthBasis
 */
use App\Helpers\View;

if (($monthBasis ?? null) === null) {
    return;
}

$basisMonthLabel = date('F Y', (int) strtotime($monthBasis['month'] . '-01'));
$basisRecords = (int) $monthBasis['records'];
$basisRecorded = $monthBasis['recorded'];
$basisProjected = $monthBasis['estimate'];
?>
<div class="alert alert-warning mb-3">
    <div class="d-flex gap-2 align-items-start">
        <i class="bi bi-exclamation-triangle-fill mt-1"></i>
        <div>
            <strong><?= View::e($basisMonthLabel) ?> has recorded usage and an estimate. They are not the same measurement.</strong>
            <div class="small mt-1">
                <strong>Recorded</strong> — <?= number_format($basisRecords) ?> saved snapshot<?= $basisRecords === 1 ? '' : 's' ?> for <?= View::e($basisMonthLabel) ?>:
                <?= number_format((float) $basisRecorded['total_kwh'], 2) ?> kWh ·
                PHP <?= number_format((float) $basisRecorded['total_cost'], 2) ?> ·
                <?= number_format((float) $basisRecorded['total_co2'], 2) ?> kg CO2e.
                This is logged usage only, and History/Analytics report it when the selected dates cover those snapshots.
            </div>
            <div class="small mt-1">
                <strong>Estimated month to date</strong> — every appliance in the inventory, from <?= View::e($basisProjected['period_start']) ?> through <?= View::e($basisProjected['period_end']) ?> (accrual stops on the day an appliance was retired), today up to now:
                <?= number_format((float) $basisProjected['kwh'], 3) ?> kWh ·
                PHP <?= number_format((float) $basisProjected['cost'], 2) ?> ·
                <?= number_format((float) $basisProjected['co2'], 3) ?> kg CO2e.
                This is the projection the Dashboard cards tick.
            </div>
        </div>
    </div>
</div>
