<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $fieldId
 * @property int $entryId
 * @property string|null $stripeProductId
 * @property string|null $stripePriceId
 * @property string|null $stripeOfferPriceId
 * @property string|null $stripeSalePriceId
 * @property int|null $syncedPrice
 * @property int|null $syncedOfferPrice
 * @property int|null $syncedSalePrice
 * @property string|null $syncedCurrency
 * @property string|null $syncedTaxBehavior
 * @property string $syncStatus
 * @property string|null $syncError
 */
class ProductSyncRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_product_sync}}';
    }
}
