<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Records whether an order line is a download or a session, and the note shown for sessions.
 * Existing lines are downloads, so the default keeps them as they are.
 */
class m261125_100000_session_lines extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%shop_order_lines}}', 'deliveryKind')) {
            $this->addColumn(
                '{{%shop_order_lines}}',
                'deliveryKind',
                $this->string(16)->notNull()->defaultValue('download')->after('fileAssetIds'),
            );
        }
        if (!$this->db->columnExists('{{%shop_order_lines}}', 'deliveryNote')) {
            $this->addColumn(
                '{{%shop_order_lines}}',
                'deliveryNote',
                $this->text()->null()->after('deliveryKind'),
            );
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_order_lines}}', 'deliveryNote')) {
            $this->dropColumn('{{%shop_order_lines}}', 'deliveryNote');
        }
        if ($this->db->columnExists('{{%shop_order_lines}}', 'deliveryKind')) {
            $this->dropColumn('{{%shop_order_lines}}', 'deliveryKind');
        }

        return true;
    }
}
