<?php

declare(strict_types=1);

namespace roogul\handoff\web;

use craft\elements\Asset;
use DateTimeImmutable;
use DateTimeZone;
use roogul\handoff\domain\DownloadPolicy;
use roogul\handoff\domain\Entitlement;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\elements\Order;
use roogul\handoff\Plugin;
use roogul\handoff\records\OrderLineRecord;

/**
 * Shared view data for the thanks page, the order page, and the control panel.
 */
final class OrderPresenter
{
    /** @return list<array<string, mixed>> */
    public function lines(Order $order, string $auth, string $secret): array
    {
        $lines = OrderLineRecord::find()->where(['orderId' => $order->id])->all();
        $grants = Plugin::getInstance()->downloads->grantsForOrder((int)$order->id);
        // Grants are per order line, so two lines that deliver the same file each have their own.
        $grantsByLineAsset = [];
        foreach ($grants as $grant) {
            $grantsByLineAsset[(int)($grant['orderLineId'] ?? 0)][(int)($grant['assetId'] ?? 0)] = $grant;
        }

        $policy = new DownloadPolicy();
        $now = new DateTimeImmutable('now');
        $out = [];
        foreach ($lines as $line) {
            $ids = json_decode((string)$line->fileAssetIds, true);
            $ids = is_array($ids) ? $ids : [];
            $files = [];
            foreach ($ids as $assetId) {
                $assetId = (int)$assetId;
                $grant = $grantsByLineAsset[(int)$line->id][$assetId] ?? null;
                $asset = $assetId ? Asset::find()->id($assetId)->status(null)->one() : null;
                $available = false;
                $reason = null;
                if (is_array($grant)) {
                    $decision = $policy->decide(new Entitlement(
                        revoked: $grant['revokedAt'] !== null,
                        expiresAt: $this->expires($grant['expiresAt'] ?? null),
                        downloadCount: (int)$grant['downloadCount'],
                        downloadLimit: (int)$grant['downloadLimit'],
                        orderStatus: (string)$order->orderStatus,
                    ), $now);
                    $available = $decision->allowed;
                    $reason = $decision->reason;
                }
                $extension = $asset?->getExtension();
                $files[] = [
                    'grantId' => is_array($grant) ? (int)$grant['id'] : 0,
                    'filename' => $asset?->getFilename() ?: 'Download',
                    'kind' => is_string($extension) && $extension !== '' ? strtoupper($extension) : '',
                    'sizeLabel' => $asset !== null ? $this->formatBytes((int)$asset->size) : '',
                    'url' => $this->url($auth, $secret, is_array($grant) ? (int)$grant['id'] : 0),
                    'remaining' => is_array($grant) ? max(0, (int)$grant['downloadLimit'] - (int)$grant['downloadCount']) : 0,
                    'limit' => is_array($grant) ? (int)$grant['downloadLimit'] : 0,
                    'expiresAt' => is_array($grant) ? ($grant['expiresAt'] ?? null) : null,
                    'revoked' => is_array($grant) && $grant['revokedAt'] !== null,
                    'available' => $available,
                    'reason' => $reason,
                    'downloadCount' => is_array($grant) ? (int)$grant['downloadCount'] : 0,
                    'lastDownloadedAt' => is_array($grant) ? ($grant['lastDownloadedAt'] ?? null) : null,
                ];
            }
            $out[] = [
                'title' => (string)$line->titleSnapshot,
                'price' => Money::format((int)$line->priceSnapshot, (string)$order->currency),
                'kind' => ProductKind::normalise($line->deliveryKind ?? null),
                'note' => $line->deliveryNote ?: null,
                'files' => $files,
            ];
        }

        return $out;
    }

    /**
     * Session lines, for the confirmation email and thanks page. Empty for download-only orders.
     *
     * @return list<array{title: string, note: ?string}>
     */
    public function sessions(Order $order): array
    {
        $out = [];
        foreach (OrderLineRecord::find()->where(['orderId' => $order->id])->all() as $line) {
            if (ProductKind::normalise($line->deliveryKind ?? null) !== ProductKind::SESSION) {
                continue;
            }
            $out[] = [
                'title' => (string)$line->titleSnapshot,
                'note' => $line->deliveryNote ?: null,
            ];
        }

        return $out;
    }

    /** @return array{items: list<array<string, mixed>>, subtotal: string, tax: string, total: string, showSubtotal: bool, showTax: bool} */
    public function summary(Order $order): array
    {
        $currency = (string)$order->currency;
        $items = [];
        foreach (OrderLineRecord::find()->where(['orderId' => $order->id])->all() as $line) {
            $items[] = [
                'title' => (string)$line->titleSnapshot,
                'description' => '',
                'qty' => 1,
                'price' => Money::format((int)$line->priceSnapshot, $currency),
            ];
        }

        $tax = (int)($order->amountTax ?? 0);

        return [
            'items' => $items,
            'subtotal' => Money::format((int)($order->amountSubtotal ?? 0), $currency),
            'tax' => Money::format($tax, $currency),
            'total' => Money::format((int)($order->amountTotal ?? 0), $currency),
            'showSubtotal' => true,
            'showTax' => true,
        ];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1) {
            return '';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $value = (float)$bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
            $value /= 1024;
            $unit++;
        }

        return ($unit === 0 ? (string)(int)$value : number_format($value, 1)) . ' ' . $units[$unit];
    }

    private function url(string $auth, string $secret, int $grantId): ?string
    {
        if ($grantId < 1 || $secret === '') {
            return null;
        }
        if ($auth === 'thanks' || $auth === 'session') {
            return Plugin::getInstance()->storefrontUrl('thanks/download/' . rawurlencode($secret) . '/' . $grantId);
        }
        if ($auth === 'access') {
            return Plugin::getInstance()->storefrontUrl('orders/' . rawurlencode($secret) . '/download/' . $grantId);
        }

        return null;
    }

    private function expires(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        // Stored in UTC, like every Craft date column. Parsing in the system timezone would shift
        // the expiry by the site's UTC offset.
        $date = date_create_immutable($value, new DateTimeZone('UTC'));

        return $date instanceof DateTimeImmutable ? $date : null;
    }
}
