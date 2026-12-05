<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ConsumptionSnapshot;
use App\Models\Database;
use App\Models\Notification;
use App\Models\Threshold;
use DateTimeImmutable;
use PDO;

/**
 * Monitors consumption against administrator-configured thresholds and
 * generates one alert per user, threshold and reporting period.
 *
 * Two inputs are evaluated: the recorded totals of a closed month, and the
 * live month-to-date estimate projected to the end of the open month. The
 * second is the burn rate: it warns before the month is over instead of after
 * the limit has already been passed on paper.
 */
class NotificationService
{
    /** Schedules the live projection can watch; an appliance scope is priced by `evaluate()` instead. */
    private const PROJECTED_SCOPES = ['campus', 'office'];

    /**
     * Separates a projected alert from the confirmed one for the same month in
     * `notifications.period_key`, so neither suppresses the other through the
     * table's user/threshold/period unique key.
     */
    private const PROJECTION_PERIOD_SUFFIX = ':projected';

    private Threshold $thresholds;
    private ConsumptionSnapshot $snapshots;
    private Notification $notifications;
    private ApplianceEstimateService $estimates;
    private PDO $pdo;
    private ?ThresholdAutomationService $automation;

    public function __construct(
        ?Threshold $thresholds = null,
        ?ConsumptionSnapshot $snapshots = null,
        ?Notification $notifications = null,
        ?ApplianceEstimateService $estimates = null,
        ?PDO $pdo = null,
        ?ThresholdAutomationService $automation = null
    ) {
        $this->thresholds = $thresholds ?? new Threshold();
        $this->snapshots = $snapshots ?? new ConsumptionSnapshot();
        $this->notifications = $notifications ?? new Notification();
        $this->estimates = $estimates ?? new ApplianceEstimateService();
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
        $this->automation = $automation;
    }

    /**
     * Evaluate every threshold for a reporting month (YYYY-MM).
     *
     * @return array{checked: int, created: int, exceeded: array<int, array<string, mixed>>}
     */
    public function evaluate(string $monthKey): array
    {
        [$start, $end] = CalculationService::monthRange($monthKey);
        $created = 0;
        $checked = 0;
        $exceeded = [];
        $limits = [];

        foreach ($this->thresholds->all() as $threshold) {
            $checked++;
            $used = $this->snapshots->scopeTotalKwh(
                (string) $threshold['scope_type'],
                (int) $threshold['scope_id'],
                $start,
                $end
            );
            $limit = $this->limitFor($threshold, $monthKey, $limits);
            if ($limit <= 0 || $used <= 0) {
                continue;
            }

            $percentage = ($used / $limit) * 100;
            if ($percentage < (float) $threshold['alert_percentage']) {
                continue;
            }

            $type = $percentage >= 100 ? 'critical' : 'warning';
            $scopeLabel = ucfirst((string) $threshold['scope_type']);
            $title = sprintf('%s consumption threshold %s', $scopeLabel, $percentage >= 100 ? 'exceeded' : 'warning');
            $message = sprintf(
                '%s "%s" used %s kWh in %s (%.1f%% of the %s kWh monthly limit).',
                $scopeLabel,
                $threshold['scope_name'],
                number_format($used, 2),
                $monthKey,
                $percentage,
                number_format($limit, 2)
            );
            if ((string) ($threshold['mode'] ?? 'manual') === 'automatic') {
                $message .= ' The limit is generated from the active appliance inventory.';
            }

            $exceeded[] = [
                'threshold' => $threshold,
                'used_kwh' => $used,
                'percentage' => $percentage,
                'type' => $type,
            ];

            foreach ($this->recipients($threshold) as $userId) {
                if ($this->notifications->createOnce(
                    $userId,
                    (int) $threshold['id'],
                    $monthKey,
                    $title,
                    $message,
                    $type
                )) {
                    $created++;
                }
            }
        }

        return ['checked' => $checked, 'created' => $created, 'exceeded' => $exceeded];
    }

    /**
     * Check the open month's burn rate against every campus and office
     * threshold and alert the recipients that are on course to cross one.
     *
     * The projection is the live month-to-date estimate scaled to a full month:
     *
     *   projected = month-to-date kWh / elapsed days x days in month
     *
     * so it uses the same accrual, lifecycle and per-day pricing as the cards
     * on the Dashboard. It assumes the current rate of use continues - an
     * appliance added later, or one switched off, changes the real figure - and
     * the notification says it is a projection rather than a recorded total.
     *
     * One alert per recipient, threshold and month is guaranteed by the
     * `notifications` unique key; the period key carries a `:projected` suffix
     * so this warning never blocks the confirmed alert for the same month.
     * Nothing is raised before a whole day has elapsed: a few hours of the 1st
     * is not a burn rate.
     *
     * @param array<string, mixed> $filters Scope the check is limited to (campus_id/office_id), normally `Auth::scope()`.
     * @return array{checked: int, created: int, projected: array<int, array<string, mixed>>}
     */
    public function evaluateProjection(array $filters = [], ?string $asOf = null): array
    {
        $now = new DateTimeImmutable($asOf ?? 'now');
        $monthStart = new DateTimeImmutable($now->format('Y-m-01'));
        $daysInMonth = (int) $now->format('t');
        $elapsedDays = ((float) $now->getTimestamp() - (float) $monthStart->getTimestamp()
            + ((float) $now->format('u') / 1000000)) / 86400;
        $elapsedDays = max(0.0, min((float) $daysInMonth, $elapsedDays));

        $result = ['checked' => 0, 'created' => 0, 'projected' => []];

        if ($elapsedDays < 1.0) {
            return $result;
        }

        $monthKey = $now->format('Y-m');
        $periodKey = $monthKey . self::PROJECTION_PERIOD_SUFFIX;
        $monthToDate = [];
        $limits = [];

        foreach ($this->thresholds->all() as $threshold) {
            $scopeType = (string) $threshold['scope_type'];
            $scopeId = (int) $threshold['scope_id'];
            if (!in_array($scopeType, self::PROJECTED_SCOPES, true)) {
                continue;
            }
            if (!$this->withinScope($scopeType, $scopeId, $filters)) {
                continue;
            }

            $limit = $this->limitFor($threshold, $monthKey, $limits);
            if ($limit <= 0) {
                continue;
            }

            $result['checked']++;

            // The estimate is the same for every threshold on a scope, so a
            // campus and its offices are each projected once.
            $cacheKey = $scopeType . ':' . $scopeId;
            $monthToDate[$cacheKey] ??= (float) $this->estimates->range(
                [$scopeType . '_id' => $scopeId],
                $now->format('Y-m-01'),
                $now->format('Y-m-d'),
                $now->format('Y-m-d H:i:s')
            )['total_kwh'];
            $used = $monthToDate[$cacheKey];
            if ($used <= 0.0) {
                continue;
            }

            $projectedKwh = $used / $elapsedDays * $daysInMonth;
            $percentage = ($projectedKwh / $limit) * 100;
            if ($percentage < (float) $threshold['alert_percentage']) {
                continue;
            }

            // Crossing the limit is critical; merely reaching the alert share
            // is the warning the administrator asked for.
            $type = $projectedKwh >= $limit ? 'critical' : 'warning';
            $scopeLabel = ucfirst($scopeType);
            $title = sprintf(
                '%s projected to %s',
                $scopeLabel,
                $type === 'critical' ? 'exceed its monthly limit' : 'pass its alert threshold'
            );
            $message = sprintf(
                '%s "%s" has used %s kWh of its %s kWh monthly limit with %s of %d day(s) elapsed. '
                    . 'At that rate it is projected to reach %s kWh (%.1f%%) by the end of %s, '
                    . 'based on the live estimate of the active appliance inventory.',
                $scopeLabel,
                $threshold['scope_name'],
                number_format($used, 2),
                number_format($limit, 2),
                number_format($elapsedDays, 1),
                $daysInMonth,
                number_format($projectedKwh, 2),
                $percentage,
                $now->format('F Y')
            );
            if ((string) ($threshold['mode'] ?? 'manual') === 'automatic') {
                $message .= ' The limit is generated from the active appliance inventory.';
            }

            $result['projected'][] = [
                'threshold_id' => (int) $threshold['id'],
                'scope_type' => $scopeType,
                'scope_name' => (string) $threshold['scope_name'],
                'used_kwh' => round($used, 4),
                'projected_kwh' => round($projectedKwh, 4),
                'percentage' => round($percentage, 2),
                'days_elapsed' => round($elapsedDays, 2),
                'type' => $type,
            ];

            foreach ($this->recipients($threshold) as $userId) {
                if ($this->notifications->createOnce(
                    $userId,
                    (int) $threshold['id'],
                    $periodKey,
                    $title,
                    $message,
                    $type
                )) {
                    $result['created']++;
                }
            }
        }

        return $result;
    }

    /**
     * The monthly limit a threshold is tested against.
     *
     * A manual threshold keeps the administrator's figure. An automatic one is
     * derived from the active inventory for the month being evaluated, so
     * adding, retiring or re-rating an appliance updates its limit without
     * anyone editing the threshold.
     *
     * @param array<string, mixed> $threshold
     * @param array<string, float> $cache One limit per scope and month per run.
     */
    private function limitFor(array $threshold, string $monthKey, array &$cache): float
    {
        if ((string) ($threshold['mode'] ?? 'manual') !== 'automatic') {
            return (float) $threshold['monthly_kwh_limit'];
        }

        $key = $monthKey . '|' . $threshold['scope_type'] . ':' . $threshold['scope_id'];
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = $this->automation()->limitFor(
                (string) $threshold['scope_type'],
                (int) $threshold['scope_id'],
                $monthKey,
                (float) ($threshold['tolerance_percentage'] ?? ThresholdAutomationService::DEFAULT_TOLERANCE)
            ) ?? 0.0;
        }

        return $cache[$key];
    }

    private function automation(): ThresholdAutomationService
    {
        return $this->automation ??= new ThresholdAutomationService($this->pdo);
    }

    /**
     * Whether a threshold's organization sits inside the requested scope.
     * An office-scoped check never covers a whole campus, so a campus threshold
     * is left out of it.
     *
     * @param array<string, mixed> $filters
     */
    private function withinScope(string $scopeType, int $scopeId, array $filters): bool
    {
        $officeFilter = isset($filters['office_id']) ? (int) $filters['office_id'] : null;
        $campusFilter = isset($filters['campus_id']) ? (int) $filters['campus_id'] : null;

        if ($officeFilter === null && $campusFilter === null) {
            return true;
        }

        [$campusId, $officeId] = $this->scopeContext($scopeType, $scopeId);

        return $officeFilter !== null
            ? $officeId === $officeFilter
            : $campusId === $campusFilter;
    }

    /**
     * Administrator recipients plus users scoped to the threshold's organization.
     *
     * @param array<string, mixed> $threshold
     * @return array<int, int>
     */
    private function recipients(array $threshold): array
    {
        $pdo = $this->pdo;
        [$campusId, $officeId] = $this->scopeContext(
            (string) $threshold['scope_type'],
            (int) $threshold['scope_id']
        );

        $sql = "SELECT DISTINCT u.id
                FROM users u
                JOIN roles r ON r.id = u.role_id
                WHERE u.status = 'active' AND u.deleted_at IS NULL AND (
                    r.name = 'Admin'";
        $params = [];

        foreach (['campus_id' => $campusId, 'office_id' => $officeId] as $column => $value) {
            if ($value !== null) {
                $sql .= " OR u.{$column} = ?";
                $params[] = $value;
            }
        }
        $sql .= ')';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /** @return array{0: ?int, 1: ?int} */
    private function scopeContext(string $scopeType, int $scopeId): array
    {
        $pdo = $this->pdo;

        if ($scopeType === 'campus') {
            return [$scopeId, null];
        }
        if ($scopeType === 'office') {
            $stmt = $pdo->prepare('SELECT campus_id FROM offices WHERE id = ?');
            $stmt->execute([$scopeId]);
            $row = $stmt->fetch();
            return [
                $row && $row['campus_id'] !== null ? (int) $row['campus_id'] : null,
                $scopeId,
            ];
        }
        if ($scopeType === 'appliance') {
            $stmt = $pdo->prepare(
                'SELECT o.campus_id, o.id AS office_id
                 FROM appliances a
                 JOIN offices o ON o.id = a.office_id
                 WHERE a.id = ?'
            );
            $stmt->execute([$scopeId]);
            $row = $stmt->fetch();
            return [
                $row && $row['campus_id'] !== null ? (int) $row['campus_id'] : null,
                $row && $row['office_id'] !== null ? (int) $row['office_id'] : null,
            ];
        }

        return [null, null];
    }
}
