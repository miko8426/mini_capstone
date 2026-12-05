<?php

declare(strict_types=1);

/**
 * Migration runner tests.
 *
 * Covers filename ordering, statement splitting, run order, the bookkeeping
 * table, dry runs, baselining an existing installation, change detection, and
 * how a failing migration stops the run without being recorded.
 *
 * Uses an in-memory SQLite database so the runner can be checked without a
 * running MySQL server. Run: php tests/migration_runner_test.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\MigrationRunner;

$failures = 0;
$checks = 0;

function check(string $label, bool $condition): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        echo "  PASS  {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL  {$label}\n";
}

function newPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
}

/**
 * @param array<string, string> $files filename => contents
 */
function makeMigrations(array $files): string
{
    $directory = sys_get_temp_dir() . '/eco_migrations_' . bin2hex(random_bytes(6));
    mkdir($directory, 0777, true);
    foreach ($files as $name => $contents) {
        file_put_contents($directory . '/' . $name, $contents);
    }

    return $directory;
}

function removeTree(string $directory): void
{
    foreach (glob($directory . '/*') ?: [] as $path) {
        is_dir($path) ? removeTree($path) : unlink($path);
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}

function tableExists(PDO $pdo, string $table): bool
{
    try {
        $pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
        return true;
    } catch (Throwable) {
        return false;
    }
}

// --- Statement splitting ---------------------------------------------------

$file = <<<'SQL'
-- Migration header comment; with a semicolon in it
CREATE TABLE `widgets` (
    `id` INTEGER PRIMARY KEY, -- trailing comment
    `name` TEXT
);
USE `eco_metrics_db`;
INSERT INTO `widgets` (`id`, `name`) VALUES (1, 'semi;colon');
/* a block
   comment; still a comment */
SQL;

$statements = MigrationRunner::splitStatements($file);
check('splits a commented file into its three statements', count($statements) === 3);
check('comment text is dropped', !str_contains(implode(' ', $statements), 'header comment'));
check(
    'a semicolon inside a quoted value does not split the statement',
    ($statements[2] ?? '') === "INSERT INTO `widgets` (`id`, `name`) VALUES (1, 'semi;colon')"
);
check('block comments are removed', !str_contains(implode(' ', $statements), 'block'));
check(
    'backticked identifiers keep the statement intact',
    str_contains($statements[0] ?? '', '`widgets`')
);
check('an escaped doubled quote stays inside the literal', MigrationRunner::splitStatements(
    "INSERT INTO t (v) VALUES ('it''s; fine');"
) === ["INSERT INTO t (v) VALUES ('it''s; fine')"]);
check('a trailing statement without a semicolon is kept', MigrationRunner::splitStatements('SELECT 1') === ['SELECT 1']);
check('blank and comment-only files produce no statements', MigrationRunner::splitStatements("-- nothing here\n\n") === []);

// --- Ordering and checksums ------------------------------------------------

$directory = makeMigrations([
    '2026_02_02_second.sql' => "CREATE TABLE second (id INTEGER PRIMARY KEY);",
    '2026_01_01_first.sql'  => "CREATE TABLE first (id INTEGER PRIMARY KEY);",
    '2026_03_03_third.sql'  => "CREATE TABLE third (id INTEGER PRIMARY KEY);",
    'notes.txt'             => 'ignored',
]);
mkdir($directory . '/nested');
file_put_contents($directory . '/nested/2026_04_04_nested.sql', 'CREATE TABLE nested (id INTEGER PRIMARY KEY);');
file_put_contents($directory . '/2026_05_05_reading.txt', 'CREATE TABLE ignored (id INTEGER PRIMARY KEY);');

$pdo = newPdo();
$runner = new MigrationRunner($pdo, $directory);

check('files are returned in name order', $runner->files() === [
    '2026_01_01_first.sql',
    '2026_02_02_second.sql',
    '2026_03_03_third.sql',
]);
check('non-SQL files are ignored', !in_array('notes.txt', $runner->files(), true));
check('subdirectories are ignored', !in_array('2026_04_04_nested.sql', $runner->files(), true));
check('checksum is the sha256 of the file contents', MigrationRunner::checksum('abc') === hash('sha256', 'abc'));
check('nothing is recorded before anything has run', $runner->applied() === []);
check('pending lists every file before anything has run', $runner->pending() === [
    '2026_01_01_first.sql',
    '2026_02_02_second.sql',
    '2026_03_03_third.sql',
]);

// --- Dry run ---------------------------------------------------------------

$dryPdo = newPdo();
$dryDirectory = makeMigrations([
    '2026_01_01_alpha.sql' => 'CREATE TABLE alpha (id INTEGER PRIMARY KEY);',
]);
$dryResult = (new MigrationRunner($dryPdo, $dryDirectory))->run(true);
check('a dry run lists the pending file', $dryResult['applied'] === ['2026_01_01_alpha.sql']);
check('a dry run executes nothing', !tableExists($dryPdo, 'alpha'));
check('a dry run still creates the tracking table', tableExists($dryPdo, MigrationRunner::TABLE));

// --- Running ---------------------------------------------------------------

$runDirectory = makeMigrations([
    '2026_01_01_first.sql' => "-- first\nCREATE TABLE first (id INTEGER PRIMARY KEY);\nINSERT INTO first (id) VALUES (1);",
    '2026_02_02_second.sql' => 'ALTER TABLE first ADD COLUMN label VARCHAR(20);',
]);
$runPdo = newPdo();
$runRunner = new MigrationRunner($runPdo, $runDirectory);

$firstRun = $runRunner->run();
check('the first run applies every file', $firstRun['applied'] === ['2026_01_01_first.sql', '2026_02_02_second.sql']);
check('the first run uses batch 1', $firstRun['batch'] === 1);
check('the run leaves no failure behind', $firstRun['failed'] === null);
check('the migration really ran', tableExists($runPdo, 'first') && tableExists($runPdo, MigrationRunner::TABLE));
check(
    'every statement in a file runs',
    (int) $runPdo->query('SELECT COUNT(*) FROM first')->fetchColumn() === 1
);
check(
    'a later file sees the earlier file\'s table',
    in_array('label', $runPdo->query('PRAGMA table_info(first)')->fetchAll(PDO::FETCH_COLUMN, 1), true)
);
check('both files are recorded', array_keys($runRunner->applied()) === ['2026_01_01_first.sql', '2026_02_02_second.sql']);
check('recorded rows carry the batch number', $runRunner->applied()['2026_01_01_first.sql']['batch'] === 1);

$secondRun = $runRunner->run();
check('a second run applies nothing', $secondRun['applied'] === [] && $secondRun['batch'] === 0);
check('a second run keeps the recorded rows', count($runRunner->applied()) === 2);

// --- A new file arrives ----------------------------------------------------

file_put_contents($runDirectory . '/2026_03_03_third.sql', 'CREATE TABLE third (id INTEGER PRIMARY KEY);');
check('only the new file is pending', $runRunner->pending() === ['2026_03_03_third.sql']);
$thirdRun = $runRunner->run();
check('the new file runs in the next batch', $thirdRun['applied'] === ['2026_03_03_third.sql'] && $thirdRun['batch'] === 2);
check('earlier migrations keep their original batch', $runRunner->applied()['2026_01_01_first.sql']['batch'] === 1);

// --- Change detection ------------------------------------------------------

check('an unchanged file is not reported as modified', $runRunner->modified() === []);
file_put_contents($runDirectory . '/2026_02_02_second.sql', 'ALTER TABLE first ADD COLUMN renamed VARCHAR(20);');
check('changing an applied file is reported', $runRunner->modified() === ['2026_02_02_second.sql']);
$states = array_column($runRunner->status(), 'state', 'migration');
check('status marks the edited file as modified', $states['2026_02_02_second.sql'] === 'modified');
check('status marks untouched files as applied', $states['2026_01_01_first.sql'] === 'applied');
check('a modified file is not pending again', !in_array('2026_02_02_second.sql', $runRunner->pending(), true));

// --- Failure handling ------------------------------------------------------

$failDirectory = makeMigrations([
    '2026_01_01_ok.sql'     => 'CREATE TABLE ok (id INTEGER PRIMARY KEY);',
    '2026_02_02_broken.sql' => "CREATE TABLE broken (id INTEGER PRIMARY KEY);\nTHIS IS NOT SQL;",
    '2026_03_03_after.sql'  => 'CREATE TABLE after_failure (id INTEGER PRIMARY KEY);',
]);
$failPdo = newPdo();
$failRunner = new MigrationRunner($failPdo, $failDirectory);
$failResult = $failRunner->run();

check('a failing migration is reported', $failResult['failed']['migration'] === '2026_02_02_broken.sql');
check('the failure message names the broken statement', str_contains(strtoupper($failResult['failed']['message']), 'THIS'));
check('files before the failure stay applied', $failResult['applied'] === ['2026_01_01_ok.sql']);
check('the failing file is not recorded', !isset($failRunner->applied()['2026_02_02_broken.sql']));
check('files after the failure are not attempted', !in_array('2026_03_03_after.sql', array_keys($failRunner->applied()), true));
check('the failing file stays pending', in_array('2026_02_02_broken.sql', $failRunner->pending(), true));

file_put_contents($failDirectory . '/2026_02_02_broken.sql', 'CREATE TABLE repaired (id INTEGER PRIMARY KEY);');
$retry = $failRunner->run();
check(
    'fixing the file retries it and continues',
    $retry['applied'] === ['2026_02_02_broken.sql', '2026_03_03_after.sql'] && $retry['failed'] === null
);

// --- Baseline --------------------------------------------------------------

$baselineDirectory = makeMigrations([
    '2026_01_01_existing.sql' => 'CREATE TABLE never_created (id INTEGER PRIMARY KEY);',
    '2026_02_02_existing.sql' => 'THIS WOULD FAIL;',
]);
$baselinePdo = newPdo();
$baselineRunner = new MigrationRunner($baselinePdo, $baselineDirectory);

check('baseline records every file', $baselineRunner->baseline() === ['2026_01_01_existing.sql', '2026_02_02_existing.sql']);
check('baseline executes nothing', !tableExists($baselinePdo, 'never_created'));
check('baseline leaves nothing pending', $baselineRunner->pending() === []);
check('a run after baseline applies nothing', $baselineRunner->run()['applied'] === []);
check('a second baseline records nothing', $baselineRunner->baseline() === []);
check('baseline files still carry a checksum', $baselineRunner->applied()['2026_01_01_existing.sql']['checksum'] === MigrationRunner::checksum('CREATE TABLE never_created (id INTEGER PRIMARY KEY);'));

file_put_contents($baselineDirectory . '/2026_03_03_new.sql', 'CREATE TABLE new_table (id INTEGER PRIMARY KEY);');
$afterBaseline = $baselineRunner->run();
check('a file added after baseline still runs', $afterBaseline['applied'] === ['2026_03_03_new.sql'] && tableExists($baselinePdo, 'new_table'));

// --- Missing directory -----------------------------------------------------

$missing = new MigrationRunner(newPdo(), sys_get_temp_dir() . '/eco_migrations_missing_' . bin2hex(random_bytes(4)));
check('a missing migrations directory has no files', $missing->files() === [] && $missing->pending() === []);

// --- Cleanup ---------------------------------------------------------------

foreach ([$directory, $dryDirectory, $runDirectory, $failDirectory, $baselineDirectory] as $path) {
    removeTree($path);
}

echo "\n{$checks} checks, {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);
