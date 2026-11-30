<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Browser identifiers captured at checkout for buyers who consented to marketing.
 *
 * Every value is validated on the way in and again when read back, so only well-formed
 * identifiers ever reach an ad platform. Nothing here is stored for buyers who did not consent.
 */
final class AdTracking
{
    private const MAX_USER_AGENT = 512;
    private const MAX_URL = 1024;

    public function __construct(
        /** Meta browser ID, the `_fbp` cookie. */
        public readonly ?string $fbp = null,
        /** Meta click ID, the `_fbc` cookie. */
        public readonly ?string $fbc = null,
        /** GA4 client ID from the `_ga` cookie, for example 1234567890.1712345678. */
        public readonly ?string $gaClientId = null,
        /** GA4 session ID from the `_ga_<ID>` cookie. */
        public readonly ?string $gaSessionId = null,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
        /** The page the buyer started checkout from, without query string. */
        public readonly ?string $sourceUrl = null,
    ) {
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $cookies Raw cookies, for example $_COOKIE.
     */
    public static function fromCookies(
        array $cookies,
        ?string $ip,
        ?string $userAgent,
        ?string $referrer,
        ?string $ga4MeasurementId = null,
    ): self {
        $sessionCookie = null;
        if ($ga4MeasurementId !== null && preg_match('/^G-([A-Z0-9]+)$/', $ga4MeasurementId, $match) === 1) {
            $sessionCookie = self::cookie($cookies, '_ga_' . $match[1]);
        }

        return new self(
            fbp: self::cleanFbp(self::cookie($cookies, '_fbp')),
            fbc: self::cleanFbc(self::cookie($cookies, '_fbc')),
            gaClientId: self::cleanGaClientId(self::cookie($cookies, '_ga')),
            gaSessionId: self::cleanGaSessionId($sessionCookie),
            ip: self::cleanIp($ip),
            userAgent: self::cleanUserAgent($userAgent),
            sourceUrl: self::cleanUrl($referrer),
        );
    }

    /**
     * @param array<string, mixed> $data As produced by toArray().
     */
    public static function fromArray(array $data): self
    {
        $string = static fn(string $key): ?string => isset($data[$key]) && is_string($data[$key]) ? $data[$key] : null;

        return new self(
            fbp: self::cleanFbp($string('fbp')),
            fbc: self::cleanFbc($string('fbc')),
            gaClientId: self::cleanGaClientId($string('gaClientId'), true),
            gaSessionId: self::cleanGaSessionId($string('gaSessionId'), true),
            ip: self::cleanIp($string('ip')),
            userAgent: self::cleanUserAgent($string('userAgent')),
            sourceUrl: self::cleanUrl($string('sourceUrl')),
        );
    }

    /** @return array<string, string> Only the values that are set. */
    public function toArray(): array
    {
        return array_filter([
            'fbp' => $this->fbp,
            'fbc' => $this->fbc,
            'gaClientId' => $this->gaClientId,
            'gaSessionId' => $this->gaSessionId,
            'ip' => $this->ip,
            'userAgent' => $this->userAgent,
            'sourceUrl' => $this->sourceUrl,
        ], static fn(?string $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $cookies */
    private static function cookie(array $cookies, string $name): ?string
    {
        $value = $cookies[$name] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= 1024 ? $value : null;
    }

    private static function cleanFbp(?string $value): ?string
    {
        return $value !== null && preg_match('/^fb\.[0-2]\.\d{10,14}\.\d{1,20}$/', $value) === 1 ? $value : null;
    }

    private static function cleanFbc(?string $value): ?string
    {
        return $value !== null && preg_match('/^fb\.[0-2]\.\d{10,14}\.[A-Za-z0-9_.-]{1,512}$/', $value) === 1 ? $value : null;
    }

    /**
     * The `_ga` cookie looks like GA1.1.1234567890.1712345678. The client ID is the last two parts.
     * Pass $alreadyParsed when the value is a stored client ID rather than the raw cookie.
     */
    private static function cleanGaClientId(?string $value, bool $alreadyParsed = false): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($alreadyParsed) {
            return preg_match('/^\d{1,20}\.\d{1,20}$/', $value) === 1 ? $value : null;
        }

        return preg_match('/^GA\d\.\d+\.(\d{1,20}\.\d{1,20})$/', $value, $match) === 1 ? $match[1] : null;
    }

    /**
     * The `_ga_<ID>` cookie is GS1.1.<session>.<n>... or GS2.1.s<session>$o<n>...
     */
    private static function cleanGaSessionId(?string $value, bool $alreadyParsed = false): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($alreadyParsed) {
            return preg_match('/^\d{9,12}$/', $value) === 1 ? $value : null;
        }
        if (preg_match('/^GS1\.\d+\.(\d{9,12})\./', $value, $match) === 1) {
            return $match[1];
        }
        if (preg_match('/^GS2\.\d+\.s(\d{9,12})\$/', $value, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    private static function cleanIp(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $ip = filter_var(trim($value), FILTER_VALIDATE_IP);

        return is_string($ip) ? $ip : null;
    }

    private static function cleanUserAgent(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', '', $value));
        if ($clean === '') {
            return null;
        }

        return mb_strcut($clean, 0, self::MAX_USER_AGENT, 'UTF-8');
    }

    /** Keeps scheme, host, port and path. Drops the query string and fragment, which can carry tokens. */
    private static function cleanUrl(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $parts = parse_url(trim($value));
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = (string)($parts['host'] ?? '');
        if (($scheme !== 'http' && $scheme !== 'https') || $host === '') {
            return null;
        }
        $url = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');

        return strlen($url) <= self::MAX_URL ? $url : null;
    }
}
