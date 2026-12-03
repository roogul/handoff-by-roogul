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
