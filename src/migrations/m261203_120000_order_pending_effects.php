<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * shop_orders.pendingEffects: follow-up work (delivery email, admin alert, CRM, ads) a new order
 * still owes, so a webhook retry can finish what a failed delivery left undone.
 */
class m261203_120000_order_pending_effects extends Migration
{
    public function safeUp(): bool
    {
        self::apply($this);

        return true;
    }

    /** Shared with Install so fresh installs get the same schema. */
    public static function apply(Migration $migration): void
    {
        $db = $migration->db;
        if ($db->tableExists('{{%shop_orders}}') && !$db->columnExists('{{%shop_orders}}', 'pendingEffects')) {
            $migration->addColumn('{{%shop_orders}}', 'pendingEffects', $migration->string(255)->null()->after('disputedAt'));
        }
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_orders}}', 'pendingEffects')) {
            $this->dropColumn('{{%shop_orders}}', 'pendingEffects');
        }

        return true;
    }
}
