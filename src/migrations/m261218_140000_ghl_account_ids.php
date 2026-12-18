<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * shop_order_lines.crmGhlAccountIds: which GoHighLevel accounts a line should sync to.
 * Empty / null means every enabled account (the default).
 */
class m261218_140000_ghl_account_ids extends Migration
{
    public function safeUp(): bool
    {
        if ($this->db->tableExists('{{%shop_order_lines}}') && !$this->db->columnExists('{{%shop_order_lines}}', 'crmGhlAccountIds')) {
            $this->addColumn('{{%shop_order_lines}}', 'crmGhlAccountIds', $this->text()->null()->after('crmGhlTags'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_order_lines}}', 'crmGhlAccountIds')) {
            $this->dropColumn('{{%shop_order_lines}}', 'crmGhlAccountIds');
        }

        return true;
    }
}
