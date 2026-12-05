<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Database;
use PDO;

/**
 * Appliance inventory data access, including search/filtering,
 * pagination, aggregation and archival.
 */
class Appliance
{
    public const STATUSES = ['active', 'under_maintenance', 'decommissioned'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Shared joined SELECT used by list/detail queries.
     */
    private const BASE_SELECT = "SELECT a.*,
            o.name AS office_name, o.room_number,
            cp.id AS campus_id, cp.name AS campus_name
        FROM appliances a
        JOIN offices o ON o.id = a.office_id
        JOIN campuses cp ON cp.id = o.campus_id";

    private const BASE_FROM = " FROM appliances a
        JOIN offices o ON o.id = a.office_id
        JOIN campuses cp ON cp.id = o.campus_id";

    /**
     * @param array<string, mixed> $filters
     * @return array{items: array<int, array<string, mixed>>, total: int, page: int, pages: int, per_page: int}
     */
    public function paginate(array $filters = [], int $page = 1, int $perPage = 10): array
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);

        [$where, $params] = $this->buildFilterClause($filters);

        $countStmt = $this->pdo->prepare('SELECT COUNT(*)' . self::BASE_FROM . $where);
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $sql = self::BASE_SELECT . $where . " ORDER BY a.name ASC, a.id ASC LIMIT {$perPage} OFFSET {$offset}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return [
            'items' => $stmt->fetchAll(),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
        ];
    }

    /**
     * Every appliance matching the current filters, for the CSV export.
     *
     * Same filters and ordering as the list page, without paging, so the file
     * holds exactly what the screen shows.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function exportRows(array $filters = []): array
    {
        [$where, $params] = $this->buildFilterClause($filters);
        $stmt = $this->pdo->prepare(
            self::BASE_SELECT . $where . ' ORDER BY cp.name ASC, o.name ASC, a.name ASC, a.id ASC'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{count: int, total_quantity: int, kwh_per_day: float}
     */
    public function stats(array $filters = []): array
    {
        [$where, $params] = $this->buildFilterClause($filters);

        $sql = 'SELECT COUNT(*) AS appliance_count,
                       COALESCE(SUM(a.quantity), 0) AS total_quantity,
                       COALESCE(SUM(a.quantity * a.wattage * a.daily_operating_hours / 1000), 0) AS kwh_per_day'
            . self::BASE_FROM . $where;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];

        return [
            'count' => (int) ($row['appliance_count'] ?? 0),
            'total_quantity' => (int) ($row['total_quantity'] ?? 0),
            'kwh_per_day' => (float) ($row['kwh_per_day'] ?? 0),
        ];
    }

    /**
     * Active appliances for selection lists, honoring the same filters.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function allActive(array $filters = []): array
    {
        $filters['status'] = 'active';
        [$where, $params] = $this->buildFilterClause($filters);
        $stmt = $this->pdo->prepare(self::BASE_SELECT . $where . ' ORDER BY a.name ASC');
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Appliances that existed at some point inside an inclusive date window.
     *
     * Unlike allActive(), this deliberately includes appliances that were
     * decommissioned or archived during the window, so a projection can end
     * their accrual on the day they stopped counting instead of dropping the
     * part of the period they were still in service.
     *
     * @param array<string, mixed> $filters Scope filters (campus_id, office_id).
     * @return array<int, array<string, mixed>>
     */
    public function lifecycle(string $from, string $to, array $filters = []): array
    {
        [$scope, $params] = $this->scopeConditions($filters);

        $where = array_merge($scope, [
            '(a.created_at IS NULL OR DATE(a.created_at) <= ?)',
            '(a.archived_at IS NULL OR DATE(a.archived_at) >= ?)',
            "(a.status = 'active' OR a.status_changed_on IS NULL OR a.status_changed_on >= ?)",
        ]);
        array_push($params, $to, $from, $from);

        $stmt = $this->pdo->prepare(
            self::BASE_SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY a.name ASC, a.id ASC'
        );
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare(self::BASE_SELECT . ' WHERE a.id = ?');
        $stmt->execute([$id]);
        $appliance = $stmt->fetch();

        return $appliance === false ? null : $appliance;
    }

    /**
     * Assign an appliance to an office and persist its inventory details.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO appliances
                (office_id, name, brand_model, serial_number, voltage, wattage, quantity,
                 daily_operating_hours, days_per_month, year_purchased, remarks,
                 status, status_changed_on)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $data['office_id'],
            $data['name'],
            self::textOrNull($data['brand_model'] ?? null),
            self::textOrNull($data['serial_number'] ?? null),
            $data['voltage'],
            $data['wattage'],
            (int) $data['quantity'],
            $data['daily_operating_hours'],
            self::decimalOrNull($data['days_per_month'] ?? null),
            isset($data['year_purchased']) && $data['year_purchased'] !== '' ? (int) $data['year_purchased'] : null,
            self::textOrNull($data['remarks'] ?? null),
            $data['status'],
            // Added already retired? Remember the day it was not counted from.
            $data['status'] === 'active' ? null : date('Y-m-d'),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        // status_changed_on is the day the appliance left the active inventory,
        // or the day it returned: the estimate ends (or restarts) accrual there.
        // It is assigned before `status` because MySQL evaluates SET left to
        // right, and the CASE has to compare against the previous status.
        $stmt = $this->pdo->prepare(
            'UPDATE appliances
             SET office_id = ?, name = ?, brand_model = ?, serial_number = ?, voltage = ?,
                 wattage = ?, quantity = ?, daily_operating_hours = ?, days_per_month = ?, year_purchased = ?, remarks = ?,
                 status_changed_on = CASE
                     WHEN ? = \'active\' AND status <> \'active\' THEN ?
                     WHEN ? <> \'active\' AND status = \'active\' THEN ?
                     ELSE status_changed_on
                 END,
                 status = ?
             WHERE id = ?'
        );
        $today = date('Y-m-d');
        $stmt->execute([
            (int) $data['office_id'],
            $data['name'],
            self::textOrNull($data['brand_model'] ?? null),
            self::textOrNull($data['serial_number'] ?? null),
            $data['voltage'],
            $data['wattage'],
            (int) $data['quantity'],
            $data['daily_operating_hours'],
            self::decimalOrNull($data['days_per_month'] ?? null),
            isset($data['year_purchased']) && $data['year_purchased'] !== '' ? (int) $data['year_purchased'] : null,
            self::textOrNull($data['remarks'] ?? null),
            $data['status'],
            $today,
            $data['status'],
            $today,
            $data['status'],
            $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * An optional text field as the form and the importer hand it over: an
     * empty string is stored as NULL so it never reads back as a value.
     */
    private static function textOrNull(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * An optional number the form or importer hands over: "" and "N/A" are
     * stored as NULL so an unknown figure never reads back as zero.
     */
    private static function decimalOrNull(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' || !is_numeric($value) ? null : (float) $value;
    }

    public function updateStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        // status_changed_on is assigned before `status`: MySQL evaluates SET
        // left to right, so the CASE must still see the previous status.
        $stmt = $this->pdo->prepare(
            'UPDATE appliances
             SET status_changed_on = CASE
                     WHEN ? = \'active\' AND status <> \'active\' THEN ?
                     WHEN ? <> \'active\' AND status = \'active\' THEN ?
                     ELSE status_changed_on
                 END,
                 status = ?
             WHERE id = ? AND archived_at IS NULL'
        );
        $today = date('Y-m-d');
        $stmt->execute([$status, $today, $status, $today, $status, $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether an active appliance with this name already exists in the office.
     * Both the manual form and bulk import use this to keep one row per
     * appliance, so usage is never split across two near-identical records.
     * Pass the record's own id when editing, so it does not match itself.
     */
    public function existsInOffice(string $name, int $officeId, ?int $excludeId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM appliances
                WHERE office_id = ? AND archived_at IS NULL AND LOWER(name) = LOWER(?)';
        $params = [$officeId, $name];

        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * The active appliance with this name in the office, used by bulk import
     * to overwrite an existing description for the selected month instead of
     * inserting a second appliance.
     *
     * When the row carries a serial number the match also requires it: a sheet
     * often lists two units of the same model, and they are different
     * appliances.
     *
     * @return array<string, mixed>|null
     */
    public function findByNameInOffice(string $name, int $officeId, ?string $serial = null): ?array
    {
        $sql = self::BASE_SELECT . ' WHERE a.office_id = ? AND a.archived_at IS NULL AND LOWER(a.name) = LOWER(?)';
        $params = [$officeId, $name];

        $serial = trim((string) $serial);
        if ($serial !== '') {
            $sql .= ' AND a.serial_number = ?';
            $params[] = $serial;
        }

        $stmt = $this->pdo->prepare($sql . ' ORDER BY a.id ASC LIMIT 1');
        $stmt->execute($params);
        $appliance = $stmt->fetch();

        return $appliance === false ? null : $appliance;
    }

    /**
     * Archive several appliances at once (bulk delete).
     *
     * @param array<int, int> $ids
     * @return int number of appliances archived
     */
    public function archiveMany(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "UPDATE appliances SET archived_at = CURRENT_TIMESTAMP
             WHERE archived_at IS NULL AND id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        return $stmt->rowCount();
    }

    /**
     * Archive instead of hard-deleting so historical usage records stay valid.
     */
    public function archive(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE appliances SET archived_at = CURRENT_TIMESTAMP WHERE id = ? AND archived_at IS NULL'
        );
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Permanently remove an archived appliance (its usage records cascade).
     */
    public function forceDelete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM appliances WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Permanently remove several archived appliances at once.
     *
     * @param array<int, int> $ids
     * @return int number of appliances removed
     */
    public function forceDeleteMany(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "DELETE FROM appliances WHERE archived_at IS NOT NULL AND id IN ({$placeholders})"
        );
        $stmt->execute($ids);

        return $stmt->rowCount();
    }

    public function restore(int $id): bool
    {
        // Restoring puts it back in the active inventory today, so a projection
        // resumes from today instead of backfilling the archived period.
        $stmt = $this->pdo->prepare(
            'UPDATE appliances
             SET archived_at = NULL,
                 status_changed_on = CASE WHEN status = \'active\' THEN ? ELSE status_changed_on END
             WHERE id = ? AND archived_at IS NOT NULL'
        );
        $stmt->execute([date('Y-m-d'), $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Appliance totals grouped by campus or office, honoring the user's scope.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function summaryBy(string $level, array $filters = []): array
    {
        $groups = [
            'campus' => ['cp.id', 'cp.name'],
            'office' => ['o.id', 'o.name'],
        ];

        if (!isset($groups[$level])) {
            return [];
        }

        [$idExpr, $nameExpr] = $groups[$level];

        $where = ['a.archived_at IS NULL'];
        $params = [];
        foreach (['campus_id' => 'cp.id', 'office_id' => 'o.id'] as $key => $column) {
            if (!empty($filters[$key])) {
                $where[] = $column . ' = ?';
                $params[] = (int) $filters[$key];
            }
        }

        $sql = "SELECT {$idExpr} AS id, {$nameExpr} AS name,
                       COUNT(*) AS appliance_count,
                       COALESCE(SUM(a.quantity), 0) AS total_quantity
                FROM appliances a
                JOIN offices o ON o.id = a.office_id
                JOIN campuses cp ON cp.id = o.campus_id
                WHERE " . implode(' AND ', $where) . "
                GROUP BY {$idExpr}, {$nameExpr}
                ORDER BY name ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function buildFilterClause(array $filters): array
    {
        $where = [];

        $status = (string) ($filters['status'] ?? '');
        if ($status === 'archived') {
            $where[] = 'a.archived_at IS NOT NULL';
        } else {
            $where[] = 'a.archived_at IS NULL';
            if (in_array($status, self::STATUSES, true)) {
                $where[] = 'a.status = ?';
            }
        }

        [$scope, $params] = $this->scopeConditions($filters);
        $where = array_merge($where, $scope);
        if (in_array($status, self::STATUSES, true)) {
            $params = array_merge([$status], $params);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $term = '%' . $search . '%';
            $where[] = '(a.name LIKE ? OR a.brand_model LIKE ? OR o.name LIKE ? OR cp.name LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        }

        return [' WHERE ' . implode(' AND ', $where), $params];
    }

    /**
     * Campus/office restrictions shared by the list and lifecycle queries.
     *
     * @param array<string, mixed> $filters
     * @return array{0: array<int, string>, 1: array<int, mixed>}
     */
    private function scopeConditions(array $filters): array
    {
        $conditions = [];
        $params = [];

        foreach ([
            'campus_id' => 'cp.id',
            'office_id' => 'o.id',
        ] as $key => $column) {
            if (!empty($filters[$key])) {
                $conditions[] = $column . ' = ?';
                $params[] = (int) $filters[$key];
            }
        }

        return [$conditions, $params];
    }
}
