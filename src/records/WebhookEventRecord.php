<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $stripeEventId
 * @property string $type
 * @property string|null $claimedAt
 * @property string|null $processedAt
 * @property string|null $error
 */
class WebhookEventRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_webhook_events}}';
    }
}
