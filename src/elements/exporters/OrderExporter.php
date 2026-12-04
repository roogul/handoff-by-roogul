<?php

declare(strict_types=1);

namespace roogul\handoff\elements\exporters;

use Craft;
use craft\base\ElementExporter;
use craft\db\QueryAbortedException;
use craft\elements\db\ElementQueryInterface;
use craft\helpers\Db;
use roogul\handoff\elements\Order;
use roogul\handoff\records\OrderLineRecord;

/**
 * Order export with an explicit column list.
 *
 * Craft's built-in Raw and Expanded exporters dump every selected column and public property,
 * which would include bearer-token hashes, sealed tokens and Stripe Checkout Session IDs
 * (the thanks page accepts those). This exporter leaves all of them out.
 */
class OrderExporter extends ElementExporter
{
    public static function displayName(): string
    {
        return Craft::t('handoff-by-roogul', 'Orders');
    }

    public function export(ElementQueryInterface $query): mixed
    {
        if (!Order::currentUserCanView()) {
            return [];
        }

        // Craft's spreadsheet formatters read the data more than once, so this returns an array.
        // Product titles are loaded once per batch rather than once per order.
        $rows = [];
        try {
            foreach (Db::batch($query, 500) as $orders) {
                /** @var list<Order> $orders */
                $titles = [];
                $ids = array_map(static fn(Order $order) => (int)$order->id, $orders);
                $lines = OrderLineRecord::find()
                    ->select(['orderId', 'titleSnapshot'])
                    ->where(['orderId' => $ids])
                    ->orderBy(['id' => SORT_ASC])
                    ->asArray()
                    ->all();
                foreach ($lines as $line) {
                    $titles[(int)$line['orderId']][] = (string)$line['titleSnapshot'];
                }
                foreach ($orders as $order) {
                    $rows[] = self::row($order, $titles[(int)$order->id] ?? []);
                }
            }
        } catch (QueryAbortedException) {
            // Craft aborts a query that can match nothing (for example an empty ID list or a
            // search with no results). all() swallows that, but batched queries don't. The abort
            // happens before the first batch, so this is an empty export, as with all().
            return [];
        }

        return $rows;
    }

    /**
     * One export row. Never add credential columns here: accessTokenHash, accessTokenCipher and
     * stripeCheckoutSessionId must not leave the database.
     *
     * @param list<string> $productTitles
     * @return array<string, string|int>
     */
    public static function row(Order $order, array $productTitles): array
    {
        return [
            'reference' => (string)$order->reference,
            'email' => (string)$order->email,
            'products' => implode(', ', $productTitles),
            'subtotal' => (int)$order->amountSubtotal,
            'tax' => (int)$order->amountTax,
            'total' => (int)$order->amountTotal,
            'currency' => (string)$order->currency,
            'status' => (string)$order->orderStatus,
            'needsReview' => $order->needsReview ? 'yes' : 'no',
            'reviewReason' => (string)$order->reviewReason,
            'marketingOptIn' => $order->marketingOptIn ? 'yes' : 'no',
            'stripePaymentIntentId' => (string)$order->stripePaymentIntentId,
            'dateCreated' => $order->dateCreated?->format(DATE_ATOM) ?? '',
        ];
    }
}
