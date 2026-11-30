<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Widens shop_orders.reference for custom prefixes and adds a sequence table for
 * incrementing order numbers (so the counter is atomic and never rewrites Project Config).
 */
class m261130_140000_order_sequences extends Migration
{
    public function safeUp(): bool
    {
        if ($this->db->tableExists('{{%shop_orders}}') && $this->db->columnExists('{{%shop_orders}}', 'reference')) {
            $this->alterColumn('{{%shop_orders}}', 'reference', $this->string(32)->notNull());
        }

        if (!$this->db->tableExists('{{%shop_order_sequences}}')) {
            $this->createTable('{{%shop_order_sequences}}', [
                'id' => $this->primaryKey(),
                'handle' => $this->string(32)->notNull(),
                'lastNumber' => $this->bigInteger()->notNull()->defaultValue(0),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_order_sequences}}', ['handle'], true);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%shop_order_sequences}}');

        return true;
    }
}
