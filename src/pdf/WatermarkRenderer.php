<?php

declare(strict_types=1);

namespace roogul\handoff\pdf;

use roogul\handoff\domain\WatermarkText;

/**
 * Stamps watermark text onto every page of a PDF. Pure PHP (FPDI + FPDF), no Craft dependencies,
 * so it can be tested outside Craft.
 */
final class WatermarkRenderer
{
    /** Opacity of the diagonal watermark (75%). */
    public const DIAGONAL_OPACITY = 0.25;
    /** Diagonal text is sized to span this share of the page diagonal. */
    private const DIAGONAL_SPAN = 0.7;
    private const DIAGONAL_MAX_FONT_PT = 48;
    private const DIAGONAL_ANGLE = 45.0;

    public function render(string $sourcePath, string $targetPath, string $footerText, string $position, string $pages = ''): void
    {
        $position = WatermarkText::normalisePosition($position);
        $encoded = WatermarkText::toPdfEncoding($footerText);

        $pdf = new StampedPdf();
        $pdf->SetAutoPageBreak(false);
        $pageCount = $pdf->setSourceFile($sourcePath);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $templateId = $pdf->importPage($pageNo);
            $size = $pdf->getTemplateSize($templateId);
            $width = (float)$size['width'];
            $height = (float)$size['height'];

            $orientation = $size['orientation'] ?? ($width > $height ? 'L' : 'P');
            $pdf->AddPage($orientation, [$width, $height]);
            $pdf->useTemplate($templateId);

            if (WatermarkText::shouldWatermarkPage($pageNo, $pages)) {
                match ($position) {
                    WatermarkText::POSITION_HEADER => $this->drawEdgeText($pdf, $encoded, $width, $height, true),
                    WatermarkText::POSITION_DIAGONAL => $this->drawDiagonal($pdf, $encoded, $width, $height),
                    default => $this->drawEdgeText($pdf, $encoded, $width, $height, false),
                };

                $pdf->rotateAt(0.0, 0.0, 0.0);
            }
        }

        $tmpPath = $targetPath . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $pdf->Output('F', $tmpPath);
        rename($tmpPath, $targetPath);
    }

    /** Small grey line centred in the top or bottom margin. */
    private function drawEdgeText(StampedPdf $pdf, string $text, float $width, float $height, bool $top): void
    {
        $pdf->SetFont('Helvetica', '', 8);
        $pdf->SetTextColor(120, 120, 120);
        $y = $top ? 4.0 : max(4.0, $height - 8.0);
        $pdf->SetXY(10.0, $y);
        $pdf->Cell(max(10.0, $width - 20.0), 4.0, $text, 0, 0, 'C');
    }

    /** Large grey text across the page at 45 degrees, at 75% opacity. */
    private function drawDiagonal(StampedPdf $pdf, string $text, float $width, float $height): void
    {
        $diagonal = sqrt($width * $width + $height * $height);
        $pdf->SetFont('Helvetica', '', self::DIAGONAL_MAX_FONT_PT);
        $measured = max(0.1, $pdf->GetStringWidth($text));
        $fontSize = min(
            self::DIAGONAL_MAX_FONT_PT,
            self::DIAGONAL_MAX_FONT_PT * ($diagonal * self::DIAGONAL_SPAN) / $measured,
        );
        $pdf->SetFont('Helvetica', '', $fontSize);
        $textWidth = $pdf->GetStringWidth($text);

        $cx = $width / 2;
        $cy = $height / 2;

        $pdf->setFillOpacity(self::DIAGONAL_OPACITY);
        $pdf->SetTextColor(120, 120, 120);
        $pdf->rotateAt(self::DIAGONAL_ANGLE, $cx, $cy);
        // Baseline sits just below the centre so the text looks centred on the rotation point.
        $pdf->Text($cx - $textWidth / 2, $cy + 1.5, $text);
        $pdf->rotateAt(0.0, 0.0, 0.0);
        $pdf->setFillOpacity(1.0);
    }
}
