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
 */
class OrderLineRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_order_lines}}';
    }
}
