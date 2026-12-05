<?php

declare(strict_types=1);

namespace App\Services;

use Fpdf\Fpdf;

/**
 * Shared PDF document with institutional header, generation timestamp and
 * page numbers in the footer.
 */
class PdfReport extends Fpdf
{
    /** Row geometry, in millimetres. */
    private const LINE_HEIGHT = 4.6;
    private const HEADER_LINE_HEIGHT = 4.4;
    private const PADDING_X = 1.5;
    private const PADDING_Y = 1.6;

    private const TEXT_COLOR = [25, 25, 25];
    private const HEADER_TEXT_COLOR = [255, 255, 255];
    private const HEADER_FILL = [45, 90, 39];
    private const ROW_FILL = [244, 249, 243];
    private const BORDER_COLOR = [205, 212, 204];

    /** Institutional seal shown on every page, relative to the public folder. */
    private const LOGO_FILE = '/assets/img/chmsu-logo.jpg';
    private const LOGO_WIDTH = 16.0;

    public string $reportTitle = '';
    public string $institution = 'Eco Metrics University';
    public string $generatedAt = '';
    public string $filterSummary = '';
    public string $generatedBy = '';

    /** @var array<int, float> */
    private array $columnWidths = [];

    /** @var array<int, string> */
    private array $columnAligns = [];

    public function Header(): void
    {
        $startY = $this->GetY();
        $logoWidth = $this->drawLogo($this->lMargin, $startY);
        $indent = $logoWidth > 0.0 ? $logoWidth + 4.0 : 0.0;
        $textWidth = $this->GetPageWidth() - $this->lMargin - $this->rMargin - $indent;

        $this->SetFont('Helvetica', 'B', 15);
        $this->SetXY($this->lMargin + $indent, $startY);
        $this->Cell($textWidth, 8, $this->latin($this->institution), 0, 1, 'C');
        $this->SetFont('Helvetica', '', 9);
        $this->SetTextColor(90, 90, 90);
        $this->SetX($this->lMargin + $indent);
        $this->Cell($textWidth, 5, 'Eco Metrics - Energy Consumption & Sustainability Monitoring System', 0, 1, 'C');
        $this->SetTextColor(0, 0, 0);
        // The report details start below the tallest of the two header blocks.
        $this->SetY(max($this->GetY() + 2, $startY + $logoWidth));
        $this->SetFont('Helvetica', 'B', 12);
        $this->Cell(0, 7, $this->latin($this->reportTitle), 0, 1, 'L');
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(90, 90, 90);
        $this->Cell(0, 4, 'Generated: ' . $this->generatedAt . '    By: ' . $this->latin($this->generatedBy), 0, 1, 'L');
        if ($this->filterSummary !== '') {
            $this->MultiCell(0, 4, $this->latin('Filters: ' . $this->filterSummary), 0, 'L');
        }
        $this->SetTextColor(0, 0, 0);
        $this->Ln(2);
        $this->SetDrawColor(...self::HEADER_FILL);
        $this->SetLineWidth(0.5);
        $this->Line($this->lMargin, $this->GetY(), $this->GetPageWidth() - $this->rMargin, $this->GetY());
        $this->SetLineWidth(0.2);
        $this->SetDrawColor(0, 0, 0);
        $this->Ln(3);
    }

    /**
     * Draw the institutional seal and return the width it occupies, or 0 when
     * the image is missing so a report still renders without it.
     */
    private function drawLogo(float $x, float $y): float
    {
        $path = dirname(__DIR__, 2) . '/public' . self::LOGO_FILE;
        if (!is_file($path)) {
            return 0.0;
        }

        try {
            $this->Image($path, $x, $y, self::LOGO_WIDTH);
        } catch (\Throwable) {
            return 0.0;
        }

        return self::LOGO_WIDTH;
    }

    public function Footer(): void
    {
        $this->SetY(-14);
        $this->SetFont('Helvetica', 'I', 8);
        $this->SetTextColor(120, 120, 120);
        $this->Cell(130, 5, 'Eco Metrics - Generated from immutable historical snapshots', 0, 0, 'L');
        $this->Cell(60, 5, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'R');
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * Draw a table using the current report data.
     *
     * Cells are wrapped before anything is drawn, each row takes the height of
     * its tallest cell, and rows move whole to the next page with the column
     * header repeated above them.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     * @param array<int, float> $widths
     * @param array<int, string> $aligns
     */
    public function table(array $headers, array $rows, array $widths, array $aligns): void
    {
        $this->columnWidths = array_values($widths);
        $this->columnAligns = array_values($aligns);

        $header = $this->wrappedCells($headers, 'B');
        $headerHeight = $this->rowHeight($header, self::HEADER_LINE_HEIGHT);

        if ($this->GetY() + $headerHeight > $this->PageBreakTrigger) {
            $this->AddPage();
        }
        $this->drawHeaderRow($header, $headerHeight);

        foreach ($rows as $offset => $row) {
            $cells = $this->wrappedCells($row, '');
            $height = $this->rowHeight($cells, self::LINE_HEIGHT);

            // A row is never split across pages. PageBreakTrigger is the y the
            // document's automatic page break would fire at (page height minus
            // the bottom margin); FPDF exposes no getter for it.
            if ($this->GetY() + $height > $this->PageBreakTrigger) {
                $this->AddPage();
                $this->drawHeaderRow($header, $headerHeight);
            }

            $this->drawRow($cells, self::LINE_HEIGHT, $height, $offset % 2 === 1 ? self::ROW_FILL : null);
        }

        $this->columnWidths = [];
        $this->columnAligns = [];
        $this->SetDrawColor(0, 0, 0);
        $this->SetFillColor(255, 255, 255);
        $this->SetTextColor(0, 0, 0);
        $this->Ln(4);
    }

    /**
     * @param array<int, array<int, string>> $cells
     */
    private function drawHeaderRow(array $cells, float $height): void
    {
        $this->drawRow($cells, self::HEADER_LINE_HEIGHT, $height, self::HEADER_FILL, 'B', self::HEADER_TEXT_COLOR);
    }

    /**
     * @param array<int, array<int, string>> $cells
     * @param array<int, int>|null $fill
     * @param array<int, int>|null $textColor
     */
    private function drawRow(array $cells, float $lineHeight, float $height, ?array $fill = null, string $style = '', ?array $textColor = null): void
    {
        $this->SetFont('Helvetica', $style, 8);
        $this->SetTextColor(...($textColor ?? self::TEXT_COLOR));

        $x = $this->GetX();
        $y = $this->GetY();

        if ($fill !== null) {
            $this->SetFillColor(...$fill);
            $this->Rect($x, $y, array_sum($this->columnWidths), $height, 'F');
        }

        $this->SetDrawColor(...self::BORDER_COLOR);
        $this->SetLineWidth(0.2);

        foreach ($this->columnWidths as $index => $width) {
            $this->Rect($x, $y, $width, $height);
            $textY = $y + self::PADDING_Y;
            foreach ($cells[$index] as $line) {
                $this->SetXY($x + self::PADDING_X, $textY);
                $this->Cell($width - 2 * self::PADDING_X, $lineHeight, $line, 0, 0, $this->columnAligns[$index] ?? 'L');
                $textY += $lineHeight;
            }
            $x += $width;
        }

        $this->SetXY($this->lMargin, $y + $height);
        $this->SetTextColor(...self::TEXT_COLOR);
    }

    /**
     * Wrap every cell to its column's inner width. The font is set first so
     * the measurement uses the same face and size the cells are drawn with.
     *
     * @param array<int, string> $values
     * @return array<int, array<int, string>>
     */
    private function wrappedCells(array $values, string $style): array
    {
        $this->SetFont('Helvetica', $style, 8);
        $cells = [];
        foreach ($this->columnWidths as $index => $width) {
            $cells[$index] = $this->wrap($this->latin((string) ($values[$index] ?? '')), $width - 2 * self::PADDING_X);
        }

        return $cells;
    }

    /**
     * @param array<int, array<int, string>> $cells
     */
    private function rowHeight(array $cells, float $lineHeight): float
    {
        return max(1, ...array_map('count', $cells)) * $lineHeight + 2 * self::PADDING_Y;
    }

    /**
     * Wrap text to a column width, also breaking a single over-long word.
     *
     * @return array<int, string>
     */
    private function wrap(string $text, float $maxWidth): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if ($text === '' || $maxWidth <= 0.0) {
            return [''];
        }

        $lines = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            if ($current !== '' && $this->GetStringWidth($current . ' ' . $word) <= $maxWidth) {
                $current .= ' ' . $word;
                continue;
            }
            if ($current !== '') {
                $lines[] = $current;
            }
            $current = $word;
        }
        $lines[] = $current;

        $wrapped = [];
        foreach ($lines as $line) {
            if ($this->GetStringWidth($line) <= $maxWidth) {
                $wrapped[] = $line;
                continue;
            }

            // One byte per character is safe here: latin() has already mapped
            // the text to FPDF's single-byte Windows-1252 core font encoding.
            $chunk = '';
            foreach (str_split($line) as $char) {
                if ($chunk !== '' && $this->GetStringWidth($chunk . $char) > $maxWidth) {
                    $wrapped[] = $chunk;
                    $chunk = '';
                }
                $chunk .= $char;
            }
            $wrapped[] = $chunk;
        }

        return $wrapped;
    }

    /**
     * FPDF core fonts use Windows-1252; transliterate unsupported symbols.
     */
    public function latin(string $text): string
    {
        return iconv('UTF-8', 'windows-1252//TRANSLIT', $text) ?: $text;
    }
}
