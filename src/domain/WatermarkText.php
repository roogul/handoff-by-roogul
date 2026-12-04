<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Pure rules for PDF watermark footer text: resolving global vs per-product overrides,
 * validating templates and placeholders, and rendering the final footer string.
 */
final class WatermarkText
{
    public const DEFAULT_TEMPLATE = 'Licensed to order {orderReference}';
    public const MAX_LENGTH = 160;
    public const MAX_PAGES_LENGTH = 120;

    public const MODE_INHERIT = 'inherit';
    public const MODE_ON = 'on';
    public const MODE_OFF = 'off';

    public const POSITION_HEADER = 'header';
    public const POSITION_FOOTER = 'footer';
    public const POSITION_DIAGONAL = 'diagonal';
    /** @var list<string> */
    public const POSITIONS = [self::POSITION_HEADER, self::POSITION_FOOTER, self::POSITION_DIAGONAL];

    public static function normalisePosition(?string $position): string
    {
        $position = strtolower(trim((string)$position));

        return in_array($position, self::POSITIONS, true) ? $position : self::POSITION_FOOTER;
    }

    /**
     * Resolves the effective watermark position for a product, falling back to the global setting
     * when the product has no override (null/empty/invalid).
     */
    public static function resolvePosition(string $globalPosition, ?string $productPosition): string
    {
        $override = strtolower(trim((string)$productPosition));
        if (in_array($override, self::POSITIONS, true)) {
            return $override;
        }

        return self::normalisePosition($globalPosition);
    }

    /**
     * Resolves the effective page selection for a product.
     * Blank (or "all") means every page.
     */
    public static function resolvePages(string $globalPages, ?string $productPages): string
    {
        $override = trim((string)$productPages);
        if ($override !== '') {
            return strcasecmp($override, 'all') === 0 ? '' : $override;
        }

        $fallback = trim($globalPages);

        return strcasecmp($fallback, 'all') === 0 ? '' : $fallback;
    }

    /**
     * Validates a page selection string: blank/"all" (every page), single pages ("1"),
     * comma-separated lists ("1, 3, 5"), or ranges ("2-5", "1, 3-6, 10").
     * Returns an error message, or null when valid.
     */
    public static function validatePages(string $spec): ?string
    {
        $trimmed = trim($spec);
        if ($trimmed === '' || strcasecmp($trimmed, 'all') === 0) {
            return null;
        }
        if (mb_strlen($trimmed) > self::MAX_PAGES_LENGTH) {
            return 'Watermark pages must be ' . self::MAX_PAGES_LENGTH . ' characters or fewer.';
        }

        foreach (explode(',', $trimmed) as $part) {
            $token = trim($part);
            if ($token === '') {
                return 'Use single page numbers, comma-separated lists, or ranges (e.g. 1, 3-5, 8).';
            }
            if (preg_match('/^(\d+)$/', $token, $m)) {
                if ((int)$m[1] < 1) {
                    return 'Page numbers must be 1 or greater.';
                }
                continue;
            }
            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $token, $m)) {
                $start = (int)$m[1];
                $end = (int)$m[2];
                if ($start < 1 || $end < $start) {
                    return 'Page ranges must start at 1 or greater and end on or after the start page (e.g. 2-5).';
                }
                continue;
            }

            return 'Use single page numbers, comma-separated lists, or ranges (e.g. 1, 3-5, 8).';
        }

        return null;
    }

    /**
     * Returns whether a 1-based page number should be watermarked under the given spec.
     * Blank or "all" matches every page. Invalid tokens are ignored so a bad value never crashes rendering.
     */
    public static function shouldWatermarkPage(int $pageNo, string $pagesSpec): bool
    {
        if ($pageNo < 1) {
            return false;
        }

        $trimmed = trim($pagesSpec);
        if ($trimmed === '' || strcasecmp($trimmed, 'all') === 0) {
            return true;
        }

        foreach (explode(',', $trimmed) as $part) {
            $token = trim($part);
            if (preg_match('/^(\d+)$/', $token, $m)) {
                if ($pageNo === (int)$m[1]) {
                    return true;
                }
            } elseif (preg_match('/^(\d+)\s*-\s*(\d+)$/', $token, $m)) {
                $start = (int)$m[1];
                $end = (int)$m[2];
                if ($start >= 1 && $end >= $start && $pageNo >= $start && $pageNo <= $end) {
                    return true;
                }
            }
        }

        return false;
    }

    private const ALLOWED_PLACEHOLDERS = ['orderReference'];

    /**
     * Resolves whether watermarking is enabled for a product and which footer template to use.
     * Returns null when watermarking is disabled.
     */
    public static function resolve(
        bool $globalEnabled,
        string $globalTemplate,
        string $productMode = self::MODE_INHERIT,
        ?string $productTemplate = null,
    ): ?string {
        $enabled = match ($productMode) {
            self::MODE_ON => true,
            self::MODE_OFF => false,
            default => $globalEnabled,
        };

        if (!$enabled) {
            return null;
        }

        $override = trim((string)$productTemplate);
        if ($override !== '') {
            return $override;
        }

        $fallback = trim($globalTemplate);

        return $fallback !== '' ? $fallback : self::DEFAULT_TEMPLATE;
    }

    /**
     * Renders the footer text for a specific order.
     */
    public static function render(string $template, string $orderReference): string
    {
        $rendered = str_replace('{orderReference}', $orderReference, trim($template));

        return mb_substr($rendered, 0, self::MAX_LENGTH);
    }

    /**
     * Validates a footer template. Returns an error message or null when valid.
     */
    public static function validate(string $template): ?string
    {
        $trimmed = trim($template);
        if ($trimmed === '') {
            return 'Enter footer text, for example: ' . self::DEFAULT_TEMPLATE;
        }
        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            return 'Keep footer text to ' . self::MAX_LENGTH . ' characters or fewer.';
        }

        if (preg_match_all('/\{([^}]+)\}/', $trimmed, $matches)) {
            foreach ($matches[1] as $placeholder) {
                if (!in_array($placeholder, self::ALLOWED_PLACEHOLDERS, true)) {
                    return 'Unknown placeholder {' . $placeholder . '}. Allowed: {orderReference}.';
                }
            }
        }

        return null;
    }

    /**
     * Converts UTF-8 text to Windows-1252 for FPDF's built-in Helvetica font.
     */
    public static function toPdfEncoding(string $text): string
    {
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT//IGNORE', $text);
            if (is_string($converted) && $converted !== '') {
                return $converted;
            }
        }

        return preg_replace('/[^\x20-\x7E]/', '', $text) ?? $text;
    }
}
