<?php

declare(strict_types=1);

namespace roogul\handoff\tests\unit;

use PHPUnit\Framework\TestCase;
use roogul\handoff\domain\GhlAccounts;

final class GhlAccountsTest extends TestCase
{
    public function testHydrateFallsBackToLegacySingleAccount(): void
    {
        $accounts = GhlAccounts::hydrate([], [
            'accessToken' => '$GHL_ACCESS_TOKEN',
            'locationId' => 'loc_123',
            'tags' => 'shop-buyer',
            'createOpportunity' => true,
            'pipelineId' => 'pipe_1',
            'pipelineStageId' => 'stage_1',
        ]);

        self::assertCount(1, $accounts);
        self::assertSame(GhlAccounts::PRIMARY_ID, $accounts[0]['id']);
        self::assertSame('loc_123', $accounts[0]['locationId']);
        self::assertTrue($accounts[0]['createOpportunity']);
    }

    public function testEmptyProductOverrideTargetsEveryAccount(): void
    {
        self::assertTrue(GhlAccounts::targetsAccount([], 'primary'));
        self::assertTrue(GhlAccounts::targetsAccount([], 'ghl_abc'));
    }

    public function testSpecificProductOverrideTargetsOnlyListedAccounts(): void
    {
        self::assertTrue(GhlAccounts::targetsAccount(['primary'], 'primary'));
        self::assertFalse(GhlAccounts::targetsAccount(['primary'], 'ghl_other'));
        self::assertTrue(GhlAccounts::targetsAccount(['primary', 'ghl_other'], 'ghl_other'));
    }

    public function testFromPostedDropsBlankRowsAndKeepsFilledOnes(): void
    {
        $accounts = GhlAccounts::fromPosted([
            [
                'id' => 'primary',
                'label' => 'Main',
                'accessToken' => '$GHL_ACCESS_TOKEN',
                'locationId' => 'loc_a',
                'tags' => '',
                'createOpportunity' => false,
                'pipelineId' => '',
                'pipelineStageId' => '',
            ],
            [
                'id' => '',
                'label' => '',
                'accessToken' => '$GHL_ACCESS_TOKEN',
                'locationId' => '',
                'tags' => '',
                'createOpportunity' => false,
                'pipelineId' => '',
                'pipelineStageId' => '',
            ],
            [
                'id' => '',
                'label' => 'Agency',
                'accessToken' => '$GHL_ACCESS_TOKEN_2',
                'locationId' => 'loc_b',
                'tags' => 'agency',
                'createOpportunity' => false,
                'pipelineId' => '',
                'pipelineStageId' => '',
            ],
        ]);

        self::assertCount(2, $accounts);
        self::assertSame('primary', $accounts[0]['id']);
        self::assertSame('Agency', $accounts[1]['label']);
        self::assertSame('loc_b', $accounts[1]['locationId']);
        self::assertNotSame('', $accounts[1]['id']);
    }

    public function testNormaliseIdsAcceptsListsAndJson(): void
    {
        self::assertSame(['primary', 'ghl_ab12'], GhlAccounts::normaliseIds(['primary', 'ghl_ab12', 'BAD ID']));
        self::assertSame(['primary'], GhlAccounts::normaliseIds('["primary"]'));
        self::assertSame([], GhlAccounts::normaliseIds(null));
    }
}
