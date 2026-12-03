<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $name
 * @property bool $enabled
 * @property int $requiredQuantity
 * @property string $discountType
 * @property float|string|null $percentOff
 * @property int|null $amountOff
 * @property string $currency
 * @property bool $appliesToAll
 * @property string|null $eligibleEntryIds
 * @property string|null $stripeCouponId
 * @property string|null $lastSyncedAt
 * @property string|null $lastSyncError
 */
class DiscountRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_discounts}}';
    }
}
