<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeImmutable;
use PDO;

/**
 * Brownout pauses: a global switch that stops every appliance from accruing
 * usage.
 *
 * A pause is stored as a start/end interval, not as a boolean flag, so the
 * estimates can subtract exactly the wall-clock time the power was out even
 * after the fact. Closing the interval is the resume action.
 *
 * Only one pause may be open at a time: `start()` refuses to open a second one
 * and `stop()` closes whichever is running.
 */
class UsagePause
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * The pause that is still running, or null when usage is live.
     *
     * @return array<string, mixed>|null
     */
    public function active(): ?array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM usage_pauses WHERE ended_at IS NULL ORDER BY started_at DESC, id DESC LIMIT 1'
        );
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Open a pause. Returns its id, or null when usage is already paused.
     *
     * @param string|null $at Y-m-d H:i:s override, used by tests.
     */
    public function start(int $userId, string $note = '', ?string $at = null): ?int
    {
        if ($this->active() !== null) {
            return null;
        }

        $startedAt = $at ?? (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO usage_pauses (started_at, started_by, note) VALUES (?, ?, ?)'
        );
        $stmt->execute([
            $startedAt,
            $userId > 0 ? $userId : null,
            $note !== '' ? $note : null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Close the running pause. False when usage was already live.
     */
    public function stop(int $userId, ?string $at = null): bool
    {
        $endedAt = $at ?? (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE usage_pauses SET ended_at = ?, ended_by = ? WHERE ended_at IS NULL'
        );
        $stmt->execute([
            $endedAt,
            $userId > 0 ? $userId : null,
        ]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Whether usage is paused at the given moment (Y-m-d H:i:s).
     */
    public function isPausedAt(string $moment): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM usage_pauses
             WHERE started_at <= ? AND (ended_at IS NULL OR ended_at > ?) LIMIT 1'
        );
        $stmt->execute([$moment, $moment]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Pause intervals overlapping [$from, $to], clipped to that window, as
     * unix timestamps. A pause that is still running is treated as ending at
     * the window end, so the caller can clip it further to "now".
     *
     * @return array<int, array{start: int, end: int}>
     */
    public function intervals(string $from, string $to): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT started_at, ended_at FROM usage_pauses
             WHERE started_at <= ? AND (ended_at IS NULL OR ended_at >= ?)
             ORDER BY started_at ASC, id ASC'
        );
        $stmt->execute([$to, $from]);

        $windowStart = (int) strtotime($from);
        $windowEnd = (int) strtotime($to);
        $intervals = [];

        foreach ($stmt->fetchAll() as $row) {
            $start = max($windowStart, (int) strtotime((string) $row['started_at']));
            $end = $row['ended_at'] === null
                ? $windowEnd
                : min($windowEnd, (int) strtotime((string) $row['ended_at']));

            if ($end > $start) {
                $intervals[] = ['start' => $start, 'end' => $end];
            }
        }

        return $intervals;
    }

    /**
     * "Nov 29, 2026 10:12 AM", used by the pause banner.
     */
    public static function formatMoment(string $moment): string
    {
        $stamp = strtotime($moment);

        return $stamp === false ? $moment : date('M j, Y g:i A', $stamp);
    }

    /**
     * Human duration of a pause, e.g. "1 h 12 min". The end defaults to now.
     */
    public static function duration(string $startedAt, ?string $endedAt = null): string
    {
        $start = strtotime($startedAt);
        $end = $endedAt !== null ? strtotime($endedAt) : time();

        if ($start === false || $end === false || $end <= $start) {
            return 'less than a minute';
        }

        $minutes = (int) floor(($end - $start) / 60);
        if ($minutes < 1) {
            return 'less than a minute';
        }
        if ($minutes < 60) {
            return $minutes . ' min';
        }

        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return $rest === 0 ? $hours . ' h' : $hours . ' h ' . $rest . ' min';
    }
}
