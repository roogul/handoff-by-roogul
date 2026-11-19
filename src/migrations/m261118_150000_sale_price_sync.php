<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

class m261118_150000_sale_price_sync extends Migration
{
    public function safeUp(): bool
    {
        $table = '{{%shop_product_sync}}';
        if (!$this->db->columnExists($table, 'stripeSalePriceId')) {
            $this->addColumn($table, 'stripeSalePriceId', $this->string()->after('stripeOfferPriceId'));
        }
        if (!$this->db->columnExists($table, 'syncedSalePrice')) {
            $this->addColumn($table, 'syncedSalePrice', $this->integer()->after('syncedOfferPrice'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        $table = '{{%shop_product_sync}}';
        if ($this->db->columnExists($table, 'syncedSalePrice')) {
            $this->dropColumn($table, 'syncedSalePrice');
        }
        if ($this->db->columnExists($table, 'stripeSalePriceId')) {
            $this->dropColumn($table, 'stripeSalePriceId');
        }

        return true;
    }
}
