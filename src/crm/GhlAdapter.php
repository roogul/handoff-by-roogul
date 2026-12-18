<?php

declare(strict_types=1);

namespace roogul\handoff\crm;

use Craft;
use GuzzleHttp\Exception\GuzzleException;
use roogul\handoff\domain\CrmTags;
use RuntimeException;

final class GhlAdapter implements CrmAdapterInterface
{
    private const BASE = 'https://services.leadconnectorhq.com';
    private const VERSION = '2021-07-28';

    /**
     * @param list<string> $tags
     */
    public function __construct(
        private readonly string $accessToken,
        private readonly string $locationId,
        private readonly array $tags,
        private readonly bool $createOpportunity,
        private readonly ?string $pipelineId,
        private readonly ?string $pipelineStageId,
        private readonly string $label = '',
    ) {
    }

    public function name(): string
    {
        return $this->label !== '' ? 'GoHighLevel (' . $this->label . ')' : 'GoHighLevel';
    }

    public function sync(BuyerPayload $buyer): void
    {
        $contactId = $this->upsertContact($buyer);

        // Order-wide tags from settings plus per-product tags from the order lines.
        $tags = CrmTags::merge($this->tags, $buyer->crmGhlTags);
        if ($tags !== []) {
            // Add-tags appends and keeps any tags the contact already has.
            $this->addTags($contactId, $tags);
        }

        if ($this->createOpportunity && $this->pipelineId) {
            $this->openOpportunity($contactId, $buyer);
        }
    }

    private function upsertContact(BuyerPayload $buyer): string
    {
        $existing = $this->findContactId($buyer->email);
        if ($existing !== null) {
            return $existing;
        }

        $created = $this->request('POST', '/contacts/', [
            'locationId' => $this->locationId,
            'email' => $buyer->email,
            'source' => 'Handoff by ROOGUL',
        ]);
        $id = $created['contact']['id'] ?? $created['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('GoHighLevel did not return a contact id.');
        }

        return $id;
    }

    /** @param list<string> $tags */
    private function addTags(string $contactId, array $tags): void
    {
        $this->request('POST', '/contacts/' . rawurlencode($contactId) . '/tags', [
            'tags' => $tags,
        ]);
    }

    private function findContactId(string $email): ?string
    {
        $result = $this->request('GET', '/contacts/', null, [
            'locationId' => $this->locationId,
            'query' => $email,
            'limit' => '5',
        ]);
        $contacts = $result['contacts'] ?? [];
        if (!is_array($contacts)) {
            return null;
        }
        foreach ($contacts as $contact) {
            if (!is_array($contact)) {
                continue;
            }
            if (strcasecmp((string)($contact['email'] ?? ''), $email) === 0) {
                $id = $contact['id'] ?? null;
                return is_string($id) ? $id : null;
            }
        }

        return null;
    }

    private function openOpportunity(string $contactId, BuyerPayload $buyer): void
    {
        $body = [
            'pipelineId' => $this->pipelineId,
            'locationId' => $this->locationId,
            'name' => 'Order ' . $buyer->orderReference,
            'status' => 'open',
            'contactId' => $contactId,
            'monetaryValue' => round($buyer->amountTotal / 100, 2),
            'source' => 'Handoff by ROOGUL',
        ];
        if ($this->pipelineStageId) {
            $body['pipelineStageId'] = $this->pipelineStageId;
        }
        $this->request('POST', '/opportunities/', $body);
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $json = null, array $query = []): array
    {
        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->accessToken,
                'Version' => self::VERSION,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'http_errors' => false,
            // Bounded so a slow CRM can't hold a queue worker past the job's TTR.
            'timeout' => 10,
            'connect_timeout' => 5,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        try {
            $response = Craft::createGuzzleClient()->request($method, self::BASE . $path, $options);
        } catch (GuzzleException $e) {
            throw new RuntimeException('GoHighLevel request failed: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        $raw = (string)$response->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : [];
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('GoHighLevel responded with HTTP ' . $status . ': ' . mb_substr($raw, 0, 300));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
