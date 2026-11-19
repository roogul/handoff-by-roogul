<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $version
 * @property string $text
 */
class ConsentVersionRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_consent_versions}}';
    }
}
