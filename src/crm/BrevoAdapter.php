<?php

declare(strict_types=1);

namespace roogul\handoff\crm;

use Craft;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

final class BrevoAdapter implements CrmAdapterInterface
{
    /**
     * @param list<int> $listIds
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly array $listIds,
    ) {
    }

    public function name(): string
    {
        return 'Brevo';
    }

    public function sync(BuyerPayload $buyer): void
    {
        // List/email only — no custom Brevo attributes required on the client account.
        $body = [
            'email' => $buyer->email,
            'updateEnabled' => true,
        ];
        if ($this->listIds !== []) {
            $body['listIds'] = $this->listIds;
        }

        try {
            $response = Craft::createGuzzleClient()->request('POST', 'https://api.brevo.com/v3/contacts', [
                'headers' => [
                    'api-key' => $this->apiKey,
                    'accept' => 'application/json',
                    'content-type' => 'application/json',
                ],
                'json' => $body,
                'http_errors' => false,
                // Bounded so a slow CRM can't hold a queue worker past the job's TTR.
                'timeout' => 10,
                'connect_timeout' => 5,
            ]);
        } catch (GuzzleException $e) {
            throw new RuntimeException('Brevo request failed: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return;
        }

        throw new RuntimeException('Brevo responded with HTTP ' . $status . ': ' . mb_substr((string)$response->getBody(), 0, 300));
    }
}
