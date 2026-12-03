<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\WatermarkText;
use roogul\handoff\pdf\WatermarkRenderer;

/**
 * Renders real PDFs. Skipped until `composer install` has pulled in setasign/fpdi and setasign/fpdf.
 */
final class WatermarkRendererTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function positions(): iterable
    {
        yield 'footer' => [WatermarkText::POSITION_FOOTER];
        yield 'header' => [WatermarkText::POSITION_HEADER];
        yield 'diagonal' => [WatermarkText::POSITION_DIAGONAL];
    }

    #[DataProvider('positions')]
    public function testEveryPositionProducesAPdfWithTheSamePageCount(string $position): void
    {
        if (!class_exists(\setasign\Fpdi\Fpdi::class)) {
            self::markTestSkipped('setasign/fpdi is not installed. Run composer install.');
        }

        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'handoff-watermark-test-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $source = $dir . DIRECTORY_SEPARATOR . 'source.pdf';
        $target = $dir . DIRECTORY_SEPARATOR . 'stamped.pdf';

        try {
            $fpdf = new \FPDF();
            $fpdf->AddPage();
            $fpdf->SetFont('Helvetica', '', 12);
            $fpdf->Cell(0, 10, 'Body text');
            $fpdf->AddPage('L');
            $fpdf->Cell(0, 10, 'Landscape page');
            $fpdf->Output('F', $source);

            (new WatermarkRenderer())->render($source, $target, 'Licensed to order RGL-TEST01', $position);

            self::assertFileExists($target);
            self::assertStringStartsWith('%PDF-', (string)file_get_contents($target, false, null, 0, 5));

            $reader = new \setasign\Fpdi\Fpdi();
            self::assertSame(2, $reader->setSourceFile($target));
        } finally {
            array_map('unlink', glob($dir . DIRECTORY_SEPARATOR . '*') ?: []);
            rmdir($dir);
        }
    }
}
