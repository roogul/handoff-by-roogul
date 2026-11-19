<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

class m261118_140000_marketing_opt_in extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%shop_orders}}';
        if (!$this->db->columnExists($table, 'marketingOptIn')) {
            $this->addColumn($table, 'marketingOptIn', $this->boolean()->notNull()->defaultValue(false)->after('consentText'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%shop_orders}}';
        if ($this->db->columnExists($table, 'marketingOptIn')) {
            $this->dropColumn($table, 'marketingOptIn');
        }

        return true;
    }
}
