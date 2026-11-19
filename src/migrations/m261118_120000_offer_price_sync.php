<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

class m261118_120000_offer_price_sync extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%shop_product_sync}}';
        if (!$this->db->columnExists($table, 'stripeOfferPriceId')) {
            $this->addColumn($table, 'stripeOfferPriceId', $this->string()->after('stripePriceId'));
        }
        if (!$this->db->columnExists($table, 'syncedOfferPrice')) {
            $this->addColumn($table, 'syncedOfferPrice', $this->integer()->after('syncedPrice'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%shop_product_sync}}';
        if ($this->db->columnExists($table, 'syncedOfferPrice')) {
            $this->dropColumn($table, 'syncedOfferPrice');
        }
        if ($this->db->columnExists($table, 'stripeOfferPriceId')) {
            $this->dropColumn($table, 'stripeOfferPriceId');
        }

        return true;
    }
}
