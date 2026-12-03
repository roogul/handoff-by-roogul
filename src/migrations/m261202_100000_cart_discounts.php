<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Adds shop_discounts for cart bundle / multi-buy discount rules synced to Stripe Coupons.
 */
class m261202_100000_cart_discounts extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%shop_discounts}}')) {
            $this->createTable('{{%shop_discounts}}', [
                'id' => $this->primaryKey(),
                'name' => $this->string(190)->notNull(),
                'enabled' => $this->boolean()->notNull()->defaultValue(true),
                'requiredQuantity' => $this->integer()->notNull()->defaultValue(2),
                'discountType' => $this->string(16)->notNull()->defaultValue('percent'),
                'percentOff' => $this->decimal(5, 2),
                'amountOff' => $this->integer(),
                'currency' => $this->char(3)->notNull()->defaultValue('gbp'),
                'appliesToAll' => $this->boolean()->notNull()->defaultValue(false),
                'eligibleEntryIds' => $this->text(),
                'stripeCouponId' => $this->string(64),
                'lastSyncedAt' => $this->dateTime(),
                'lastSyncError' => $this->text(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_discounts}}', ['enabled'], false);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%shop_discounts}}');

        return true;
    }
}
