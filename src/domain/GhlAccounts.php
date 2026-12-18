<?php

declare(strict_types=1);

namespace roogul\handoff\domain;

/**
 * Normalises GoHighLevel account lists for settings and per-product routing.
 * An empty product override means every enabled account (the default).
 */
final class GhlAccounts
{
    public const PRIMARY_ID = 'primary';

    /**
     * @param mixed $accounts
     * @return list<array{
     *   id: string,
     *   label: string,
     *   accessToken: string,
     *   locationId: string,
     *   tags: string,
     *   createOpportunity: bool,
     *   pipelineId: string,
     *   pipelineStageId: string
     * }>
     */
    public static function normaliseList(mixed $accounts): array
    {
        if (!is_array($accounts)) {
            return [];
        }

        $out = [];
        $seen = [];
        foreach ($accounts as $row) {
            if (!is_array($row)) {
                continue;
            }
            $account = self::normaliseAccount($row);
            if ($account === null) {
                continue;
            }
            if (isset($seen[$account['id']])) {
                $account['id'] = self::newId();
            }
            $seen[$account['id']] = true;
            $out[] = $account;
        }

        return $out;
    }

    /**
     * Builds the effective account list from the stored accounts array, falling back to the
     * legacy single-account settings fields when the array is empty.
     *
     * @param array<string, mixed> $legacy
     * @return list<array{
     *   id: string,
     *   label: string,
     *   accessToken: string,
     *   locationId: string,
     *   tags: string,
     *   createOpportunity: bool,
     *   pipelineId: string,
     *   pipelineStageId: string
     * }>
     */
    public static function hydrate(mixed $accounts, array $legacy): array
    {
        $list = self::normaliseList($accounts);
        if ($list !== []) {
            return $list;
        }

        $token = trim((string)($legacy['accessToken'] ?? ''));
        $location = trim((string)($legacy['locationId'] ?? ''));
        if ($token === '' && $location === '') {
            return [];
        }

        return [self::normaliseAccount([
            'id' => self::PRIMARY_ID,
            'label' => 'Primary',
            'accessToken' => $token !== '' ? $token : '$GHL_ACCESS_TOKEN',
            'locationId' => $location,
            'tags' => (string)($legacy['tags'] ?? ''),
            'createOpportunity' => (bool)($legacy['createOpportunity'] ?? false),
            'pipelineId' => (string)($legacy['pipelineId'] ?? ''),
            'pipelineStageId' => (string)($legacy['pipelineStageId'] ?? ''),
        ]) ?? [
            'id' => self::PRIMARY_ID,
            'label' => 'Primary',
            'accessToken' => '$GHL_ACCESS_TOKEN',
            'locationId' => '',
            'tags' => '',
            'createOpportunity' => false,
            'pipelineId' => '',
            'pipelineStageId' => '',
        ]];
    }

    /**
     * Drops blank posted rows and fills missing ids.
     *
     * @param mixed $posted
     * @return list<array<string, mixed>>
     */
    public static function fromPosted(mixed $posted): array
    {
        if (!is_array($posted)) {
            return [];
        }

        $out = [];
        foreach ($posted as $row) {
            if (!is_array($row)) {
                continue;
            }
            $location = trim((string)($row['locationId'] ?? ''));
            $token = trim((string)($row['accessToken'] ?? ''));
            $label = trim((string)($row['label'] ?? ''));
            $pipeline = trim((string)($row['pipelineId'] ?? ''));
            $stage = trim((string)($row['pipelineStageId'] ?? ''));
            $tags = trim((string)($row['tags'] ?? ''));
            $create = (bool)($row['createOpportunity'] ?? false);
            // A row without a location is treated as blank (the form always posts a default token).
            if ($location === '') {
                continue;
            }
            $account = self::normaliseAccount([
                'id' => (string)($row['id'] ?? ''),
                'label' => $label,
                'accessToken' => $token !== '' ? $token : '$GHL_ACCESS_TOKEN',
                'locationId' => $location,
                'tags' => $tags,
                'createOpportunity' => $create,
                'pipelineId' => $pipeline,
                'pipelineStageId' => $stage,
            ]);
            if ($account !== null) {
                $out[] = $account;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *   id: string,
     *   label: string,
     *   accessToken: string,
     *   locationId: string,
     *   tags: string,
     *   createOpportunity: bool,
     *   pipelineId: string,
     *   pipelineStageId: string
     * }|null
     */
    public static function normaliseAccount(array $row): ?array
    {
        $id = strtolower(trim((string)($row['id'] ?? '')));
        if ($id === '' || !preg_match('/^[a-z0-9_-]{1,32}$/', $id)) {
            $id = self::newId();
        }
        $label = trim((string)($row['label'] ?? ''));
        if ($label === '') {
            $label = $id === self::PRIMARY_ID ? 'Primary' : $id;
        }
        $token = trim((string)($row['accessToken'] ?? ''));
        $location = trim((string)($row['locationId'] ?? ''));
        if ($token === '' && $location === '') {
            return null;
        }

        return [
            'id' => $id,
            'label' => mb_substr($label, 0, 60),
            'accessToken' => $token !== '' ? $token : '$GHL_ACCESS_TOKEN',
            'locationId' => $location,
            'tags' => trim((string)($row['tags'] ?? '')),
            'createOpportunity' => (bool)($row['createOpportunity'] ?? false),
            'pipelineId' => trim((string)($row['pipelineId'] ?? '')),
            'pipelineStageId' => trim((string)($row['pipelineStageId'] ?? '')),
        ];
    }

    /** @return list<string> */
    public static function normaliseIds(mixed $value): array
    {
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : (preg_split('/\s*,\s*/', $value) ?: []);
        }
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $id) {
            if (!is_string($id) && !is_int($id)) {
                continue;
            }
            $clean = strtolower(trim((string)$id));
            if ($clean !== '' && preg_match('/^[a-z0-9_-]{1,32}$/', $clean)) {
                $out[] = $clean;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Whether a product/line that targets $productAccountIds should sync to $accountId.
     * Empty $productAccountIds means every account.
     *
     * @param list<string> $productAccountIds
     */
    public static function targetsAccount(array $productAccountIds, string $accountId): bool
    {
        if ($productAccountIds === []) {
            return true;
        }

        return in_array($accountId, $productAccountIds, true);
    }

    /** @param list<string> $tagsCsv */
    public static function tagList(string $tagsCsv): array
    {
        return CrmTags::fromString($tagsCsv);
    }

    public static function newId(): string
    {
        return 'ghl_' . bin2hex(random_bytes(4));
    }
}
