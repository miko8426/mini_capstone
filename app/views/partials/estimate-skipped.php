<?php
/**
 * Appliances the live estimate cannot place on the calendar.
 *
 * They are left out of the totals on purpose: a missing creation date or an
 * unrecorded retirement date means the accrual cannot be bounded, and guessing
 * one would silently move the figure. Shared by the Dashboard, Analytics and
 * History, which all build their estimate the same way.
 *
 * @var array<int, array{id: int, name: string, reason: string}> $estimateSkipped
 */
use App\Helpers\View;

$estimateSkipped = $estimateSkipped ?? [];

if ($estimateSkipped === []) {
    return;
}
?>
<div class="alert alert-secondary d-flex gap-2 align-items-start">
    <i class="bi bi-exclamation-circle mt-1"></i>
    <div>
        <strong>Not counted in this estimate:</strong>
        <ul class="mb-0 small ps-3">
            <?php foreach ($estimateSkipped as $skippedAppliance): ?>
                <li><?= View::e((string) $skippedAppliance['name']) ?> — <?= View::e((string) $skippedAppliance['reason']) ?>.</li>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
