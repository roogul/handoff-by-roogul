<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Pure allowlist filter for upsell entry IDs posted from the offer step.
 */
final class OfferSelection
{
    /**
     * @param list<int> $allowedIds
     * @param list<int> $selectedIds
     * @return list<int>
     */
    public static function accepted(array $allowedIds, array $selectedIds): array
    {
        $allowed = array_fill_keys(array_map('intval', $allowedIds), true);
        $out = [];
        foreach ($selectedIds as $id) {
            $id = (int)$id;
            if ($id > 0 && isset($allowed[$id]) && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
