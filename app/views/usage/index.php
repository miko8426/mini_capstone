<?php
use App\Helpers\View;

$today = new DateTimeImmutable('today');
$oldStart = $old['period_start'] ?? $today->format('Y-m-01');
$oldEnd = $old['period_end'] ?? $today->format('Y-m-t');
$rate = $rates['rate_per_kwh'] ?? null;
$selectedAppliance = (int) ($old['appliance_id'] ?? 0);

// Appliances are listed per campus so the dropdown reads as a short list of
// names instead of repeating the campus on every line.
$byCampus = [];
foreach ($appliances as $appliance) {
    $byCampus[(string) ($appliance['campus_name'] ?? '')][] = $appliance;
}
$looseOptions = $byCampus[''] ?? [];
unset($byCampus['']);

$optionMarkup = static function (array $appliance) use ($selectedAppliance): string {
    return sprintf(
        '<option value="%d" data-quantity="%d" data-wattage="%s" data-hours="%s"%s>%s</option>',
        (int) $appliance['id'],
        (int) $appliance['quantity'],
        View::e((string) $appliance['wattage']),
        View::e((string) $appliance['daily_operating_hours']),
        $selectedAppliance === (int) $appliance['id'] ? ' selected' : '',
        View::e($appliance['name'] . ' — ' . $appliance['office_name']
            . ' (' . $appliance['quantity'] . ' × ' . $appliance['wattage'] . 'W)')
    );
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h5 class="mb-1">Record Appliance Usage</h5>
        <p class="text-muted small mb-0">PHP performs the official calculation; the preview is for convenience only.</p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if (\App\Helpers\Auth::canManage()): ?>
            <a href="/appliances/import" class="btn btn-outline-secondary"><i class="bi bi-upload me-1"></i>Import monthly sheet</a>
        <?php endif; ?>
        <a href="/history" class="btn btn-outline-success"><i class="bi bi-clock-history me-1"></i>Usage history</a>
    </div>
</div>

<?php if ($errors !== []): ?>
    <div class="alert alert-danger">
        <strong>Please fix the following:</strong>
        <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?= View::e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex align-items-center gap-2">
                <i class="bi bi-plug text-success"></i>
                <span class="fw-semibold">Usage input</span>
            </div>
            <div class="card-body p-4">
                <?php if ($appliances === []): ?>
                    <div class="text-center text-muted py-5">
                        <i class="bi bi-plug fs-2 d-block mb-2"></i>
                        No active appliances are available in your scope.
                        <?php if (\App\Helpers\Auth::canManage()): ?><a href="/appliances/create">Add an appliance first.</a><?php endif; ?>
                    </div>
                <?php else: ?>
                <form method="post" action="/usage" id="usageForm">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">

                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="applianceSelect">Appliance</label>
                        <select class="form-select" name="appliance_id" id="applianceSelect" required>
                            <option value="">Select an appliance</option>
                            <?php foreach ($looseOptions as $appliance): ?>
                                <?= $optionMarkup($appliance) ?>
                            <?php endforeach; ?>
                            <?php foreach ($byCampus as $campusName => $campusAppliances): ?>
                                <optgroup label="<?= View::e($campusName) ?>">
                                    <?php foreach ($campusAppliances as $appliance): ?>
                                        <?= $optionMarkup($appliance) ?>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label fw-semibold" for="hoursInput">Hours / day</label>
                            <input type="number" step="0.01" min="0" max="24" class="form-control" name="hours_per_day"
                                   id="hoursInput" value="<?= View::e($old['hours_per_day'] ?? '') ?>" placeholder="e.g. 8">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label fw-semibold" for="daysPerWeekInput">Days / week</label>
                            <input type="number" step="0.5" min="1" max="7" class="form-control" name="days_per_week"
                                   id="daysPerWeekInput" value="<?= View::e($old['days_per_week'] ?? '5') ?>">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label fw-semibold" for="periodStart">Period start</label>
                            <input type="date" class="form-control" name="period_start" id="periodStart"
                                   value="<?= View::e($oldStart) ?>" required>
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label fw-semibold" for="periodEnd">Period end</label>
                            <input type="date" class="form-control" name="period_end" id="periodEnd"
                                   value="<?= View::e($oldEnd) ?>" required>
                        </div>
                    </div>

                    <div class="mt-3">
                        <label class="form-label fw-semibold" for="notesInput">Notes <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="text" class="form-control" id="notesInput" name="notes" maxlength="255"
                               value="<?= View::e($old['notes'] ?? '') ?>" placeholder="e.g. October meter reading">
                    </div>

                    <div class="d-flex flex-wrap gap-2 align-items-center mt-4 pt-3 border-top">
                        <button class="btn btn-success"><i class="bi bi-calculator me-1"></i>Calculate &amp; save</button>
                        <span class="text-muted small ms-auto">
                            Rate:
                            <strong class="text-dark"><?= $rate !== null ? 'PHP ' . rtrim(rtrim(number_format((float) $rate, 4), '0'), '.') . ' / kWh' : 'not configured' ?></strong>
                        </span>
                    </div>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-bottom py-3 d-flex align-items-center gap-2">
                <i class="bi bi-graph-up-arrow text-success"></i>
                <span class="fw-semibold">Live preview</span>
                <span class="badge text-bg-light border text-muted fw-normal ms-auto">not official</span>
            </div>
            <div class="card-body p-4">
                <div class="d-flex justify-content-between align-items-baseline py-2">
                    <span class="text-muted small">Daily consumption</span>
                    <span class="fw-semibold" id="previewDaily">— kWh</span>
                </div>
                <div class="d-flex justify-content-between align-items-baseline py-2 border-top">
                    <span class="text-muted small">Weekly consumption</span>
                    <span class="fw-semibold" id="previewWeekly">— kWh</span>
                </div>
                <div class="d-flex justify-content-between align-items-baseline py-2 border-top">
                    <span class="text-muted small">Period consumption</span>
                    <span class="fw-semibold" id="previewPeriod">— kWh</span>
                </div>
                <div class="d-flex justify-content-between align-items-baseline py-2 border-top">
                    <span class="text-muted small">Estimated cost</span>
                    <span class="fw-semibold text-success fs-5" id="previewCost">—</span>
                </div>
                <div class="bg-light rounded p-3 mt-3">
                    <div class="text-muted small">
                        <span class="fw-semibold text-dark">Formula</span>
                        (quantity × wattage × hours × days_per_week ÷ 7) ÷ 1000.
                        Period consumption uses the actual inclusive date range.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mt-4">
    <div class="card-header bg-white border-bottom py-3 d-flex align-items-center gap-2">
        <i class="bi bi-clock-history text-success"></i>
        <span class="fw-semibold">Recent recorded usage</span>
        <?php if ($recent !== []): ?>
            <span class="badge text-bg-light border text-muted fw-normal ms-auto"><?= number_format(count($recent)) ?> latest</span>
        <?php endif; ?>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr class="text-uppercase small text-muted">
                    <th class="ps-3">Period</th>
                    <th>Appliance</th>
                    <th>Office</th>
                    <th class="text-end">kWh</th>
                    <th class="text-end">Cost</th>
                    <th class="text-end pe-3"></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($recent === []): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No usage records yet. Recorded calculations will appear here.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $row): ?>
                <tr>
                    <td class="ps-3 text-nowrap"><?= View::e($row['period_start']) ?> to <?= View::e($row['period_end']) ?></td>
                    <td><?= View::e($row['appliance_name']) ?></td>
                    <td class="text-muted"><?= View::e($row['office_name']) ?></td>
                    <td class="text-end"><?= number_format((float) $row['total_kwh'], 2) ?></td>
                    <td class="text-end text-nowrap">PHP <?= number_format((float) $row['electricity_cost'], 2) ?></td>
                    <td class="text-end pe-3"><a class="btn btn-sm btn-outline-success" href="/history/<?= (int) $row['id'] ?>">View</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(() => {
    const rate = <?= json_encode($rate !== null ? (float) $rate : 0) ?>;
    const select = document.getElementById('applianceSelect');
    const hours = document.getElementById('hoursInput');
    const start = document.getElementById('periodStart');
    const end = document.getElementById('periodEnd');
    const daysPerWeekInput = document.getElementById('daysPerWeekInput');
    if (!select || !hours) return;

    const fmt = (value, digits = 2) => value.toLocaleString(undefined, {minimumFractionDigits: digits, maximumFractionDigits: digits});

    function update() {
        const option = select.selectedOptions[0];
        if (!option || !option.value) return;
        const quantity = Number(option.dataset.quantity || 0);
        const wattage = Number(option.dataset.wattage || 0);
        const hoursValue = Number(hours.value || option.dataset.hours || 0);
        const daysPerWeek = Number(daysPerWeekInput ? daysPerWeekInput.value || 7 : 7);
        const effectiveHours = hoursValue * (daysPerWeek / 7);
        const daily = (quantity * wattage * effectiveHours) / 1000;

        let days = 0;
        if (start.value && end.value) {
            const from = new Date(start.value + 'T00:00:00');
            const to = new Date(end.value + 'T00:00:00');
            days = Math.max(0, Math.round((to - from) / 86400000) + 1);
        }

        const period = daily * days;
        document.getElementById('previewDaily').textContent = fmt(daily) + ' kWh';
        document.getElementById('previewWeekly').textContent = fmt(daily * 7) + ' kWh';
        document.getElementById('previewPeriod').textContent = fmt(period) + ' kWh (' + days + ' days)';
        document.getElementById('previewCost').textContent = 'PHP ' + fmt(period * rate);
    }

    ['change', 'input'].forEach((eventName) => {
        select.addEventListener(eventName, update);
        hours.addEventListener(eventName, update);
        start.addEventListener(eventName, update);
        end.addEventListener(eventName, update);
        if (daysPerWeekInput) daysPerWeekInput.addEventListener(eventName, update);
    });
    update();
})();
</script>
