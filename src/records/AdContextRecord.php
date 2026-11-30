<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * Browser identifiers held between checkout and the server-side send, for consenting buyers only.
 * The row is deleted once the events have been sent, and stale rows are purged.
 *
 * @property int $id
 * @property string $stripeCheckoutSessionId
 * @property string $payload JSON from AdTracking::toArray()
 */
class AdContextRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_ad_contexts}}';
    }
}
