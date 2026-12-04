<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;
use yii\db\Schema;

/**
 * Widens the order amount columns to BIGINT.
 *
 * Each price is capped at 2,147,483,647 minor units (Money::maxAmount()), but an order's
 * subtotal, tax and total add up several prices plus tax, and Stripe accepts totals well above
 * that in currencies like IDR and COP. In a signed INT column the order insert failed, the
 * webhook answered 500 on every retry, and the buyer was charged without getting an order.
 */
class m261203_130000_wide_order_amounts extends Migration
{
    /** @var array<string, array<string, bool>> table => column => has a default of 0 */
    private const COLUMNS = [
        '{{%shop_orders}}' => [
            'amountSubtotal' => false,
            'amountTax' => true,
            'amountTotal' => false,
        ],
        '{{%shop_order_lines}}' => [
            'priceSnapshot' => false,
        ],
    ];

    public function safeUp(): bool
    {
        self::apply($this);

        return true;
    }

    /** Shared with Install, so it's safe to run on a schema that is already wide. */
    public static function apply(Migration $migration): void
    {
        $db = $migration->db;
        foreach (self::COLUMNS as $table => $columns) {
            if (!$db->tableExists($table)) {
                continue;
            }
            $schema = $db->getTableSchema($table, true);
            foreach ($columns as $column => $hasDefault) {
                $current = $schema?->getColumn($column);
                if ($current === null || $current->type === Schema::TYPE_BIGINT) {
                    continue;
                }
                $type = $migration->bigInteger()->notNull();
                if ($hasDefault) {
                    $type->defaultValue(0);
                }
                $migration->alterColumn($table, $column, $type);
            }
        }
    }

    public function safeDown(): bool
    {
        echo "m261203_130000_wide_order_amounts cannot be reverted: amounts above the INT range would be lost.\n";

        return false;
    }
}
