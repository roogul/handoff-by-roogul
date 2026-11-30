<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * Audit trail of every ad-platform send attempt for an order. Holds no personal data: only the
 * platform, outcome, HTTP status and a short note.
 *
 * @property int $id
 * @property int $orderId
 * @property string $platform
 * @property string $eventName
 * @property string $eventId
 * @property string $status sent|retry|failed|skipped
 * @property int $attempt
 * @property int|null $httpStatus
 * @property string|null $detail
 * @property string $dateCreated
 */
class AdEventRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_ad_events}}';
    }
}
