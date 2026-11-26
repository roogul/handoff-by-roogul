<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Snapshots GoHighLevel tags on each order line at purchase time.
 * Existing lines get no tags, so past orders are untouched.
 */
class m261126_100000_line_crm_tags extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%shop_order_lines}}', 'crmGhlTags')) {
            $this->addColumn(
                '{{%shop_order_lines}}',
                'crmGhlTags',
                $this->text()->null()->after('deliveryNote'),
            );
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_order_lines}}', 'crmGhlTags')) {
            $this->dropColumn('{{%shop_order_lines}}', 'crmGhlTags');
        }

        return true;
    }
}
