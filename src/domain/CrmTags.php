<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Normalises CRM tag lists. GoHighLevel trims, lower-cases and de-duplicates tags itself,
 * so we do the same up front to keep what we store and what we send identical.
 */
final class CrmTags
{
    /** @return list<string> */
    public static function fromString(string $raw): array
    {
        return self::normalise(preg_split('/\s*,\s*/', $raw) ?: []);
    }

    /** @return list<string> */
    public static function fromStored(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }

        return is_array($value) ? self::normalise($value) : [];
    }

    /**
     * @param iterable<mixed> $tags
     * @return list<string>
     */
    public static function normalise(iterable $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $clean = strtolower(trim((string)preg_replace('/\s+/', ' ', $tag)));
            if ($clean !== '') {
                $out[] = $clean;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param list<string> ...$lists
     * @return list<string>
     */
    public static function merge(array ...$lists): array
    {
        $all = [];
        foreach ($lists as $list) {
            foreach ($list as $tag) {
                $all[] = $tag;
            }
        }

        return self::normalise($all);
    }
}
