<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Applies the hand-written SQL files in database/migrations/ in filename order.
 *
 * A `schema_migrations` table records which files have run, so a file is never
 * applied twice and `--status` can show what is still outstanding. The table is
 * created on first use. Existing installations, whose files were applied by
 * hand, record the current set once with `baseline()` instead of re-running it.
 *
 * Each file may hold several statements and SQL comments; they are split before
 * execution because PDO runs one statement at a time.
 */
class MigrationRunner
{
    public const TABLE = 'schema_migrations';

    private PDO $pdo;

    private string $directory;

    public function __construct(PDO $pdo, string $directory)
    {
        $this->pdo = $pdo;
        $this->directory = rtrim($directory, '/\\');
    }

    /**
     * Creates the bookkeeping table if it is not there yet.
     */
    public function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . 'migration VARCHAR(190) NOT NULL PRIMARY KEY, '
            . 'checksum VARCHAR(64) NOT NULL, '
            . 'batch INT NOT NULL, '
            . 'applied_at DATETIME NOT NULL'
            . ')'
        );
    }

    /**
     * Migration filenames in the order they must run, which is their name order.
     *
     * @return list<string>
     */
    public function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $files = [];
        foreach (scandir($this->directory) ?: [] as $entry) {
            if (str_ends_with(strtolower($entry), '.sql') && is_file($this->directory . '/' . $entry)) {
                $files[] = $entry;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Recorded migrations keyed by filename.
     *
     * @return array<string, array{checksum: string, batch: int, applied_at: string}>
     */
    public function applied(): array
    {
        if (!$this->tracked()) {
            return [];
        }

        $rows = [];
        foreach ($this->pdo->query('SELECT migration, checksum, batch, applied_at FROM ' . self::TABLE)->fetchAll() as $row) {
            $rows[(string) $row['migration']] = [
                'checksum'   => (string) $row['checksum'],
                'batch'      => (int) $row['batch'],
                'applied_at' => (string) $row['applied_at'],
            ];
        }

        return $rows;
    }

    /**
     * Files that have not been recorded yet, in run order.
     *
     * @return list<string>
     */
    public function pending(): array
    {
        $applied = $this->applied();
        $pending = [];
        foreach ($this->files() as $file) {
            if (!isset($applied[$file])) {
                $pending[] = $file;
            }
        }

        return $pending;
    }

    /**
     * Recorded files whose contents changed after they were applied.
     *
     * @return list<string>
     */
    public function modified(): array
    {
        $applied = $this->applied();
        $modified = [];
        foreach ($this->files() as $file) {
            if (isset($applied[$file]) && $applied[$file]['checksum'] !== self::checksum($this->contents($file))) {
                $modified[] = $file;
            }
        }

        return $modified;
    }

    /**
     * Every file with its current state, for `--status`.
     *
     * @return list<array{migration: string, state: string, batch: int, applied_at: string}>
     */
    public function status(): array
    {
        $applied = $this->applied();
        $rows = [];
        foreach ($this->files() as $file) {
            $record = $applied[$file] ?? null;
            $state = 'pending';
            if ($record !== null) {
                $state = $record['checksum'] === self::checksum($this->contents($file)) ? 'applied' : 'modified';
            }
            $rows[] = [
                'migration'  => $file,
                'state'      => $state,
                'batch'      => $record['batch'] ?? 0,
                'applied_at' => $record['applied_at'] ?? '',
            ];
        }

        return $rows;
    }

    /**
     * Records every current file as applied without running it.
     *
     * This is how an existing installation with hand-applied migrations joins
     * the bookkeeping without repeating the ALTER TABLE statements.
     *
     * @return list<string> filenames recorded
     */
    public function baseline(): array
    {
        $this->ensureTable();
        $applied = $this->applied();
        $batch = $this->nextBatch();

        $recorded = [];
        foreach ($this->files() as $file) {
            if (isset($applied[$file])) {
                continue;
            }
            $this->record($file, self::checksum($this->contents($file)), $batch);
            $recorded[] = $file;
        }

        return $recorded;
    }

    /**
     * Applies pending files in order, stopping at the first failure.
     *
     * @return array{applied: list<string>, failed: array{migration: string, message: string}|null, batch: int}
     */
    public function run(bool $dryRun = false): array
    {
        $this->ensureTable();
        $pending = $this->pending();
        $result = ['applied' => [], 'failed' => null, 'batch' => 0];

        if ($pending === []) {
            return $result;
        }

        $batch = $this->nextBatch();
        $result['batch'] = $batch;

        foreach ($pending as $file) {
            $sql = $this->contents($file);

            if ($dryRun) {
                $result['applied'][] = $file;
                continue;
            }

            try {
                foreach (self::splitStatements($sql) as $statement) {
                    $this->pdo->exec($statement);
                }
            } catch (Throwable $exception) {
                // Nothing is recorded, so the fixed file is picked up next run.
                $result['failed'] = ['migration' => $file, 'message' => $exception->getMessage()];
                break;
            }

            $this->record($file, self::checksum($sql), $batch);
            $result['applied'][] = $file;
        }

        return $result;
    }

    /**
     * Splits a migration file into single statements.
     *
     * Comments are dropped, and a semicolon inside a quoted value does not end
     * the statement.
     *
     * @return list<string>
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $quote = null;

        for ($index = 0; $index < $length; $index++) {
            $character = $sql[$index];

            if ($quote !== null) {
                $current .= $character;
                if ($character === '\\' && $quote !== '`' && $index + 1 < $length) {
                    $current .= $sql[++$index];
                    continue;
                }
                if ($character === $quote) {
                    if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                        // Two quotes in a row are an escaped quote, not the end.
                        $current .= $sql[++$index];
                        continue;
                    }
                    $quote = null;
                }
                continue;
            }

            if ($character === '-' && ($sql[$index + 1] ?? '') === '-') {
                while ($index < $length && $sql[$index] !== "\n") {
                    $index++;
                }
                $current .= "\n";
                continue;
            }

            if ($character === '/' && ($sql[$index + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $index + 2);
                $index = $end === false ? $length : $end + 1;
                $current .= ' ';
                continue;
            }

            if ($character === "'" || $character === '"' || $character === '`') {
                $quote = $character;
                $current .= $character;
                continue;
            }

            if ($character === ';') {
                $statement = trim($current);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $current = '';
                continue;
            }

            $current .= $character;
        }

        $statement = trim($current);
        if ($statement !== '') {
            $statements[] = $statement;
        }

        return $statements;
    }

    public static function checksum(string $contents): string
    {
        return hash('sha256', $contents);
    }

    /**
     * Whether the bookkeeping table exists yet.
     */
    public function tracked(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM ' . self::TABLE . ' LIMIT 1');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function nextBatch(): int
    {
        return (int) $this->pdo->query('SELECT COALESCE(MAX(batch), 0) FROM ' . self::TABLE)->fetchColumn() + 1;
    }

    private function record(string $file, string $checksum, int $batch): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO ' . self::TABLE . ' (migration, checksum, batch, applied_at) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$file, $checksum, $batch, date('Y-m-d H:i:s')]);
    }

    private function contents(string $file): string
    {
        return (string) file_get_contents($this->directory . '/' . $file);
    }
}
