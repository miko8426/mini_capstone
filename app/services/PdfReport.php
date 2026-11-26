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
    public string $reportTitle = '';
    public string $institution = 'Eco Metrics University';
    public string $generatedAt = '';
    public string $filterSummary = '';
    public string $generatedBy = '';

    public function Header(): void
    {
        $this->SetFont('Helvetica', 'B', 15);
        $this->Cell(0, 8, $this->latin($this->institution), 0, 1, 'C');
        $this->SetFont('Helvetica', '', 9);
        $this->SetTextColor(90, 90, 90);
        $this->Cell(0, 5, 'Eco Metrics - Energy Consumption & Sustainability Monitoring System', 0, 1, 'C');
        $this->Ln(2);
        $this->SetTextColor(0, 0, 0);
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
        $this->SetDrawColor(45, 90, 39);
        $this->SetLineWidth(0.5);
        $this->Line($this->lMargin, $this->GetY(), $this->GetPageWidth() - $this->rMargin, $this->GetY());
        $this->Ln(3);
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
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     * @param array<int, float> $widths
     * @param array<int, string> $aligns
     */
    public function table(array $headers, array $rows, array $widths, array $aligns): void
    {
        $lineHeight = 4.6;
        $padding = 1.6;

        $this->drawTableHeader($headers, $widths, $aligns);
        $this->SetFont('Helvetica', '', 8);
        $this->SetTextColor(25, 25, 25);
        $shade = false;

        foreach ($rows as $row) {
            // Wrap every cell first, then size the row from its tallest cell so
            // the borders close around the text instead of cutting through it.
            $cells = [];
            $lineCount = 1;
            foreach ($widths as $index => $width) {
                $cells[$index] = $this->splitLines($this->latin((string) ($row[$index] ?? '')), $width - 3.0);
                $lineCount = max($lineCount, count($cells[$index]));
            }
            $rowHeight = $lineCount * $lineHeight + 2 * $padding;

            // A row is never split across pages; the header is repeated instead.
            if ($this->GetY() + $rowHeight > $this->PageBreakTrigger) {
                $this->AddPage();
                $this->drawTableHeader($headers, $widths, $aligns);
                $this->SetFont('Helvetica', '', 8);
                $this->SetTextColor(25, 25, 25);
            }

            $x = $this->GetX();
            $y = $this->GetY();

            if ($shade) {
                $this->SetFillColor(244, 249, 243);
                $this->Rect($x, $y, array_sum($widths), $rowHeight, 'F');
            }
            $shade = !$shade;

            $this->SetDrawColor(205, 212, 204);
            $this->SetLineWidth(0.2);
            foreach ($widths as $index => $width) {
                $this->Rect($x, $y, $width, $rowHeight);
                $offset = $y + $padding;
                foreach ($cells[$index] as $line) {
                    $this->SetXY($x + 1.5, $offset);
                    $this->Cell($width - 3.0, $lineHeight, $line, 0, 0, $aligns[$index] ?? 'L');
                    $offset += $lineHeight;
                }
                $x += $width;
            }

            $this->SetXY($this->lMargin, $y + $rowHeight);
        }

        $this->SetDrawColor(0, 0, 0);
        $this->SetTextColor(0, 0, 0);
        $this->Ln(4);
    }

    /**
     * Green header band, repeated at the top of every page a table runs onto.
     *
     * @param array<int, string> $headers
     * @param array<int, float> $widths
     * @param array<int, string> $aligns
     */
    private function drawTableHeader(array $headers, array $widths, array $aligns): void
    {
        $this->SetFont('Helvetica', 'B', 8);
        $lineHeight = 4.4;

        $cells = [];
        $lineCount = 1;
        foreach ($widths as $index => $width) {
            $cells[$index] = $this->splitLines($this->latin((string) ($headers[$index] ?? '')), $width - 3.0);
            $lineCount = max($lineCount, count($cells[$index]));
        }
        $height = $lineCount * $lineHeight + 3.2;

        $x = $this->GetX();
        $y = $this->GetY();
        $this->SetFillColor(45, 90, 39);
        $this->SetTextColor(255, 255, 255);

        foreach ($widths as $index => $width) {
            $this->Rect($x, $y, $width, $height, 'F');
            $offset = $y + ($height - count($cells[$index]) * $lineHeight) / 2;
            foreach ($cells[$index] as $line) {
                $this->SetXY($x + 1.5, $offset);
                $this->Cell($width - 3.0, $lineHeight, $line, 0, 0, $aligns[$index] ?? 'L');
                $offset += $lineHeight;
            }
            $x += $width;
        }

        $this->SetXY($this->lMargin, $y + $height);
        $this->SetTextColor(25, 25, 25);
        $this->SetDrawColor(205, 212, 204);
        $this->SetLineWidth(0.2);
    }

    /**
     * Wrap text to a column width, breaking a single over-long word if needed.
     *
     * @return array<int, string>
     */
    private function splitLines(string $text, float $maxWidth): array
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if ($text === '' || $maxWidth <= 0.0) {
            return [''];
        }

        $lines = [];
        $current = '';
        foreach (explode(' ', $text) as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && $this->GetStringWidth($candidate) > $maxWidth) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        $wrapped = [];
        foreach ($lines as $line) {
            while (strlen($line) > 1 && $this->GetStringWidth($line) > $maxWidth) {
                $cut = strlen($line);
                while ($cut > 1 && $this->GetStringWidth(substr($line, 0, $cut)) > $maxWidth) {
                    $cut--;
                }
                $wrapped[] = substr($line, 0, $cut);
                $line = trim(substr($line, $cut));
            }
            $wrapped[] = $line;
        }

        return $wrapped;
    }

    /**
     * FPDF core fonts use Windows-1252; transliterate unsupported symbols.
     */
    private function latin(string $text): string
    {
        return iconv('UTF-8', 'windows-1252//TRANSLIT', $text) ?: $text;
    }
}
