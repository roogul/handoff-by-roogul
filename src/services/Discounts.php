<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Json;
use DateTime;
use roogul\handoff\domain\DiscountMatch;
use roogul\handoff\domain\DiscountRules;
use roogul\handoff\models\Discount;
use roogul\handoff\Plugin;
use roogul\handoff\records\DiscountRecord;
use roogul\handoff\stripe\StripeClientFactory;
use Stripe\Exception\ApiErrorException;

class Discounts extends Component
{
    /** @return list<Discount> */
    public function all(): array
    {
        if (!Craft::$app->getDb()->tableExists(DiscountRecord::tableName())) {
            return [];
        }

        $records = DiscountRecord::find()->orderBy(['id' => SORT_DESC])->all();

        return array_map(fn(DiscountRecord $r) => $this->fromRecord($r), $records);
    }

    public function findById(int $id): ?Discount
    {
        $record = DiscountRecord::findOne($id);

        return $record ? $this->fromRecord($record) : null;
    }

    public function save(Discount $discount): bool
    {
        $discount->name = trim($discount->name);
        $discount->currency = strtolower(trim($discount->currency ?: Plugin::getInstance()->getSettings()->currency));
        $discount->eligibleEntryIds = array_values(array_unique(array_filter(array_map('intval', $discount->eligibleEntryIds))));

        if (!$discount->validate()) {
            return false;
        }

        $record = $discount->id ? DiscountRecord::findOne($discount->id) : null;
        $previousCouponId = $record?->stripeCouponId;
        if ($record === null) {
            $record = new DiscountRecord();
        }

        $record->name = $discount->name;
        $record->enabled = $discount->enabled;
        $record->requiredQuantity = $discount->requiredQuantity;
        $record->discountType = $discount->discountType;
        $record->percentOff = $discount->discountType === DiscountRules::TYPE_PERCENT ? $discount->percentOff : null;
        $record->amountOff = $discount->discountType === DiscountRules::TYPE_FIXED ? $discount->amountOff : null;
        $record->currency = $discount->currency;
        $record->appliesToAll = $discount->appliesToAll;
        $record->eligibleEntryIds = Json::encode($discount->eligibleEntryIds);
        // Every sync creates a new coupon, so the old one never matches the rule just saved.
        // Drop it in the same write, which switches the discount off until the sync succeeds
        // instead of applying the old coupon under the new rule.
        $record->stripeCouponId = null;
        $record->save(false);
        $discount->stripeCouponId = null;

        $discount->id = (int)$record->id;

        $this->syncToStripe($discount, $record, $previousCouponId);

        return true;
    }

    public function delete(int $id): bool
    {
        $record = DiscountRecord::findOne($id);
        if ($record === null) {
            return false;
        }

        $couponId = $record->stripeCouponId;
        $record->delete();

        if ($couponId) {
            $this->deleteStripeCoupon($couponId);
        }

        return true;
    }

    /**
     * Evaluates active, Stripe-synced discount rules for the given cart entries (and optional upsells).
     *
     * @param list<Entry> $entries
     * @param list<Entry> $upsells
     */
    public function bestForEntries(array $entries, array $upsells = []): ?DiscountMatch
    {
        if ($entries === [] && $upsells === []) {
            return null;
        }
        if (!Craft::$app->getDb()->tableExists(DiscountRecord::tableName())) {
            return null;
        }

        $products = Plugin::getInstance()->products;
        $items = [];

        foreach ($entries as $entry) {
            $product = $products->value($entry);
            $amount = $product?->effectivePrice();
            if ($product === null || $amount === null) {
                continue;
            }
            $items[] = [
                'entryId' => (int)$entry->id,
                'amount' => $amount,
                'currency' => strtolower($product->currency),
            ];
        }

        foreach ($upsells as $upsell) {
            $product = $products->value($upsell);
            $amount = $product?->upsellAmount();
            if ($product === null || $amount === null) {
                continue;
            }
            $items[] = [
                'entryId' => (int)$upsell->id,
                'amount' => $amount,
                'currency' => strtolower($product->currency),
            ];
        }

        if ($items === []) {
            return null;
        }

        $records = DiscountRecord::find()
            ->where(['enabled' => true])
            ->andWhere(['not', ['stripeCouponId' => null]])
            ->andWhere(['!=', 'stripeCouponId', ''])
            ->all();

        if ($records === []) {
            return null;
        }

        $specs = array_map(fn(DiscountRecord $r) => $this->fromRecord($r)->toRuleSpec(), $records);

        return DiscountRules::bestMatch($items, $specs);
    }

    private function syncToStripe(Discount $discount, DiscountRecord $record, ?string $previousCouponId): void
    {
        $secret = Plugin::getInstance()->getSettings()->parsedSecretKey() ?? '';
        if ($secret === '') {
            $this->recordSyncError($discount, $record, Craft::t('handoff-by-roogul', 'Stripe secret key is not configured yet.'), $previousCouponId);
            return;
        }

        $params = [
            'duration' => 'once',
            // Stripe limits coupon names to 40 characters.
            'name' => mb_substr($discount->name, 0, 40),
            'metadata' => [
                'craftDiscountId' => (string)$discount->id,
            ],
        ];

        if ($discount->discountType === DiscountRules::TYPE_PERCENT) {
            $params['percent_off'] = (float)$discount->percentOff;
        } else {
            $params['amount_off'] = (int)$discount->amountOff;
            $params['currency'] = strtolower($discount->currency);
        }

        if (!$discount->appliesToAll && $discount->eligibleEntryIds !== []) {
            $stripeProductIds = $this->resolveStripeProductIds($discount->eligibleEntryIds);
            if ($stripeProductIds === null) {
                $this->recordSyncError(
                    $discount,
                    $record,
                    Craft::t('handoff-by-roogul', 'One or more eligible products have not synced to Stripe yet. Sync those products, then save this discount again.'),
                    $previousCouponId,
                );
                return;
            }
            $params['applies_to'] = ['products' => $stripeProductIds];
        }

        try {
            $client = (new StripeClientFactory())->make($secret);
            $coupon = $client->coupons->create($params, StripeClientFactory::idempotent());
        } catch (ApiErrorException $e) {
            Craft::error('Stripe coupon sync failed: ' . $e->getMessage(), __METHOD__);
            $this->recordSyncError($discount, $record, $e->getMessage(), $previousCouponId);
            return;
        }

        $record->stripeCouponId = (string)$coupon->id;
        $record->lastSyncedAt = Db::prepareDateForDb(new DateTime());
        $record->lastSyncError = null;
        $record->save(false);

        $discount->stripeCouponId = $record->stripeCouponId;
        $discount->lastSyncedAt = $record->lastSyncedAt;
        $discount->lastSyncError = null;

        if ($previousCouponId && $previousCouponId !== $record->stripeCouponId) {
            $this->deleteStripeCoupon($previousCouponId);
        }
    }

    /**
     * @param list<int> $entryIds
     * @return list<string>|null Null if any selected entry is missing a synced Stripe Product ID.
     */
    private function resolveStripeProductIds(array $entryIds): ?array
    {
        $products = Plugin::getInstance()->products;
        $entries = Entry::find()->id($entryIds)->status(null)->all();
        $byId = [];
        foreach ($entries as $entry) {
            $byId[(int)$entry->id] = $entry;
        }

        $ids = [];
        foreach ($entryIds as $entryId) {
            $entry = $byId[$entryId] ?? null;
            $product = $entry ? $products->value($entry) : null;
            if ($product === null || !$product->stripeProductId) {
                return null;
            }
            $ids[] = $product->stripeProductId;
        }

        return array_values(array_unique($ids));
    }

    /**
     * The discount stays off at checkout (no coupon) until a sync succeeds. The previous coupon
     * no longer matches the saved rule, so it is deleted from Stripe as a successful sync would.
     */
    private function recordSyncError(Discount $discount, DiscountRecord $record, string $error, ?string $previousCouponId): void
    {
        if ($previousCouponId) {
            $this->deleteStripeCoupon($previousCouponId);
        }
        $record->stripeCouponId = null;
        $record->lastSyncError = $error;
        $record->save(false);
        $discount->stripeCouponId = null;
        $discount->lastSyncError = $error;
    }

    private function deleteStripeCoupon(string $couponId): void
    {
        $secret = Plugin::getInstance()->getSettings()->parsedSecretKey() ?? '';
        if ($secret === '') {
            return;
        }
        try {
            (new StripeClientFactory())->make($secret)->coupons->delete($couponId);
        } catch (ApiErrorException $e) {
            Craft::warning('Could not delete old Stripe coupon ' . $couponId . ': ' . $e->getMessage(), __METHOD__);
        }
    }

    private function fromRecord(DiscountRecord $record): Discount
    {
        $eligible = [];
        if (is_string($record->eligibleEntryIds) && $record->eligibleEntryIds !== '') {
            $decoded = Json::decodeIfJson($record->eligibleEntryIds);
            if (is_array($decoded)) {
                $eligible = array_values(array_unique(array_filter(array_map('intval', $decoded))));
            }
        }

        $model = new Discount();
        $model->id = (int)$record->id;
        $model->name = (string)$record->name;
        $model->enabled = (bool)$record->enabled;
        $model->requiredQuantity = (int)$record->requiredQuantity;
        $model->discountType = (string)$record->discountType;
        $model->percentOff = $record->percentOff !== null ? (float)$record->percentOff : null;
        $model->amountOff = $record->amountOff !== null ? (int)$record->amountOff : null;
        $model->currency = (string)$record->currency;
        $model->appliesToAll = (bool)$record->appliesToAll;
        $model->eligibleEntryIds = $eligible;
        $model->stripeCouponId = $record->stripeCouponId ? (string)$record->stripeCouponId : null;
        $model->lastSyncedAt = $record->lastSyncedAt ? (string)$record->lastSyncedAt : null;
        $model->lastSyncError = $record->lastSyncError ? (string)$record->lastSyncError : null;

        return $model;
    }
}
