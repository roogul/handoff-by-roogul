<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $orderId
 * @property int|null $productEntryId
 * @property string $titleSnapshot
 * @property int $priceSnapshot
 * @property string $fileAssetIds
 * @property string $deliveryKind download|session
 * @property string|null $deliveryNote
 * @property string|null $crmGhlTags JSON list of GoHighLevel tags snapshot at purchase
 */
class OrderLineRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_order_lines}}';
    }
}
