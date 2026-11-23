<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $orderLineId
 * @property int|null $assetId
 * @property string $tokenHash
 * @property string|null $tokenCipher
 * @property int $downloadCount
 * @property int $downloadLimit
 * @property string $expiresAt
 * @property string|null $revokedAt
 * @property string|null $lastDownloadedAt
 * @property string|null $lastIp
 */
class DownloadRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_downloads}}';
    }
}
