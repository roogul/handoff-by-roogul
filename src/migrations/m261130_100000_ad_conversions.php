<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;

/**
 * Server-side ad conversions: marketing consent on the order, a short-lived store for browser
 * identifiers, and an audit log of every send. Existing orders get "no consent", so nothing is
 * ever sent retroactively.
 */
class m261130_100000_ad_conversions extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%shop_orders}}', 'adConsent')) {
            $this->addColumn(
                '{{%shop_orders}}',
                'adConsent',
                $this->boolean()->notNull()->defaultValue(false)->after('marketingOptIn'),
            );
        }
        if (!$this->db->columnExists('{{%shop_orders}}', 'adConsentAt')) {
            $this->addColumn(
                '{{%shop_orders}}',
                'adConsentAt',
                $this->dateTime()->null()->after('adConsent'),
            );
        }

        if (!$this->db->tableExists('{{%shop_ad_contexts}}')) {
            $this->createTable('{{%shop_ad_contexts}}', [
                'id' => $this->primaryKey(),
                'stripeCheckoutSessionId' => $this->string()->notNull(),
                'payload' => $this->text()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_ad_contexts}}', ['stripeCheckoutSessionId'], true);
            $this->createIndex(null, '{{%shop_ad_contexts}}', ['dateCreated']);
        }

        if (!$this->db->tableExists('{{%shop_ad_events}}')) {
            $this->createTable('{{%shop_ad_events}}', [
                'id' => $this->primaryKey(),
                'orderId' => $this->integer()->notNull(),
                'platform' => $this->string(16)->notNull(),
                'eventName' => $this->string(32)->notNull()->defaultValue('purchase'),
                'eventId' => $this->string(64)->notNull(),
                'status' => $this->string(16)->notNull(),
                'attempt' => $this->smallInteger()->notNull()->defaultValue(1),
                'httpStatus' => $this->smallInteger(),
                'detail' => $this->string(255),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->addForeignKey(null, '{{%shop_ad_events}}', ['orderId'], '{{%shop_orders}}', ['id'], 'CASCADE', null);
            $this->createIndex(null, '{{%shop_ad_events}}', ['orderId', 'platform']);
        }

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%shop_ad_events}}');
        $this->dropTableIfExists('{{%shop_ad_contexts}}');
        foreach (['adConsentAt', 'adConsent'] as $column) {
            if ($this->db->columnExists('{{%shop_orders}}', $column)) {
                $this->dropColumn('{{%shop_orders}}', $column);
            }
        }

        return true;
    }
}
