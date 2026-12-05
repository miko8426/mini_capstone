<?php
use App\Helpers\View;

$defaultTolerance = $defaultTolerance ?? 10.0;
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h5 class="mb-1">Consumption Thresholds</h5>
        <p class="text-muted mb-0">
            Limits are generated from the active appliance inventory &mdash; quantity &times; wattage &times; daily hours
            &times; days in the month &mdash; or entered by hand.
        </p>
    </div>
    <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addThreshold"><i class="bi bi-plus-lg me-1"></i>Add Threshold</button>
</div>

<div class="card card-body mb-3">
    <form class="row g-2 align-items-end" method="post" action="/thresholds/sync">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
        <div class="col-md-3">
            <label class="form-label">Generate limits from the inventory for</label>
            <input type="month" class="form-control" name="month" value="<?= View::e($monthKey) ?>">
        </div>
        <div class="col-auto"><button class="btn btn-outline-success"><i class="bi bi-calculator me-1"></i>Generate &amp; refresh</button></div>
        <div class="col">
            <small class="text-muted">
                Creates an automatic threshold for every campus and office that has active appliances, and refreshes the
                automatic ones that exist. Manual thresholds are left exactly as they are.
            </small>
        </div>
    </form>
</div>

<div class="card card-body mb-3">
    <form class="row g-2 align-items-end" method="post" action="/thresholds/evaluate">
        <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
        <div class="col-md-3">
            <label class="form-label">Check threshold alerts for month</label>
            <input type="month" class="form-control" name="month" value="<?= View::e($monthKey) ?>">
        </div>
        <div class="col-auto"><button class="btn btn-outline-success"><i class="bi bi-bell me-1"></i>Evaluate &amp; notify</button></div>
        <div class="col">
            <small class="text-muted">
                Duplicate alerts for the same threshold and month are automatically prevented. Automatic limits are
                recalculated for the month being checked.
            </small>
        </div>
    </form>
</div>

<div class="card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>Scope</th>
                    <th>Record</th>
                    <th>Mode</th>
                    <th>Inventory basis</th>
                    <th class="text-end">Monthly limit (kWh)</th>
                    <th class="text-end">Alert at</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($thresholds === []): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No thresholds configured. Add one or generate them from the inventory.</td></tr>
            <?php endif; ?>
            <?php foreach ($thresholds as $threshold): ?>
                <?php
                $isAutomatic = (string) ($threshold['mode'] ?? 'manual') === 'automatic';
                $basis = $threshold['auto_basis'] ?? null;
                $limit = $threshold['auto_limit'] ?? $threshold['monthly_kwh_limit'];
                ?>
                <tr>
                    <td class="text-capitalize fw-semibold"><?= View::e($threshold['scope_type']) ?></td>
                    <td><?= View::e($threshold['scope_name']) ?></td>
                    <td>
                        <span class="badge text-bg-<?= $isAutomatic ? 'success' : 'secondary' ?>">
                            <?= $isAutomatic ? 'Automatic' : 'Manual' ?>
                        </span>
                    </td>
                    <td class="small">
                        <?php if ($isAutomatic && $basis !== null): ?>
                            <?= number_format((int) $basis['units']) ?> unit<?= (int) $basis['units'] === 1 ? '' : 's' ?>
                            &middot; <?= number_format((float) $basis['daily_kwh'], 2) ?> kWh/day
                            &middot; <?= (int) $basis['days'] ?> days
                            <div class="text-muted">
                                <?= (int) $basis['records'] ?> appliance record<?= (int) $basis['records'] === 1 ? '' : 's' ?>
                                &middot; baseline <?= number_format((float) $basis['baseline_kwh'], 2) ?> kWh
                            </div>
                        <?php else: ?>
                            <span class="text-muted">Entered by an administrator</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-end">
                        <?php if ($limit === null): ?>
                            <span class="text-muted">No active appliances</span>
                        <?php else: ?>
                            <?= number_format((float) $limit, 2) ?>
                        <?php endif; ?>
                        <?php if ($isAutomatic): ?>
                            <div class="text-muted small">baseline + <?= number_format((float) $threshold['tolerance_percentage'], 1) ?>%</div>
                        <?php endif; ?>
                    </td>
                    <td class="text-end"><?= number_format((float) $threshold['alert_percentage'], 2) ?>%</td>
                    <td class="text-end text-nowrap">
                        <button class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#editThreshold<?= (int) $threshold['id'] ?>"><i class="bi bi-pencil"></i></button>
                        <form action="/thresholds/<?= (int) $threshold['id'] ?>/delete" method="post" class="d-inline"
                              data-confirm="Deleting this threshold also removes its generated notifications." data-confirm-title="Delete threshold?">
                            <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../partials/pagination.php'; ?>

<?php
$scopeSelect = static function (string $name, array $options, ?string $selected = null): void {
    echo '<select name="' . $name . '" class="form-select" required><option value="">Select scope</option>';
    foreach ($options as $type => $records) {
        if ($records === []) {
            continue;
        }
        echo '<optgroup label="' . ucfirst($type) . '">';
        foreach ($records as $id => $label) {
            $value = $type . ':' . $id;
            $isSelected = $selected === $value ? ' selected' : '';
            echo '<option value="' . htmlspecialchars($value) . '"' . $isSelected . '>' . htmlspecialchars($label) . '</option>';
        }
        echo '</optgroup>';
    }
    echo '</select>';
};

$modeSelect = static function (?string $selected): void {
    foreach (['automatic' => 'Automatic (from the inventory)', 'manual' => 'Manual limit'] as $value => $label) {
        $isSelected = ($selected ?? 'automatic') === $value ? ' selected' : '';
        echo '<option value="' . $value . '"' . $isSelected . '>' . $label . '</option>';
    }
};
?>

<?php foreach ($thresholds as $threshold): ?>
    <?php $isAutomatic = (string) ($threshold['mode'] ?? 'manual') === 'automatic'; ?>
    <div class="modal fade" id="editThreshold<?= (int) $threshold['id'] ?>" tabindex="-1">
        <div class="modal-dialog">
            <form class="modal-content" action="/thresholds/<?= (int) $threshold['id'] ?>/update" method="post">
                <div class="modal-header"><h5 class="modal-title">Edit Threshold</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
                    <div class="mb-3"><label class="form-label">Scope</label>
                        <?php $scopeSelect('scope', $scopeOptions, $threshold['scope_type'] . ':' . $threshold['scope_id']); ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Mode</label>
                        <select class="form-select" name="mode" data-threshold-mode><?php $modeSelect($isAutomatic ? 'automatic' : 'manual'); ?></select>
                    </div>
                    <div class="mb-3" data-limit-group>
                        <label class="form-label">Manual monthly limit (kWh)</label>
                        <input type="number" step="0.01" min="0.01" class="form-control" name="monthly_kwh_limit"
                               value="<?= View::e($threshold['monthly_kwh_limit']) ?>">
                        <div class="form-text">Only used when the mode is manual.</div>
                    </div>
                    <div class="mb-3" data-tolerance-group>
                        <label class="form-label">Tolerance above the inventory baseline (%)</label>
                        <input type="number" step="0.01" min="0" max="100" class="form-control" name="tolerance_percentage"
                               value="<?= View::e($threshold['tolerance_percentage'] ?? $defaultTolerance) ?>">
                    </div>
                    <div class="mb-3"><label class="form-label">Alert at (%)</label><input type="number" step="0.01" min="1" max="100" class="form-control" name="alert_percentage" required value="<?= View::e($threshold['alert_percentage']) ?>"></div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success">Save changes</button></div>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<div class="modal fade" id="addThreshold" tabindex="-1">
    <div class="modal-dialog">
        <form class="modal-content" action="/thresholds" method="post">
            <div class="modal-header"><h5 class="modal-title">Add Threshold</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
                <div class="mb-3"><label class="form-label">Scope</label><?php $scopeSelect('scope', $scopeOptions); ?></div>
                <div class="mb-3">
                    <label class="form-label">Mode</label>
                    <select class="form-select" name="mode" data-threshold-mode><?php $modeSelect('automatic'); ?></select>
                </div>
                <div class="mb-3" data-limit-group>
                    <label class="form-label">Manual monthly limit (kWh)</label>
                    <input type="number" step="0.01" min="0.01" class="form-control" name="monthly_kwh_limit">
                    <div class="form-text">Only used when the mode is manual.</div>
                </div>
                <div class="mb-3" data-tolerance-group>
                    <label class="form-label">Tolerance above the inventory baseline (%)</label>
                    <input type="number" step="0.01" min="0" max="100" class="form-control" name="tolerance_percentage"
                           value="<?= View::e(number_format((float) $defaultTolerance, 2, '.', '')) ?>">
                </div>
                <div class="mb-3"><label class="form-label">Alert at (%)</label><input type="number" step="0.01" min="1" max="100" class="form-control" name="alert_percentage" value="80" required></div>
                <div class="form-text">
                    The automatic limit is the expected monthly kWh of the chosen scope's active appliances
                    (quantity &times; wattage &times; daily hours &times; days in the month) plus the tolerance.
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button class="btn btn-success">Add threshold</button></div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // Automatic limits come from the inventory, so the manual figure and the
    // tolerance swap places instead of asking for both.
    document.querySelectorAll('[data-threshold-mode]').forEach((select) => {
        const form = select.closest('form');
        const limitGroup = form.querySelector('[data-limit-group]');
        const toleranceGroup = form.querySelector('[data-tolerance-group]');
        const limitInput = limitGroup?.querySelector('input');

        const apply = () => {
            const automatic = select.value === 'automatic';
            limitGroup?.classList.toggle('d-none', automatic);
            toleranceGroup?.classList.toggle('d-none', !automatic);
            if (limitInput) {
                limitInput.required = !automatic;
            }
        };

        select.addEventListener('change', apply);
        apply();
    });
});
</script>
