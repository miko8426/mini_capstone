<?php

use App\Helpers\View;

$preview = $preview ?? null;
$errors = $errors ?? [];
$columns = $columns ?? [];
$requiredColumns = $requiredColumns ?? [];
$maxRows = $maxRows ?? 500;
$maxBytes = $maxBytes ?? 2097152;
$old = $old ?? [];
$monthFrom = $monthFrom ?? ($old['month_from'] ?? date('Y-m'));
$monthTo = $monthTo ?? ($old['month_to'] ?? date('Y-m'));
$maxMonths = (int) ($maxMonths ?? 24);
$newOfficeCampus = (int) ($newOfficeCampus ?? 0);
$campuses = is_array($campuses ?? null) ? $campuses : [];

$previewMonths = is_array($preview['months'] ?? null) ? array_values($preview['months']) : [];
$previewFrom = $previewMonths !== [] ? (string) $previewMonths[0] : '';
$previewTo = $previewMonths !== [] ? (string) $previewMonths[count($previewMonths) - 1] : '';
$monthName = static fn (string $key): string => date('F Y', (int) strtotime($key . '-01'));
$previewLabel = $previewFrom === ''
    ? ''
    : ($previewFrom === $previewTo ? $monthName($previewFrom) : $monthName($previewFrom) . ' to ' . $monthName($previewTo));

$rowValue = static function (array $row, string $key): string {
    return (string) ($row['values'][$key] ?? '');
};
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h5 class="mb-1">Import Appliances</h5>
        <p class="text-muted mb-0">Upload a CSV or Excel file, review the validation result, then confirm the import.</p>
    </div>
    <a href="/appliances" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-1"></i>Back to Inventory</a>
</div>

<?php if ($errors !== []): ?>
    <div class="alert alert-danger">
        <h6 class="alert-heading"><i class="bi bi-exclamation-triangle me-1"></i>Import stopped</h6>
        <ul class="mb-0">
            <?php foreach ($errors as $error): ?>
                <li><?= View::e($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header bg-white fw-semibold">Step 1 &middot; Upload File</div>
            <div class="card-body">
                <form method="POST" action="/appliances/import" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label class="form-label" for="import_month_from">Recorded from</label>
                            <input type="month" class="form-control" id="import_month_from" name="month_from"
                                   value="<?= View::e($monthFrom) ?>" required>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label" for="import_month_to">Recorded to</label>
                            <input type="month" class="form-control" id="import_month_to" name="month_to"
                                   value="<?= View::e($monthTo) ?>" required>
                        </div>
                        <div class="col-12">
                            <div class="form-text">
                                The file's figures are recorded for every month in this range, up to
                                <?= number_format($maxMonths) ?> months. Use the same month in both fields for a single month.
                                An appliance whose description already exists is updated for those months instead of being
                                added a second time.
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="import_new_office_campus">Campus for offices the file creates</label>
                            <select class="form-select" id="import_new_office_campus" name="new_office_campus">
                                <option value="0">Use each row's Campus column</option>
                                <?php foreach ($campuses as $campus): ?>
                                    <option value="<?= (int) $campus['id'] ?>"<?= $newOfficeCampus === (int) $campus['id'] ? ' selected' : '' ?>>
                                        <?= View::e((string) $campus['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">
                                An Assigned Location that is not registered yet is created under this campus, or under the
                                Campus the row itself names.
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="import_file">CSV or Excel file</label>
                        <input type="file" class="form-control" id="import_file" name="import_file"
                               accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                        <div class="form-text">
                            <?= number_format((int) $maxBytes / 1048576, 0) ?> MB maximum, up to <?= number_format((int) $maxRows) ?> rows.
                            The first sheet of an .xlsx workbook is read.
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-success">
                            <i class="bi bi-shield-check me-1"></i>Validate File
                        </button>
                        <a href="/appliances/import/template.csv" class="btn btn-outline-secondary">
                            <i class="bi bi-download me-1"></i>CSV Template
                        </a>
                    </div>
                    <div class="form-text">
                        The template has the expected headings and nothing else: fill in one row per appliance
                        below them, then save the file as CSV.
                    </div>
                </form>

                <hr>

                <h6 class="text-muted">Expected columns</h6>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Heading</th>
                                <th>Required</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($columns as $key => $label): ?>
                                <tr>
                                    <td><?= View::e($label) ?></td>
                                    <td>
                                        <?php if (in_array($key, $requiredColumns, true)): ?>
                                            <span class="badge text-bg-danger">Yes</span>
                                        <?php else: ?>
                                            <span class="badge text-bg-light text-dark">Optional</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="text-muted small mb-0 mt-2">
                    The monthly equipment sheet works as-is: <code>Office Equipment Type</code>, <code>Brand/Model</code>,
                    <code>Status</code>, <code>Quantity</code>, <code>Rating (Watts)</code>, <code>Operation Hours per Day</code>,
                    <code>Days per Month</code>, <code>Assigned Location</code>, <code>Consumption per Day (kWh)</code> and
                    <code>Total Consumption</code> are all read. <code>Operational</code> maps to <em>active</em> and
                    <code>Non-Operational</code> to <em>under maintenance</em>. Consumption per Day is checked against
                    quantity x watts x hours, and the total against consumption x days. An Assigned Location the
                    system does not know yet is created under the
                    row's Campus when the import is confirmed, so the sheet's offices do not have to be
                    registered first. Blank rows are ignored.
                </p>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header bg-white fw-semibold d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>Step 2 &middot; Review Validation</span>
                <?php if ($preview !== null): ?>
                    <span class="text-muted small">
                        <?= View::e($preview['file']) ?> &middot;
                        <?= View::e($previewLabel) ?> &middot;
                        <?= number_format(count($previewMonths)) ?> month<?= count($previewMonths) === 1 ? '' : 's' ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($preview === null): ?>
                    <p class="text-muted mb-0">
                        Nothing has been imported yet. Choose a file above and the system will check every row
                        before anything is stored.
                    </p>
                <?php else: ?>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <span class="badge text-bg-success"><?= number_format((int) $preview['valid']) ?> valid row<?= (int) $preview['valid'] === 1 ? '' : 's' ?></span>
                        <span class="badge text-bg-<?= (int) $preview['invalid'] > 0 ? 'danger' : 'secondary' ?>"><?= number_format((int) $preview['invalid']) ?> invalid row<?= (int) $preview['invalid'] === 1 ? '' : 's' ?></span>
                        <?php if ((int) ($preview['merged'] ?? 0) > 0): ?>
                            <span class="badge text-bg-secondary"><?= number_format((int) $preview['merged']) ?> row<?= (int) $preview['merged'] === 1 ? '' : 's' ?> counted as units</span>
                        <?php endif; ?>
                        <span class="badge text-bg-light text-dark"><?= number_format(count($previewMonths)) ?> month<?= count($previewMonths) === 1 ? '' : 's' ?></span>
                        <span class="badge text-bg-warning text-dark"><?= number_format((int) $preview['overwrite']) ?> will overwrite</span>
                        <span class="badge text-bg-info text-dark"><?= number_format((int) $preview['create']) ?> will be new</span>
                        <?php $newOffices = is_array($preview['new_offices'] ?? null) ? $preview['new_offices'] : []; ?>
                        <?php if ($newOffices !== []): ?>
                            <span class="badge text-bg-primary" title="<?= View::e(implode(', ', $newOffices)) ?>">
                                <?= number_format(count($newOffices)) ?> new office<?= count($newOffices) === 1 ? '' : 's' ?> will be created
                            </span>
                        <?php endif; ?>
                    </div>

                    <div class="table-responsive" style="max-height: 24rem; overflow-y: auto;">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Row</th>
                                    <th>Appliance</th>
                                    <th>Campus / Office</th>
                                    <th class="text-end">Qty</th>
                                    <th class="text-end">Watt</th>
                                    <th class="text-end">Hrs</th>
                                    <th class="text-end">Days</th>
                                    <th>Result</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($preview['rows'] as $row): ?>
                                    <?php $isValid = $row['errors'] === []; ?>
                                    <tr class="<?= $isValid ? '' : 'table-danger' ?>">
                                        <td class="text-muted small"><?= (int) $row['line'] ?></td>
                                        <td>
                                            <div class="fw-semibold"><?= View::e($rowValue($row, 'name')) ?></div>
                                            <?php if ($rowValue($row, 'brand_model') !== ''): ?>
                                                <div class="text-muted small"><?= View::e($rowValue($row, 'brand_model')) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td class="small">
                                            <div><?= View::e($rowValue($row, 'campus')) ?></div>
                                            <div class="text-muted"><?= View::e($rowValue($row, 'office')) ?></div>
                                        </td>
                                        <td class="text-end"><?= View::e($rowValue($row, 'quantity')) ?></td>
                                        <td class="text-end"><?= View::e($rowValue($row, 'wattage')) ?></td>
                                        <td class="text-end"><?= View::e($rowValue($row, 'daily_operating_hours')) ?></td>
                                        <td class="text-end"><?= View::e($rowValue($row, 'days_per_month')) ?></td>
                                        <td>
                                            <?php if (isset($row['merged_into'])): ?>
                                                <span class="badge text-bg-secondary">Units merged</span>
                                                <div class="text-muted small mt-1">Counted as units of row <?= (int) $row['merged_into'] ?></div>
                                            <?php elseif ($isValid): ?>
                                                <?php if ($row['existing']): ?>
                                                    <span class="badge text-bg-warning text-dark">Overwrite</span>
                                                <?php else: ?>
                                                    <span class="badge text-bg-info text-dark">New</span>
                                                <?php endif; ?>
                                                <?php if (($row['data']['_new_office'] ?? '') !== ''): ?>
                                                    <div class="text-muted small mt-1">
                                                        Creates the office <strong><?= View::e((string) $row['data']['_new_office']) ?></strong>
                                                        <?php if (($row['data']['_new_office_campus'] ?? '') !== ''): ?>
                                                            under <?= View::e((string) $row['data']['_new_office_campus']) ?>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if ((int) ($row['merged_rows'] ?? 0) > 0): ?>
                                                    <div class="text-muted small mt-1">
                                                        +<?= number_format((int) $row['merged_rows']) ?> row<?= (int) $row['merged_rows'] === 1 ? '' : 's' ?> as units (qty <?= number_format((int) ($row['data']['quantity'] ?? 0)) ?>)
                                                    </div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="badge text-bg-danger">Invalid</span>
                                                <ul class="text-danger small mb-0 ps-3 mt-1">
                                                    <?php foreach ($row['errors'] as $error): ?>
                                                        <li><?= View::e($error) ?></li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <hr>

                    <?php if ((int) $preview['valid'] > 0): ?>
                        <p class="text-muted small">
                            <?= number_format((int) $preview['create']) ?> new appliance<?= (int) $preview['create'] === 1 ? '' : 's' ?>
                            and <?= number_format((int) $preview['overwrite']) ?> existing record<?= (int) $preview['overwrite'] === 1 ? '' : 's' ?>
                            saved for <?= View::e($previewLabel) ?><?= count($previewMonths) > 1 ? ' (' . number_format(count($previewMonths)) . ' months)' : '' ?><?= (int) $preview['invalid'] > 0 ? '; invalid rows above are skipped' : '' ?>.
                            This writes to the database.
                        </p>
                        <form method="POST" action="/appliances/import/confirm" class="d-flex flex-wrap gap-2"
                              data-confirm="<?= (int) $preview['valid'] ?> appliance row(s) will be saved for <?= View::e($previewLabel) ?><?= count($previewMonths) > 1 ? ' (' . number_format(count($previewMonths)) . ' months)' : '' ?>."
                              data-confirm-title="Confirm import?"
                              data-confirm-button="Import">
                            <input type="hidden" name="csrf_token" value="<?= View::e($csrfToken) ?>">
                            <button type="submit" class="btn btn-success">
                                <i class="bi bi-check2-circle me-1"></i>Import <?= number_format((int) $preview['valid']) ?> Valid Row<?= (int) $preview['valid'] === 1 ? '' : 's' ?>
                            </button>
                            <a href="/appliances/import" class="btn btn-outline-secondary">Upload a different file</a>
                        </form>
                    <?php else: ?>
                        <p class="text-danger small mb-2">
                            No row passed validation, so nothing can be imported. Fix the problems above in your file and upload it again.
                        </p>
                        <a href="/appliances/import" class="btn btn-outline-secondary">Upload a corrected file</a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
