<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use roogul\handoff\pdf\StampedPdf;
use roogul\handoff\pdf\WatermarkRenderer;

/**
 * Stamps a watermark onto every page of a PDF and caches the stamped copy in Craft's runtime
 * directory for repeat downloads. The drawing itself lives in pdf/WatermarkRenderer.
 */
class PdfWatermark extends Component
{
    /** Skip watermarking PDFs larger than 15 MB to protect PHP memory. */
    public const MAX_FILE_BYTES = 15 * 1024 * 1024;
    /** Bump when the stamping output changes, so old cached copies are not reused. */
    private const RENDER_VERSION = 'v3';
    /** Purge cached watermarked copies older than 7 days. */
    private const CACHE_TTL_SECONDS = 7 * 86400;

    public function isAvailable(): bool
    {
        // Check the parents first: class_exists(StampedPdf::class) throws (rather than returning
        // false) when FPDI isn't installed, which would turn every PDF download into a 404.
        return class_exists(\FPDF::class) && class_exists(\setasign\Fpdi\Fpdi::class) && class_exists(StampedPdf::class);
    }

    /**
     * Stable cache path for one grant's stamped copy. The path depends on the grant, the footer
     * text, the position, and the source file's identity, so repeat downloads reuse the same file.
     */
    public function cachePathFor(int $grantId, string $footerText, string $position, string $sourceFingerprint, string $pages = ''): string
    {
        $key = $grantId . '-' . substr(
            hash('sha256', self::RENDER_VERSION . '|' . $position . '|' . $pages . '|' . $footerText . '|' . $sourceFingerprint),
            0,
            16,
        );

        return $this->cacheDir() . DIRECTORY_SEPARATOR . $key . '.pdf';
    }

    public function isCached(string $targetPath): bool
    {
        return is_file($targetPath) && filesize($targetPath) > 0;
    }

    /**
     * Stamps the watermark onto $sourcePdfPath and writes the result to $targetPath.
     * Returns false if stamping is unavailable, the file is too large, or rendering fails. The
     * caller should then serve the original file.
     */
    public function stampToCache(string $sourcePdfPath, string $targetPath, string $footerText, string $position, string $pages = ''): bool
    {
        if (!$this->isAvailable() || !is_file($sourcePdfPath)) {
            return false;
        }

        $size = filesize($sourcePdfPath);
        if ($size === false || $size <= 0 || $size > self::MAX_FILE_BYTES) {
            Craft::warning('Skipping PDF watermark (file size out of bounds): ' . $sourcePdfPath, __METHOD__);
            return false;
        }

        $this->purgeOldFiles(dirname($targetPath));

        try {
            (new WatermarkRenderer())->render($sourcePdfPath, $targetPath, $footerText, $position, $pages);
        } catch (\Throwable $e) {
            Craft::warning('PDF watermark failed (serving original): ' . $e->getMessage(), __METHOD__);
            @unlink($targetPath);
            return false;
        }

        return $this->isCached($targetPath);
    }

    private function cacheDir(): string
    {
        $dir = Craft::$app->getPath()->getRuntimePath() . DIRECTORY_SEPARATOR . 'handoff-watermarks';
        FileHelper::createDirectory($dir);

        return $dir;
    }

    private function purgeOldFiles(string $dir): void
    {
        $cutoff = time() - self::CACHE_TTL_SECONDS;
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*.pdf') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }
}
