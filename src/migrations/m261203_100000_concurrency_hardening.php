<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;
use craft\helpers\Db;
use craft\helpers\MigrationHelper;
use craft\helpers\StringHelper;
use DateTime;

/**
 * Concurrency and volume hardening:
 * - shop_webhook_events.claimedAt, so concurrent deliveries of one Stripe event cannot both run it.
 * - An index on shop_webhook_events.dateCreated for garbage collection of old rows.
 * - The 'default' order-sequence row, so incrementing references never race to create it.
 * - Explicit indexes for order-line and download lookups (MySQL adds them for foreign keys,
 *   PostgreSQL does not).
 */
class m261203_100000_concurrency_hardening extends Migration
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

        if ($db->tableExists('{{%shop_webhook_events}}')) {
            if (!$db->columnExists('{{%shop_webhook_events}}', 'claimedAt')) {
                $migration->addColumn('{{%shop_webhook_events}}', 'claimedAt', $migration->dateTime()->after('type'));
            }
            if (!MigrationHelper::doesIndexExist('{{%shop_webhook_events}}', ['dateCreated'], false, $db)) {
                $migration->createIndex(null, '{{%shop_webhook_events}}', ['dateCreated'], false);
            }
        }

        if ($db->tableExists('{{%shop_order_sequences}}')) {
            $exists = (new \craft\db\Query())
                ->from('{{%shop_order_sequences}}')
                ->where(['handle' => 'default'])
                ->exists($db);
            if (!$exists) {
                $now = Db::prepareDateForDb(new DateTime());
                $migration->insert('{{%shop_order_sequences}}', [
                    'handle' => 'default',
                    'lastNumber' => 0,
                    'dateCreated' => $now,
                    'dateUpdated' => $now,
                    'uid' => StringHelper::UUID(),
                ]);
            }
        }

        if ($db->tableExists('{{%shop_order_lines}}') && !MigrationHelper::doesIndexExist('{{%shop_order_lines}}', ['orderId'], false, $db)) {
            $migration->createIndex(null, '{{%shop_order_lines}}', ['orderId'], false);
        }
        if ($db->tableExists('{{%shop_downloads}}') && !MigrationHelper::doesIndexExist('{{%shop_downloads}}', ['orderLineId'], false, $db)) {
            $migration->createIndex(null, '{{%shop_downloads}}', ['orderLineId'], false);
        }
    }

    public function safeDown(): bool
    {
        if ($this->db->columnExists('{{%shop_webhook_events}}', 'claimedAt')) {
            $this->dropColumn('{{%shop_webhook_events}}', 'claimedAt');
        }

        return true;
    }
}
