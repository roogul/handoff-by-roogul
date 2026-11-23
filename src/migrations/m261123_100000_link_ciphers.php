<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Stores encrypted delivery tokens so public resend can reuse links without rotating them.
 */
class m261123_100000_link_ciphers extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%shop_orders}}', 'accessTokenCipher')) {
            $this->addColumn(
                '{{%shop_orders}}',
                'accessTokenCipher',
                $this->text()->null()->after('accessTokenHash'),
            );
        }
        if (!$this->db->columnExists('{{%shop_downloads}}', 'tokenCipher')) {
            $this->addColumn(
                '{{%shop_downloads}}',
                'tokenCipher',
                $this->text()->null()->after('tokenHash'),
            );
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_orders}}', 'accessTokenCipher')) {
            $this->dropColumn('{{%shop_orders}}', 'accessTokenCipher');
        }
        if ($this->db->columnExists('{{%shop_downloads}}', 'tokenCipher')) {
            $this->dropColumn('{{%shop_downloads}}', 'tokenCipher');
        }

        return true;
    }
}
