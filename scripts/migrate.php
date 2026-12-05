#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Applies database/migrations/*.sql in filename order and records each one in
 * the schema_migrations table, so no file is ever run twice.
 *
 * Usage:
 *   php scripts/migrate.php                 # apply every pending migration
 *   php scripts/migrate.php --status        # show each file and whether it ran
 *   php scripts/migrate.php --dry-run       # list what would be applied
 *   php scripts/migrate.php --baseline      # record current files without running them
 *
 * Run --baseline once on an installation whose migrations were applied by hand:
 * the files already exist in the database, so recording them starts the
 * bookkeeping without repeating any ALTER TABLE. Afterwards, adding a new .sql
 * file and running this script is all a schema change needs.
 */

require __DIR__ . '/../vendor/autoload.php';

use App\Models\Database;
use App\Services\MigrationRunner;

$arguments = array_slice($argv, 1);

$usage = "Usage: php scripts/migrate.php [--status] [--dry-run] [--baseline]\n";

if (in_array('--help', $arguments, true) || in_array('-h', $arguments, true)) {
    fwrite(STDOUT, $usage);
    exit(0);
}

$known = ['--status', '--dry-run', '-n', '--baseline'];
foreach ($arguments as $argument) {
    if (!in_array($argument, $known, true)) {
        fwrite(STDERR, "Unknown option: {$argument}\n" . $usage);
        exit(1);
    }
}

$status = in_array('--status', $arguments, true);
$dryRun = in_array('--dry-run', $arguments, true) || in_array('-n', $arguments, true);
$baseline = in_array('--baseline', $arguments, true);

try {
    $pdo = Database::getInstance()->getConnection();
    $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot connect to the database: ' . $exception->getMessage() . "\n");
    exit(1);
}

$runner = new MigrationRunner($pdo, __DIR__ . '/../database/migrations');

printf("Database: %s (%d migration file(s))\n\n", $database !== '' ? $database : '(none selected)', count($runner->files()));

if ($status) {
    $rows = $runner->status();
    if ($rows === []) {
        fwrite(STDOUT, "No migration files found in database/migrations/.\n");
        exit(0);
    }

    printf("%-46s %-9s %-19s %s\n", 'Migration', 'State', 'Applied at', 'Batch');
    printf("%'-46s %'-9s %'-19s %'-5s\n", '', '', '', '');
    foreach ($rows as $row) {
        printf(
            "%-46s %-9s %-19s %s\n",
            $row['migration'],
            $row['state'],
            $row['applied_at'] !== '' ? $row['applied_at'] : '-',
            $row['batch'] > 0 ? (string) $row['batch'] : '-'
        );
    }

    $counts = array_count_values(array_column($rows, 'state'));
    printf(
        "\n%d applied, %d pending, %d changed since they were applied.\n",
        $counts['applied'] ?? 0,
        $counts['pending'] ?? 0,
        $counts['modified'] ?? 0
    );
    exit(0);
}

if ($baseline) {
    $records = $runner->files();
    $applied = $runner->applied();
    $outstanding = array_values(array_filter($records, static fn (string $file): bool => !isset($applied[$file])));

    if ($dryRun) {
        if ($outstanding === []) {
            fwrite(STDOUT, "Nothing to record: every migration file is already tracked.\n");
            exit(0);
        }
        printf("Would record %d file(s) without running them:\n", count($outstanding));
        foreach ($outstanding as $file) {
            printf("  %s\n", $file);
        }
        exit(0);
    }

    $recorded = $runner->baseline();
    if ($recorded === []) {
        fwrite(STDOUT, "Nothing to record: every migration file is already tracked.\n");
        exit(0);
    }
    printf("Recorded %d migration(s) as already applied:\n", count($recorded));
    foreach ($recorded as $file) {
        printf("  %s\n", $file);
    }
    fwrite(STDOUT, "\nNothing was executed. New .sql files will be applied by `php scripts/migrate.php`.\n");
    exit(0);
}

if (!$dryRun && $runner->files() !== [] && !$runner->tracked()) {
    // Every file would run again, which means repeating ALTER TABLE statements
    // an existing installation already applied by hand.
    fwrite(STDERR, "This database has no " . MigrationRunner::TABLE . " table yet, so all " . count($runner->files()) . " file(s) look unapplied.\n");
    fwrite(STDERR, "If they already exist in the database, record them first without running them:\n");
    fwrite(STDERR, "  php scripts/migrate.php --baseline\n");
    fwrite(STDERR, "Then this command applies only files that are still new.\n");
    exit(1);
}

$result = $runner->run($dryRun);

if ($result['applied'] !== []) {
    printf(
        "%s %d migration(s) in batch %d:\n",
        $dryRun ? 'Would apply' : 'Applying',
        count($result['applied']),
        $result['batch']
    );
    foreach ($result['applied'] as $file) {
        printf("  %s\n", $file);
    }
} else {
    fwrite(STDOUT, "Nothing to apply: every migration file is already recorded.\n");
}

if ($result['failed'] !== null) {
    fwrite(STDERR, "\nMigration failed: " . $result['failed']['migration'] . "\n");
    fwrite(STDERR, '  ' . $result['failed']['message'] . "\n");
    fwrite(STDERR, "It was not recorded, so fixing the file and running again retries only that migration.\n");
    exit(1);
}

if ($dryRun) {
    fwrite(STDOUT, "\nDry run: nothing was written.\n");
} elseif ($result['applied'] !== []) {
    fwrite(STDOUT, "\nDone. Each file is now recorded in schema_migrations.\n");
}

exit(0);
