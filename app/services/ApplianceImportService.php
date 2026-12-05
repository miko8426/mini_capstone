<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\Auth;
use App\Models\Appliance;
use App\Models\Database;
use App\Models\Organization;
use DOMDocument;
use DOMXPath;
use PDO;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Bulk appliance import from CSV or Excel (.xlsx) files.
 *
 * Files are parsed into rows and validated row by row against the same rules
 * the manual form applies, so nothing is written until the data is confirmed.
 */
class ApplianceImportService
{
    public const MAX_ROWS = 500;
    public const MAX_BYTES = 2097152; // 2 MB

    /** Canonical column => heading shown in templates and documentation. */
    public const COLUMNS = [
        'equipment_type' => 'Office Equipment Type',
        'name' => 'Appliance Name',
        'brand_model' => 'Brand / Model',
        'serial_number' => 'Serial Number',
        'campus' => 'Campus',
        'office' => 'Office / Assigned Location',
        'quantity' => 'Quantity',
        'voltage' => 'Voltage (V)',
        'wattage' => 'Wattage (W)',
        'daily_operating_hours' => 'Daily Hours',
        'days_per_month' => 'Days per Month',
        'year_purchased' => 'Year Purchase',
        'usage_frequency' => 'Frequency',
        'status' => 'Status',
        'remarks' => 'Remarks',
        'consumption_per_day' => 'Consumption per Day (kWh)',
        'total_consumption' => 'Total Consumption (kWh)',
    ];

    public const REQUIRED_COLUMNS = [
        'quantity',
        'wattage',
        'daily_operating_hours',
    ];

    /** Accepted heading aliases, already normalized. */
    private const ALIASES = [
        'equipment_type' => ['office equipment type', 'equipment type', 'appliance type', 'equipment'],
        'name' => ['name', 'appliance', 'appliance name', 'item', 'item name'],
        'brand_model' => ['brand', 'brand model', 'model', 'brand or model'],
        'serial_number' => ['serial number', 'serial no', 'serial', 'serial no.', 'serial #'],
        'campus' => ['campus', 'campus name'],
        'office' => ['office', 'office name', 'department', 'assigned location', 'location', 'office assigned location'],
        'quantity' => ['quantity', 'qty', 'units', 'unit count', 'count'],
        'voltage' => ['voltage', 'voltage v', 'volts'],
        'wattage' => ['wattage', 'wattage w', 'watts', 'rating watts', 'rating', 'rating w', 'power', 'power w'],
        'daily_operating_hours' => ['daily hours', 'hours', 'hours per day', 'daily operating hours', 'operating hours', 'operation hours per day', 'hrs per day'],
        'days_per_month' => ['days per month', 'days month', 'monthly days', 'days used', 'days'],
        'year_purchased' => ['year purchase', 'year purchased', 'purchase year'],
        'usage_frequency' => ['usage frequency', 'frequency'],
        'status' => ['status', 'condition', 'operational status'],
        'remarks' => ['remarks', 'remark', 'notes', 'note'],
        'consumption_per_day' => ['consumption per day kwh', 'consumption per day', 'daily consumption kwh', 'daily consumption'],
        'total_consumption' => ['total consumption kwh', 'total consumption'],
    ];

    private Appliance $appliances;
    private Organization $organization;
    private PDO $pdo;

    public function __construct(
        ?Appliance $appliances = null,
        ?Organization $organization = null,
        ?PDO $pdo = null
    ) {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
        $this->appliances = $appliances ?? new Appliance($this->pdo);
        $this->organization = $organization ?? new Organization($this->pdo);
    }

    /**
     * Parse an uploaded CSV or XLSX file into raw rows.
     *
     * @return array{rows: array<int, array{line: int, values: array<string, string>}>, errors: array<int, string>}
     */
    public function parse(string $path, string $filename): array
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        try {
            $table = match ($extension) {
                'csv', 'txt' => $this->readCsv($path),
                'xlsx' => $this->readXlsx($path),
                default => throw new RuntimeException('Only .csv and .xlsx files can be imported.'),
            };
        } catch (RuntimeException $e) {
            return ['rows' => [], 'errors' => [$e->getMessage()]];
        }

        return $this->rowsFromTable($table);
    }

    /**
     * Validate parsed rows against the inventory rules and the user's campus scope.
     *
     * A row without a serial number that repeats one already seen is another
     * unit of the same appliance, so its quantity joins that row instead of
     * being skipped or stored as a second appliance.
     *
     * @param array<int, array{line: int, values: array<string, string>}> $rows
     * @param array<string, int>|null $scope Empty array means unrestricted (administrator).
     * @return array{rows: array<int, array<string, mixed>>, valid: int, invalid: int, merged: int}
     */
    public function validate(array $rows, ?array $scope = null): array
    {
        $scope = $scope ?? Auth::scope();
        $lookups = $this->lookups($scope);
        $seen = [];
        $validated = [];
        $valid = 0;
        $invalid = 0;
        $merged = 0;

        foreach ($rows as $row) {
            [$data, $errors] = $this->validateRow($row['values'], $lookups, $seen);

            if ($errors !== []) {
                $invalid++;
                $validated[] = [
                    'line' => $row['line'],
                    'values' => $row['values'],
                    'data' => null,
                    'existing' => false,
                    'merged_rows' => 0,
                    'errors' => $errors,
                ];
                continue;
            }

            $key = (string) $data['_key'];
            unset($data['_key']);

            if (isset($seen[$key])) {
                // validateRow() only lets a repeated row through when it has no
                // serial number, which makes it another unit of the appliance
                // the first row describes.
                $target = $seen[$key];
                $validated[$target]['data']['quantity'] = (int) $validated[$target]['data']['quantity']
                    + (int) $data['quantity'];
                $validated[$target]['merged_rows'] = (int) $validated[$target]['merged_rows'] + 1;
                $merged++;
                $validated[] = [
                    'line' => $row['line'],
                    'values' => $row['values'],
                    'data' => null,
                    'existing' => false,
                    'merged_rows' => 0,
                    'merged_into' => $validated[$target]['line'],
                    'errors' => [],
                ];
                continue;
            }

            $valid++;
            $seen[$key] = count($validated);
            $validated[] = [
                'line' => $row['line'],
                'values' => $row['values'],
                'data' => $data,
                'existing' => (int) ($data['_existing_id'] ?? 0) > 0,
                'merged_rows' => 0,
                'errors' => [],
            ];
        }

        return ['rows' => $validated, 'valid' => $valid, 'invalid' => $invalid, 'merged' => $merged];
    }

    /**
     * Save previously validated rows inside a single transaction.
     *
     * A row whose description already exists for its office updates that
     * appliance instead of adding a second one, and every saved appliance gets
     * its usage recorded for each selected month (replacing any record that
     * month already holds).
     *
     * @param array<int, array<string, mixed>> $rows Rows as returned by validate().
     * @param string|array<int, string>|null $months Month key or keys, or null to save the appliances only.
     * @return array{inserted: int, updated: int, months: int, warnings: array<int, string>, errors: array<int, string>}
     */
    public function persist(array $rows, string|array|null $months = null, ?int $userId = null, string $source = ''): array
    {
        $selected = [];
        foreach (is_array($months) ? $months : [$months] as $month) {
            $month = trim((string) $month);
            if ($month === '') {
                continue;
            }
            if (UsageImportService::monthRange($month) === null) {
                return [
                    'inserted' => 0, 'updated' => 0, 'months' => 0, 'warnings' => [],
                    'errors' => ['Select a valid month for this file.'],
                ];
            }
            $selected[$month] = true;
        }
        $selected = array_keys($selected);
        sort($selected);

        $pdo = $this->pdo;
        $appliance = new Appliance($pdo);
        $usage = new UsageImportService($pdo);
        $inserted = 0;
        $updated = 0;
        $records = 0;
        $warnings = [];
        $skipped = [];

        try {
            $pdo->beginTransaction();

            foreach ($rows as $row) {
                if (!isset($row['data']) || !is_array($row['data'])) {
                    continue;
                }

                $data = $row['data'];
                $existingId = (int) ($data['_existing_id'] ?? 0);

                if ($existingId > 0) {
                    $appliance->update($existingId, $data);
                    $id = $existingId;
                    $updated++;
                } else {
                    $id = $appliance->create($data);
                    $inserted++;
                }

                if ($selected === []) {
                    continue;
                }

                $payload = $usage->applianceData($id, (float) $data['daily_operating_hours'], 7.0);
                if ($payload === null) {
                    continue;
                }

                $days = isset($data['days_per_month']) && $data['days_per_month'] !== null
                    ? (float) $data['days_per_month']
                    : null;

                // The sheet's figures describe each month in the range, so the
                // appliance gets one record per month, at that month's rate.
                foreach ($selected as $month) {
                    if ($usage->saveMonth($payload, $month, $userId, $source, $days) === 'skipped') {
                        $skipped[$month] = true;
                    } else {
                        $records++;
                    }
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            return [
                'inserted' => 0, 'updated' => 0, 'months' => 0, 'warnings' => [],
                'errors' => ['The import was rolled back: ' . $e->getMessage()],
            ];
        }

        if ($skipped !== []) {
            $names = array_map(
                static fn (string $key): string => date('F Y', (int) strtotime($key . '-01')),
                array_keys($skipped)
            );
            $warnings[] = sprintf(
                'No active electricity rate covers %s, so its usage was not recorded.',
                implode(', ', $names)
            );
        }

        return [
            'inserted' => $inserted,
            'updated' => $updated,
            'months' => $records,
            'warnings' => array_values(array_unique($warnings)),
            'errors' => [],
        ];
    }

    /**
     * The download template: the expected headings plus two example rows, one
     * running and one parked, so the required format is visible. The examples
     * are meant to be replaced or deleted before the file is imported.
     *
     * @param string $officeName Office the examples use, or '' for a placeholder.
     * @param string $campusName Optional campus name for the examples.
     */
    public function templateCsv(string $officeName = '', string $campusName = ''): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return implode(',', array_values(self::COLUMNS)) . PHP_EOL;
        }

        fputcsv($handle, array_values(self::COLUMNS));
        foreach ($this->templateExamples($officeName, $campusName) as $example) {
            fputcsv($handle, array_values($example));
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        // UTF-8 BOM so Excel opens the template with the correct encoding.
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Sample rows in COLUMNS order. The kWh figures follow the same formula the
     * import checks, so the examples pass validation once their office exists.
     *
     * @return array<int, array<string, string>>
     */
    private function templateExamples(string $officeName, string $campusName): array
    {
        $office = $officeName !== '' ? $officeName : 'Your Office';

        return [
            [
                'equipment_type' => '',
                'name' => 'Example Running Unit',
                'brand_model' => 'Example Model',
                'serial_number' => 'EXAMPLE-001',
                'campus' => $campusName,
                'office' => $office,
                'quantity' => '1',
                'voltage' => '220',
                'wattage' => '1500',
                'daily_operating_hours' => '8',
                'days_per_month' => '22',
                'year_purchased' => '2024',
                'usage_frequency' => 'daily',
                'status' => 'Operational',
                'remarks' => 'Example row: replace or delete',
                'consumption_per_day' => '12',
                'total_consumption' => '264',
            ],
            [
                'equipment_type' => '',
                'name' => 'Example Parked Unit',
                'brand_model' => 'Example Model',
                'serial_number' => '',
                'campus' => $campusName,
                'office' => $office,
                'quantity' => '2',
                'voltage' => '220',
                'wattage' => '20',
                'daily_operating_hours' => 'N/A',
                'days_per_month' => 'N/A',
                'year_purchased' => '2023',
                'usage_frequency' => 'daily',
                'status' => 'Non-Operational',
                'remarks' => 'Example row for a unit that is not running',
                'consumption_per_day' => 'N/A',
                'total_consumption' => 'N/A',
            ],
        ];
    }

    /**
     * @return array<int, array<int, string>> Grid of raw cells.
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('The uploaded file could not be read.');
        }

        $firstLine = (string) fgets($handle);
        $delimiter = $this->detectDelimiter($firstLine);
        rewind($handle);

        $grid = [];
        while (($record = fgetcsv($handle, null, $delimiter)) !== false) {
            if (!is_array($record)) {
                continue;
            }
            $grid[] = array_map(fn ($value): string => $this->toUtf8(trim((string) $value)), $record);
        }
        fclose($handle);

        if ($grid === []) {
            throw new RuntimeException('The uploaded CSV file is empty.');
        }

        return $grid;
    }

    /**
     * @return array<int, array<int, string>> Grid of raw cells.
     */
    private function readXlsx(string $path): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Excel import needs the PHP zip extension, which is not enabled on this server. Please use a CSV file instead.');
        }

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The uploaded file is not a readable Excel workbook. Save it as .xlsx or use CSV.');
        }

        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        $sheetXml = $this->firstWorksheet($zip);
        $zip->close();

        if ($sheetXml === null) {
            throw new RuntimeException('The Excel workbook does not contain a readable worksheet.');
        }

        $shared = $sharedXml !== false ? $this->sharedStrings($sharedXml) : [];
        $grid = $this->sheetCells($sheetXml, $shared);

        if ($grid === []) {
            throw new RuntimeException('The Excel worksheet is empty.');
        }

        return $grid;
    }

    private function firstWorksheet(ZipArchive $zip): ?string
    {
        $direct = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($direct !== false) {
            return $direct;
        }

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            if (str_starts_with($name, 'xl/worksheets/sheet') && str_ends_with($name, '.xml')) {
                $contents = $zip->getFromName($name);

                return $contents === false ? null : $contents;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function sharedStrings(string $xml): array
    {
        $document = $this->loadXml($xml);
        if ($document === null) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $strings = [];
        foreach ($xpath->query('//*[local-name()="si"]') ?: [] as $item) {
            $text = '';
            foreach ($xpath->query('.//*[local-name()="t"]', $item) ?: [] as $node) {
                $text .= $node->textContent;
            }
            $strings[] = $this->toUtf8($text);
        }

        return $strings;
    }

    /**
     * @param array<int, string> $shared
     * @return array<int, array<int, string>>
     */
    private function sheetCells(string $xml, array $shared): array
    {
        $document = $this->loadXml($xml);
        if ($document === null) {
            return [];
        }

        $xpath = new DOMXPath($document);
        $grid = [];

        foreach ($xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $rowNode) {
            $cells = [];
            foreach ($xpath->query('./*[local-name()="c"]', $rowNode) ?: [] as $cell) {
                $reference = (string) $cell->attributes->getNamedItem('r')?->nodeValue;
                $type = (string) $cell->attributes->getNamedItem('t')?->nodeValue;
                $column = $this->columnIndex($reference);
                if ($column === null) {
                    continue;
                }

                $cells[$column] = $this->cellValue($xpath, $cell, $type, $shared);
            }

            if ($cells === []) {
                continue;
            }

            ksort($cells);
            $width = max(array_keys($cells)) + 1;
            $grid[] = array_map(
                fn (int $index): string => $this->toUtf8(trim($cells[$index] ?? '')),
                range(0, $width - 1)
            );
        }

        return $grid;
    }

    /**
     * @param array<int, string> $shared
     */
    private function cellValue(DOMXPath $xpath, \DOMNode $cell, string $type, array $shared): string
    {
        if ($type === 'inlineStr') {
            $text = '';
            foreach ($xpath->query('.//*[local-name()="t"]', $cell) ?: [] as $node) {
                $text .= $node->textContent;
            }

            return $text;
        }

        $valueNode = $xpath->query('./*[local-name()="v"]', $cell)?->item(0);
        $raw = $valueNode?->textContent ?? '';

        if ($type === 's') {
            return $shared[(int) $raw] ?? '';
        }
        if ($type === 'b') {
            return $raw === '1' ? 'yes' : 'no';
        }

        return $raw;
    }

    /**
     * "B7" => 1 (zero-based column index).
     */
    private function columnIndex(string $reference): ?int
    {
        if (preg_match('/^([A-Z]+)/i', $reference, $matches) !== 1) {
            return null;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    private function loadXml(string $xml): ?DOMDocument
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    /**
     * Turn a raw cell grid into keyed rows using the header row.
     *
     * @param array<int, array<int, string>> $grid
     * @return array{rows: array<int, array{line: int, values: array<string, string>}>, errors: array<int, string>}
     */
    private function rowsFromTable(array $grid): array
    {
        $header = null;
        $headerLine = 0;
        $rows = [];

        foreach ($grid as $index => $cells) {
            $cells = array_map(fn ($value): string => $this->toUtf8(trim((string) $value)), $cells);

            if (implode('', $cells) === '') {
                continue;
            }

            if ($header === null) {
                [$candidate, $missing, $recognised] = $this->mapHeaders($cells);
                if ($missing !== []) {
                    // Spreadsheets exported from Excel often carry a title row
                    // ("MONTH OF : JANUARY 2026") above the real headings, so
                    // keep looking for the header row instead of failing early.
                    if ($recognised < 2 && $index < 8) {
                        continue;
                    }
                    $labels = array_map(static fn (string $key): string => self::COLUMNS[$key], $missing);

                    return [
                        'rows' => [],
                        'errors' => ['The file is missing required column(s): ' . implode(', ', $labels) . '. Download the template to see the expected headings.'],
                    ];
                }
                $header = $candidate;
                $headerLine = $index + 1;
                continue;
            }

            $values = [];
            foreach ($header as $columnIndex => $column) {
                if ($column !== null) {
                    $values[$column] = $cells[$columnIndex] ?? '';
                }
            }

            if (implode('', $values) === '') {
                continue;
            }

            $rows[] = ['line' => $index + 1, 'values' => $values];

            if (count($rows) > self::MAX_ROWS) {
                return [
                    'rows' => [],
                    'errors' => ['The file contains more than ' . self::MAX_ROWS . ' rows. Split it into smaller files.'],
                ];
            }
        }

        if ($header === null) {
            return ['rows' => [], 'errors' => ['The file does not contain a header row.']];
        }

        if ($rows === []) {
            return ['rows' => [], 'errors' => ['No data rows were found below the header row (line ' . $headerLine . ').']];
        }

        return ['rows' => $rows, 'errors' => []];
    }

    /**
     * Map header cells to canonical column names.
     *
     * @param array<int, string> $cells
     * @return array{0: array<int, string|null>, 1: array<int, string>, 2: int}
     */
    private function mapHeaders(array $cells): array
    {
        $map = [];
        foreach ($cells as $index => $cell) {
            $normalized = $this->norm($cell);
            $column = null;
            if ($normalized !== '') {
                foreach (self::ALIASES as $key => $aliases) {
                    if (in_array($normalized, $aliases, true)) {
                        $column = $key;
                        break;
                    }
                }
                // "TOTAL CONSUMPTION JANUARY (kWh)" ends the sheet and carries
                // the month name, so the heading is matched by its prefix.
                if ($column === null && str_starts_with($normalized, 'total consumption')) {
                    $column = 'total_consumption';
                }
                // The sheet's status heading spells out its values:
                // "STATUS (Operational/ Non-Operational)".
                if ($column === null && str_starts_with($normalized, 'status')) {
                    $column = 'status';
                }
            }
            // Ignore duplicated headings instead of overwriting a column.
            if ($column !== null && in_array($column, $map, true)) {
                $column = null;
            }
            $map[$index] = $column;
        }

        $recognised = count(array_filter($map, static fn (?string $column): bool => $column !== null));
        $missing = array_values(array_filter(
            self::REQUIRED_COLUMNS,
            static fn (string $key): bool => !in_array($key, $map, true)
        ));

        // A row needs a description; the sheet's Brand/Model or Equipment Type
        // heading satisfies it just like the template's Appliance Name.
        if (!in_array('name', $map, true)
            && !in_array('brand_model', $map, true)
            && !in_array('equipment_type', $map, true)) {
            $missing[] = 'name';
        }

        return [$map, $missing, $recognised];
    }

    private function detectDelimiter(string $line): string
    {
        $candidates = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
        foreach ($candidates as $delimiter => $_) {
            $candidates[$delimiter] = substr_count($line, $delimiter);
        }
        arsort($candidates);
        $best = (string) array_key_first($candidates);

        return $candidates[$best] > 0 ? $best : ',';
    }

    /**
     * @param array<string, string> $values
     * @param array<string, mixed> $lookups
     * @param array<string, bool> $seen
     * @return array{0: array<string, mixed>, 1: array<int, string>}
     */
    private function validateRow(array $values, array $lookups, array $seen): array
    {
        $errors = [];
        $value = static fn (string $key): string => trim((string) ($values[$key] ?? ''));

        $equipmentType = $value('equipment_type');
        $brand = $value('brand_model');
        $name = $value('name');
        if ($name === '') {
            $name = $brand !== '' ? $brand : $equipmentType;
        }

        if ($name === '') {
            $errors[] = 'Appliance name is required. Fill in Brand/Model or Office Equipment Type.';
        } elseif (mb_strlen($name) > 100) {
            $errors[] = 'Appliance name must not exceed 100 characters.';
        }

        if (mb_strlen($brand) > 100) {
            $errors[] = 'Brand / model must not exceed 100 characters.';
        }

        // Unit details the sheet records next to every item. They are checked
        // here so a malformed file is caught before anything is stored.
        $serial = $value('serial_number');
        if (mb_strlen($serial) > 100) {
            $errors[] = 'Serial number must not exceed 100 characters.';
        }

        $remarks = $value('remarks');
        if (mb_strlen($remarks) > 255) {
            $errors[] = 'Remarks must not exceed 255 characters.';
        }

        $yearRaw = $value('year_purchased');
        $yearPurchased = $yearRaw === '' ? null : $this->intValue($yearRaw);
        if ($yearRaw !== '' && ($yearPurchased === null || $yearPurchased < 1900 || $yearPurchased > (int) date('Y') + 1)) {
            $errors[] = sprintf('Year Purchase "%s" must be a year between 1900 and %d.', $yearRaw, (int) date('Y') + 1);
        }

        // Status decides whether a blank hours/days cell means "not running".
        $statusRaw = $value('status');
        $statusToken = $this->token($statusRaw);
        if ($statusToken === '' || $statusToken === 'operational') {
            $status = 'active';
        } elseif (in_array($statusToken, ['non_operational', 'nonoperational', 'not_operational', 'inoperative'], true)) {
            $status = 'under_maintenance';
        } elseif (in_array($statusToken, Appliance::STATUSES, true)) {
            $status = $statusToken;
        } else {
            $status = 'active';
            $errors[] = sprintf(
                'Status "%s" is not valid. Use Operational, Non-Operational, or one of: %s.',
                $statusRaw,
                implode(', ', Appliance::STATUSES)
            );
        }
        $notRunning = $status !== 'active';

        // Campus, then office. Both have to be registered already: a row is
        // refused rather than filed under some other office.
        $campusId = 0;
        $campusName = $value('campus');
        if ($campusName !== '') {
            $campusId = (int) ($lookups['campuses'][$this->norm($campusName)] ?? 0);
            if ($campusId === 0) {
                $errors[] = sprintf(
                    'Campus "%s" does not exist or is outside your assigned campus. Available: %s.',
                    $campusName,
                    $lookups['campus_names'] === [] ? 'none' : implode(', ', $lookups['campus_names'])
                );
            }
        }

        $office = null;
        $locationMatched = false;
        $officeName = $value('office');
        if ($officeName !== '') {
            $matches = $lookups['offices'][$this->norm($officeName)] ?? [];
            if ($campusId > 0) {
                $matches = array_values(array_filter(
                    $matches,
                    static fn (array $candidate): bool => $candidate['campus_id'] === $campusId
                ));
            }

            if (count($matches) > 1) {
                $errors[] = sprintf('Office "%s" exists in more than one campus. Fill in the Campus column to pick one.', $officeName);
            } elseif (count($matches) === 1) {
                $office = $matches[0];
                $locationMatched = true;
            }
        }

        if ($office === null) {
            $reason = $officeName === ''
                ? 'Office is required.'
                : sprintf('Office "%s" was not found%s.', $officeName, $campusId > 0 ? ' in the selected campus' : '');
            $errors[] = sprintf(
                '%s Fill in a registered Assigned Location or add the office first. Available: %s.',
                $reason,
                $lookups['office_names'] === [] ? 'none' : implode(', ', $lookups['office_names'])
            );
        }
        if ($office !== null) {
            $campusId = (int) $office['campus_id'];
        }

        // Numbers. "65W", "N/A" and blank cells all appear in real sheets.
        $quantity = $this->intValue($value('quantity'));
        if ($quantity === null) {
            $errors[] = 'Quantity must be a whole number.';
        } elseif ($quantity < 1 || $quantity > 100000) {
            $errors[] = 'Quantity must be between 1 and 100,000.';
        }

        $voltageRaw = $value('voltage');
        $voltage = $voltageRaw === '' ? 220.0 : $this->floatValue($voltageRaw);
        if ($voltage === null || $voltage <= 0 || $voltage > 1000) {
            $errors[] = 'Voltage must be between 1 and 1000 volts.';
            $voltage = 220.0;
        }

        $wattageRaw = $value('wattage');
        $wattage = $this->measuredValue($wattageRaw);
        if ($wattage === null) {
            $errors[] = 'Watts must be a number (for example 65 or 65W).';
        } elseif ($wattage <= 0 || $wattage > 1000000) {
            $errors[] = 'Watts must be greater than 0.';
        }

        $hoursRaw = $value('daily_operating_hours');
        $hours = $hoursRaw === '' ? ($notRunning ? 0.0 : null) : $this->measuredValue($hoursRaw);
        if ($hoursRaw !== '' && $hours === null) {
            if ($notRunning) {
                $hours = 0.0;
            } else {
                $errors[] = sprintf('Hours per day "%s" is not a number. Use 0-24.', $hoursRaw);
            }
        } elseif ($hoursRaw === '' && !$notRunning) {
            $errors[] = 'Hours per day is required.';
        }
        if ($hours !== null && ($hours < 0 || $hours > 24)) {
            $errors[] = 'Hours per day must be between 0 and 24.';
        }

        $daysRaw = $value('days_per_month');
        $days = $daysRaw === '' ? null : $this->measuredValue($daysRaw);
        if ($daysRaw !== '' && $days === null) {
            if ($notRunning) {
                $days = 0.0;
            } else {
                $errors[] = sprintf('Days per month "%s" is not a number. Use 0-31.', $daysRaw);
            }
        }
        if ($days !== null && ($days < 0 || $days > 31)) {
            $errors[] = 'Days per month must be between 0 and 31.';
        }

        // The sheet carries its own kWh columns; check them against the same
        // formula the system stores so a wrong row is caught at import time.
        $consumptionRaw = $value('consumption_per_day');
        $consumption = $consumptionRaw === '' ? null : $this->measuredValue($consumptionRaw);
        // A unit that is not running has no figure to check: the sheet writes
        // N/A there, just as it does for its hours and days.
        if ($consumptionRaw !== '' && $consumption === null && !$notRunning) {
            $errors[] = sprintf('Consumption per Day "%s" is not a number.', $consumptionRaw);
        }

        $expectedDaily = null;
        if ($quantity !== null && $wattage !== null && $hours !== null) {
            $expectedDaily = CalculationService::dailyKwh($quantity, $wattage, $hours);
        }
        if ($expectedDaily !== null && $consumption !== null && abs($expectedDaily - $consumption) > 0.01) {
            $errors[] = sprintf(
                'Consumption per Day %s kWh does not match quantity x watts x hours (%.3f kWh).',
                $consumptionRaw,
                $expectedDaily
            );
        }

        $totalRaw = $value('total_consumption');
        $total = $totalRaw === '' ? null : $this->measuredValue($totalRaw);
        if ($totalRaw !== '' && $total === null && !$notRunning) {
            $errors[] = sprintf('Total Consumption "%s" is not a number.', $totalRaw);
        }
        if ($total !== null && $expectedDaily !== null && $days !== null && abs($expectedDaily * $days - $total) > 0.02) {
            $errors[] = sprintf(
                'Total Consumption %s kWh does not match consumption per day x days per month (%.3f kWh).',
                $totalRaw,
                $expectedDaily * $days
            );
        }

        // Optional fields with defaults.
        $frequency = $this->token($value('usage_frequency'));
        if ($frequency === '') {
            $frequency = 'daily';
        } elseif (!in_array($frequency, Appliance::USAGE_FREQUENCIES, true)) {
            $errors[] = sprintf(
                'Usage frequency "%s" is not valid. Use one of: %s.',
                $value('usage_frequency'),
                implode(', ', Appliance::USAGE_FREQUENCIES)
            );
        }

        $existingId = 0;
        if ($office !== null && $name !== '') {
            // A serial number identifies one unit, so a sheet that lists the
            // same model twice is two appliances and not a duplicate row.
            $key = $this->norm($name) . '|' . $office['id'] . '|' . $this->norm($serial);
            if (isset($seen[$key]) && $serial !== '') {
                // One serial number cannot belong to two units.
                $errors[] = sprintf(
                    'The serial number "%s" is listed twice for this office. Each unit needs its own serial number.',
                    $serial
                );
            } else {
                // A repeated description without a serial is another unit of
                // one appliance, so validate() adds its quantity to the first
                // row instead of storing a second appliance. The same
                // description is not a duplicate either: it overwrites that
                // appliance (and its selected month) instead of adding a row.
                $existing = $this->appliances->findByNameInOffice($name, (int) $office['id'], $serial);
                $existingId = $existing !== null ? (int) $existing['id'] : 0;
            }
        }

        $data = [
            'name' => $name,
            'brand_model' => $brand,
            'serial_number' => $serial,
            'year_purchased' => $yearPurchased,
            'remarks' => $remarks,
            'office_id' => $office['id'] ?? 0,
            'campus_id' => $campusId,
            'quantity' => $quantity ?? 0,
            'voltage' => $voltage ?? 220.0,
            'wattage' => $wattage ?? 0.0,
            'daily_operating_hours' => $hours ?? 0.0,
            'days_per_month' => $days,
            'usage_frequency' => $frequency,
            'status' => $status,
            '_key' => $this->norm($name) . '|' . ($office['id'] ?? 0) . '|' . $this->norm($serial),
            '_existing_id' => $existingId,
            '_location_matched' => $locationMatched,
        ];

        return [$data, $errors];
    }

    /**
     * @param array<string, int> $scope
     * @return array<string, mixed>
     */
    private function lookups(array $scope): array
    {
        $campuses = [];
        $campusNames = [];
        foreach ($this->organization->campuses($scope) as $campus) {
            $campuses[$this->norm((string) $campus['name'])] = (int) $campus['id'];
            if (!empty($campus['code'])) {
                $campuses[$this->norm((string) $campus['code'])] = (int) $campus['id'];
            }
            $campusNames[] = (string) $campus['name'];
        }

        $offices = [];
        $officeNames = [];
        foreach ($this->organization->offices($scope) as $office) {
            $offices[$this->norm((string) $office['name'])][] = [
                'id' => (int) $office['id'],
                'campus_id' => (int) $office['campus_id'],
                'label' => (string) $office['name'] . ' (' . (string) $office['campus_name'] . ')',
            ];
            $officeNames[] = (string) $office['name'] . ' (' . (string) $office['campus_name'] . ')';
        }

        return [
            'campuses' => $campuses,
            'campus_names' => $campusNames,
            'offices' => $offices,
            'office_names' => $officeNames,
        ];
    }

    private function intValue(string $value): ?int
    {
        $value = str_replace([',', ' '], '', $value);
        if (preg_match('/^-?\d+$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * A measurement as written in a sheet: 65, 65W, 1,800, or N/A for a unit
     * that is not running. Returns null when no number can be read.
     */
    private function measuredValue(string $value): ?float
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^n\/?a$/i', $value) === 1) {
            return null;
        }

        if (preg_match('/^-?[\d.,\s]+/', $value, $matches) !== 1) {
            return null;
        }

        $number = str_replace([',', ' '], '', $matches[0]);

        return is_numeric($number) ? (float) $number : null;
    }

    private function floatValue(string $value): ?float
    {
        $value = str_replace([',', ' '], '', $value);
        if ($value === '' || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    /**
     * Normalize free-typed values such as "Under Maintenance" to "under_maintenance".
     */
    private function token(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '_', $value) ?? '';

        return trim($value, '_');
    }

    /**
     * Lowercase, punctuation-insensitive key used to match names from files.
     */
    private function norm(string $value): string
    {
        $value = mb_strtolower($this->toUtf8($value));
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * Files exported from Excel are often Windows-1252 encoded.
     */
    private function toUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (str_starts_with($value, "\xEF\xBB\xBF")) {
            $value = substr($value, 3);
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }

        return $value;
    }
}
