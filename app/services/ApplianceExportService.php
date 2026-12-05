<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Inventory CSV export.
 *
 * The headings are the ones bulk import expects (ApplianceImportService::COLUMNS)
 * and the values are written the way a person would type them, so an exported
 * file can be checked in Excel and imported again unchanged.
 */
class ApplianceExportService
{
    /**
     * @param array<int, array<string, mixed>> $appliances Joined inventory rows.
     */
    public function csv(array $appliances): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        fputcsv($handle, array_values(ApplianceImportService::COLUMNS), ',', '"', '');
        foreach ($appliances as $appliance) {
            fputcsv($handle, $this->row($appliance), ',', '"', '');
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        // UTF-8 BOM so Excel opens the file with the correct encoding.
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * One inventory row in import-column order.
     *
     * @param array<string, mixed> $appliance
     * @return list<string>
     */
    public function row(array $appliance): array
    {
        // One value per ApplianceImportService::COLUMNS entry, in that order.
        return [
            '', // Office Equipment Type is not stored on the appliance
            (string) ($appliance['name'] ?? ''),
            (string) ($appliance['brand_model'] ?? ''),
            (string) ($appliance['serial_number'] ?? ''),
            (string) ($appliance['campus_name'] ?? ''),
            (string) ($appliance['office_name'] ?? ''),
            (string) (int) ($appliance['quantity'] ?? 0),
            self::number((float) ($appliance['voltage'] ?? 0)),
            self::number((float) ($appliance['wattage'] ?? 0)),
            self::number((float) ($appliance['daily_operating_hours'] ?? 0)),
            '', // days per month belongs to a monthly import
            ($appliance['year_purchased'] ?? null) !== null ? (string) (int) $appliance['year_purchased'] : '',
            (string) ($appliance['usage_frequency'] ?? ''),
            (string) ($appliance['status'] ?? ''),
            (string) ($appliance['remarks'] ?? ''),
            '', // consumption per day is derived
            '', // total consumption belongs to a monthly import
        ];
    }

    /**
     * 220.00 => "220", 9.50 => "9.5": the number as it would be typed.
     */
    public static function number(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');

        return $text === '' || $text === '-' ? '0' : $text;
    }
}
