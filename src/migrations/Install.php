<?php

declare(strict_types=1);

namespace roogul\handoff\migrations;

use craft\db\Migration;
use craft\helpers\StringHelper;
use DateTime;
use roogul\handoff\domain\ConsentCopy;

class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%shop_orders}}')) {
            $this->createTable('{{%shop_orders}}', [
                'id' => $this->integer()->notNull(),
                'reference' => $this->string(32)->notNull(),
                'email' => $this->string()->notNull(),
                'stripeCheckoutSessionId' => $this->string()->notNull(),
                'stripePaymentIntentId' => $this->string(),
                'stripeCustomerId' => $this->string(),
                'amountSubtotal' => $this->bigInteger()->notNull(),
                'amountTax' => $this->bigInteger()->notNull()->defaultValue(0),
                'amountTotal' => $this->bigInteger()->notNull(),
                'currency' => $this->char(3)->notNull(),
                'orderStatus' => $this->string(32)->notNull(),
                'consentAcceptedAt' => $this->dateTime(),
                'consentText' => $this->text(),
                'marketingOptIn' => $this->boolean()->notNull()->defaultValue(false),
                'adConsent' => $this->boolean()->notNull()->defaultValue(false),
                'adConsentAt' => $this->dateTime(),
                'accessTokenHash' => $this->char(64)->notNull(),
                'accessTokenCipher' => $this->text(),
                'purchaseSiteId' => $this->integer()->notNull(),
                'needsReview' => $this->boolean()->notNull()->defaultValue(false),
                'reviewReason' => $this->string(),
                'disputedAt' => $this->dateTime(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
                'PRIMARY KEY([[id]])',
            ]);
            $this->addForeignKey(null, '{{%shop_orders}}', ['id'], '{{%elements}}', ['id'], 'CASCADE', null);
            $this->createIndex(null, '{{%shop_orders}}', ['stripeCheckoutSessionId'], true);
            $this->createIndex(null, '{{%shop_orders}}', ['reference'], true);
            $this->createIndex(null, '{{%shop_orders}}', ['accessTokenHash'], true);
            $this->createIndex(null, '{{%shop_orders}}', ['email']);
            $this->createIndex(null, '{{%shop_orders}}', ['stripePaymentIntentId']);
            $this->createIndex(null, '{{%shop_orders}}', ['orderStatus']);
        } else {
            if (!$this->db->columnExists('{{%shop_orders}}', 'marketingOptIn')) {
                $this->addColumn('{{%shop_orders}}', 'marketingOptIn', $this->boolean()->notNull()->defaultValue(false)->after('consentText'));
            }
            if (!$this->db->columnExists('{{%shop_orders}}', 'accessTokenCipher')) {
                $this->addColumn('{{%shop_orders}}', 'accessTokenCipher', $this->text()->null()->after('accessTokenHash'));
            }
            if (!$this->db->columnExists('{{%shop_orders}}', 'adConsent')) {
                $this->addColumn('{{%shop_orders}}', 'adConsent', $this->boolean()->notNull()->defaultValue(false)->after('marketingOptIn'));
            }
            if (!$this->db->columnExists('{{%shop_orders}}', 'adConsentAt')) {
                $this->addColumn('{{%shop_orders}}', 'adConsentAt', $this->dateTime()->null()->after('adConsent'));
            }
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

        if ($this->db->tableExists('{{%shop_downloads}}') && !$this->db->columnExists('{{%shop_downloads}}', 'tokenCipher')) {
            $this->addColumn('{{%shop_downloads}}', 'tokenCipher', $this->text()->null()->after('tokenHash'));
        }

        if (!$this->db->tableExists('{{%shop_order_lines}}')) {
            $this->createTable('{{%shop_order_lines}}', [
                'id' => $this->primaryKey(),
                'orderId' => $this->integer()->notNull(),
                'productEntryId' => $this->integer(),
                'titleSnapshot' => $this->string()->notNull(),
                'priceSnapshot' => $this->bigInteger()->notNull(),
                'fileAssetIds' => $this->text()->notNull(),
                'deliveryKind' => $this->string(16)->notNull()->defaultValue('download'),
                'deliveryNote' => $this->text(),
                'crmGhlTags' => $this->text(),
                'crmGhlAccountIds' => $this->text(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->addForeignKey(null, '{{%shop_order_lines}}', ['orderId'], '{{%shop_orders}}', ['id'], 'CASCADE', null);
            $this->addForeignKey(null, '{{%shop_order_lines}}', ['productEntryId'], '{{%elements}}', ['id'], 'SET NULL', null);
        }

        if (!$this->db->tableExists('{{%shop_downloads}}')) {
            $this->createTable('{{%shop_downloads}}', [
                'id' => $this->primaryKey(),
                'orderLineId' => $this->integer()->notNull(),
                'assetId' => $this->integer(),
                'tokenHash' => $this->char(64)->notNull(),
                'tokenCipher' => $this->text(),
                'downloadCount' => $this->integer()->notNull()->defaultValue(0),
                'downloadLimit' => $this->integer()->notNull(),
                'expiresAt' => $this->dateTime()->notNull(),
                'revokedAt' => $this->dateTime(),
                'lastDownloadedAt' => $this->dateTime(),
                'lastIp' => $this->char(64),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->addForeignKey(null, '{{%shop_downloads}}', ['orderLineId'], '{{%shop_order_lines}}', ['id'], 'CASCADE', null);
            $this->addForeignKey(null, '{{%shop_downloads}}', ['assetId'], '{{%elements}}', ['id'], 'SET NULL', null);
            $this->createIndex(null, '{{%shop_downloads}}', ['tokenHash'], true);
        }

        if (!$this->db->tableExists('{{%shop_webhook_events}}')) {
            $this->createTable('{{%shop_webhook_events}}', [
                'id' => $this->primaryKey(),
                'stripeEventId' => $this->string()->notNull(),
                'type' => $this->string()->notNull(),
                'processedAt' => $this->dateTime(),
                'error' => $this->text(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_webhook_events}}', ['stripeEventId'], true);
        }

        if (!$this->db->tableExists('{{%shop_product_sync}}')) {
            $this->createTable('{{%shop_product_sync}}', [
                'id' => $this->primaryKey(),
                'fieldId' => $this->integer()->notNull(),
                'entryId' => $this->integer()->notNull(),
                'stripeProductId' => $this->string(),
                'stripePriceId' => $this->string(),
                'stripeOfferPriceId' => $this->string(),
                'stripeSalePriceId' => $this->string(),
                'syncedPrice' => $this->integer(),
                'syncedOfferPrice' => $this->integer(),
                'syncedSalePrice' => $this->integer(),
                'syncedCurrency' => $this->char(3),
                'syncedTaxBehavior' => $this->string(16),
                'syncStatus' => $this->string(16)->notNull()->defaultValue('pending'),
                'syncError' => $this->text(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_product_sync}}', ['fieldId', 'entryId'], true);
            $this->addForeignKey(null, '{{%shop_product_sync}}', ['fieldId'], '{{%fields}}', ['id'], 'CASCADE', null);
            $this->addForeignKey(null, '{{%shop_product_sync}}', ['entryId'], '{{%elements}}', ['id'], 'CASCADE', null);
        } else {
            if (!$this->db->columnExists('{{%shop_product_sync}}', 'stripeOfferPriceId')) {
                $this->addColumn('{{%shop_product_sync}}', 'stripeOfferPriceId', $this->string()->after('stripePriceId'));
            }
            if (!$this->db->columnExists('{{%shop_product_sync}}', 'stripeSalePriceId')) {
                $this->addColumn('{{%shop_product_sync}}', 'stripeSalePriceId', $this->string()->after('stripeOfferPriceId'));
            }
            if (!$this->db->columnExists('{{%shop_product_sync}}', 'syncedOfferPrice')) {
                $this->addColumn('{{%shop_product_sync}}', 'syncedOfferPrice', $this->integer()->after('syncedPrice'));
            }
            if (!$this->db->columnExists('{{%shop_product_sync}}', 'syncedSalePrice')) {
                $this->addColumn('{{%shop_product_sync}}', 'syncedSalePrice', $this->integer()->after('syncedOfferPrice'));
            }
        }

        if (!$this->db->tableExists('{{%shop_consent_versions}}')) {
            $this->createTable('{{%shop_consent_versions}}', [
                'id' => $this->primaryKey(),
                'version' => $this->integer()->notNull(),
                'text' => $this->text()->notNull(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, '{{%shop_consent_versions}}', ['version'], true);
            $now = (new DateTime())->format('Y-m-d H:i:s');
            $this->insert('{{%shop_consent_versions}}', [
                'version' => 1,
                'text' => ConsentCopy::DEFAULT_TEXT,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ]);
        }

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

        m261203_100000_concurrency_hardening::apply($this);
        m261203_120000_order_pending_effects::apply($this);
        m261203_130000_wide_order_amounts::apply($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%shop_discounts}}');
        $this->dropTableIfExists('{{%shop_ad_events}}');
        $this->dropTableIfExists('{{%shop_ad_contexts}}');
        $this->dropTableIfExists('{{%shop_order_sequences}}');
        $this->dropTableIfExists('{{%shop_downloads}}');
        $this->dropTableIfExists('{{%shop_order_lines}}');
        $this->dropTableIfExists('{{%shop_orders}}');
        $this->dropTableIfExists('{{%shop_webhook_events}}');
        $this->dropTableIfExists('{{%shop_product_sync}}');
        $this->dropTableIfExists('{{%shop_consent_versions}}');

        return true;
    }
}
