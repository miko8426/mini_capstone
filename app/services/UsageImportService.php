<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Database;
use App\Models\ElectricityRate;
use PDO;

/**
 * Month-scoped usage recording for the appliance import.
 *
 * The month chosen on the upload form fixes the reporting period, so a record
 * is identified by the appliance plus that month. An appliance that already
 * holds a record for the month is corrected instead of being recorded twice.
 */
class UsageImportService
{
    private PDO $pdo;
    private ElectricityRate $rates;

    public function __construct(?PDO $pdo = null, ?ElectricityRate $rates = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
        $this->rates = $rates ?? new ElectricityRate($this->pdo);
    }

    /**
     * Inclusive first and last day of a YYYY-MM month key, or null when the key
     * is not a real month.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function monthRange(string $month): ?array
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($month)) !== 1) {
            return null;
        }

        $start = trim($month) . '-01';
        $end = date('Y-m-t', (int) strtotime($start));

        return [$start, $end];
    }

    /**
     * Write one appliance's figures for a month, replacing the record it
     * already holds for that period. Runs inside the caller's transaction.
     *
     * @param array<string, mixed> $data Appliance fields as applianceData() returns them.
     * @param float|null $days Days the appliance actually ran that month; null uses every day of it.
     * @return string created|overwritten|skipped
     */
    public function saveMonth(array $data, string $month, ?int $userId = null, string $source = '', ?float $days = null): string
    {
        $range = self::monthRange($month);
        if ($range === null) {
            return 'skipped';
        }

        [$start, $end] = $range;
        $rateRow = $this->rates->applicableOn($start);
        if ($rateRow === null) {
            return 'skipped';
        }

        $rate = (float) $rateRow['rate_per_kwh'];
        $notes = $source !== '' ? mb_substr('Imported from ' . $source, 0, 255) : null;
        $effectiveHours = (float) $data['hours_per_day'] * ((float) $data['days_per_week'] / 7.0);
        $result = CalculationService::calculate(
            (int) $data['quantity'],
            (float) $data['wattage'],
            $effectiveHours,
            $start,
            $end,
            $rate
        );

        // A sheet can say exactly how many days the unit ran that month, which
        // is what makes its total match the recorded consumption.
        $daysInPeriod = $days !== null ? max(0.0, $days) : (float) $result['days'];
        $totalKwh = CalculationService::dailyKwh((int) $data['quantity'], (float) $data['wattage'], $effectiveHours) * $daysInPeriod;

        $payload = [
            'appliance_id' => (int) $data['appliance_id'],
            'campus_id' => (int) $data['campus_id'],
            'office_id' => (int) $data['office_id'],
            'recorded_by' => $userId,
            'period_type' => 'monthly',
            'period_start' => $start,
            'period_end' => $end,
            'appliance_name' => (string) $data['appliance_name'],
            'campus_name' => (string) $data['campus_name'],
            'office_name' => (string) $data['office_name'],
            'quantity' => (int) $data['quantity'],
            'wattage' => (float) $data['wattage'],
            'daily_operating_hours' => $effectiveHours,
            'days_in_period' => round($daysInPeriod, 2),
            'total_kwh' => round($totalKwh, 4),
            'rate_per_kwh' => $rate,
            'electricity_cost' => CalculationService::cost($totalKwh, $rate),
            'notes' => $notes,
        ];

        $existing = $this->existingSnapshot((int) $data['appliance_id'], $start, $end);
        if ($existing !== null) {
            $this->updateSnapshot((int) $existing['id'], $payload);
        } else {
            $this->insertSnapshot($payload);
        }

        $this->recordUsage(
            (int) $data['appliance_id'],
            $userId,
            (float) $data['hours_per_day'],
            (float) $data['days_per_week'],
            $start
        );

        return $existing !== null ? 'overwritten' : 'created';
    }

    /**
     * The fields saveMonth() needs for an appliance that was just saved.
     *
     * @return array<string, mixed>|null
     */
    public function applianceData(int $applianceId, float $hoursPerDay, float $daysPerWeek): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT a.id, a.name, a.quantity, a.wattage, a.office_id,
                    cp.id AS campus_id, cp.name AS campus_name,
                    o.name AS office_name
             FROM appliances a
             JOIN offices o ON o.id = a.office_id
             JOIN campuses cp ON cp.id = o.campus_id
             WHERE a.id = ?'
        );
        $stmt->execute([$applianceId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'appliance_id' => (int) $row['id'],
            'appliance_name' => (string) $row['name'],
            'campus_id' => (int) $row['campus_id'],
            'office_id' => (int) $row['office_id'],
            'campus_name' => (string) $row['campus_name'],
            'office_name' => (string) $row['office_name'],
            'quantity' => (int) $row['quantity'],
            'wattage' => (float) $row['wattage'],
            'hours_per_day' => $hoursPerDay,
            'days_per_week' => $daysPerWeek,
        ];
    }

    /**
     * The record an appliance already holds for exactly this period, which the
     * import replaces instead of creating a duplicate.
     *
     * @return array<string, mixed>|null
     */
    private function existingSnapshot(int $applianceId, string $periodStart, string $periodEnd): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM consumption_snapshots
             WHERE appliance_id = ? AND period_start = ? AND period_end = ?
             ORDER BY id ASC LIMIT 1'
        );
        $stmt->execute([$applianceId, $periodStart, $periodEnd]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function insertSnapshot(array $payload): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO consumption_snapshots
                (appliance_id, campus_id, office_id, recorded_by,
                 period_type, period_start, period_end, appliance_name,
                 campus_name, office_name, quantity, wattage,
                 daily_operating_hours, days_in_period, total_kwh, rate_per_kwh, electricity_cost,
                 notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $payload['appliance_id'], $payload['campus_id'], $payload['office_id'], $payload['recorded_by'],
            $payload['period_type'], $payload['period_start'], $payload['period_end'],
            $payload['appliance_name'], $payload['campus_name'], $payload['office_name'],
            $payload['quantity'], $payload['wattage'], $payload['daily_operating_hours'],
            $payload['days_in_period'], $payload['total_kwh'], $payload['rate_per_kwh'],
            $payload['electricity_cost'], $payload['notes'],
        ]);
    }

    /**
     * Replace the stored figures for the month. This is the documented
     * exception to snapshots being append-only: the row describes the same
     * appliance and the same period, so keeping the old one would double count
     * the month.
     *
     * @param array<string, mixed> $payload
     */
    private function updateSnapshot(int $id, array $payload): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE consumption_snapshots SET
                campus_id = ?, office_id = ?, recorded_by = ?, period_type = ?,
                appliance_name = ?, campus_name = ?, office_name = ?,
                quantity = ?, wattage = ?, daily_operating_hours = ?, days_in_period = ?,
                total_kwh = ?, rate_per_kwh = ?, electricity_cost = ?, notes = ?
             WHERE id = ?'
        );
        $stmt->execute([
            $payload['campus_id'], $payload['office_id'], $payload['recorded_by'], $payload['period_type'],
            $payload['appliance_name'], $payload['campus_name'], $payload['office_name'],
            $payload['quantity'], $payload['wattage'], $payload['daily_operating_hours'], $payload['days_in_period'],
            $payload['total_kwh'], $payload['rate_per_kwh'], $payload['electricity_cost'], $payload['notes'],
            $id,
        ]);
    }

    /**
     * Keep the usage log in step with the imported month: the entry for the
     * same appliance and date is corrected, never added a second time.
     */
    private function recordUsage(int $applianceId, ?int $userId, float $hours, float $days, string $date): void
    {
        $find = $this->pdo->prepare(
            'SELECT id FROM appliance_usage_records
             WHERE appliance_id = ? AND usage_date = ?
             ORDER BY id DESC LIMIT 1'
        );
        $find->execute([$applianceId, $date]);
        $id = $find->fetchColumn();

        if ($id !== false) {
            $update = $this->pdo->prepare(
                'UPDATE appliance_usage_records SET recorded_by = ?, hours_per_day = ?, days_per_week = ? WHERE id = ?'
            );
            $update->execute([$userId, $hours, $days, (int) $id]);

            return;
        }

        $insert = $this->pdo->prepare(
            'INSERT INTO appliance_usage_records (appliance_id, recorded_by, hours_per_day, days_per_week, usage_date)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$applianceId, $userId, $hours, $days, $date]);
    }
}
