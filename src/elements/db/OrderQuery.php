<?php

declare(strict_types=1);

namespace roogul\handoff\elements\db;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use roogul\handoff\elements\Order;

/**
 * @extends ElementQuery<int, Order>
 */
class OrderQuery extends ElementQuery
{
    public mixed $stripeCheckoutSessionId = null;
    public mixed $stripePaymentIntentId = null;
    public mixed $email = null;
    public mixed $orderStatus = null;
    public mixed $accessTokenHash = null;
    public ?bool $needsReview = null;

    protected array $defaultOrderBy = ['elements.dateCreated' => SORT_DESC];

    public function stripeCheckoutSessionId(mixed $value): static
    {
        $this->stripeCheckoutSessionId = $value;
        return $this;
    }

    public function stripePaymentIntentId(mixed $value): static
    {
        $this->stripePaymentIntentId = $value;
        return $this;
    }

    public function email(mixed $value): static
    {
        $this->email = $value;
        return $this;
    }

    public function orderStatus(mixed $value): static
    {
        $this->orderStatus = $value;
        return $this;
    }

    public function accessTokenHash(mixed $value): static
    {
        $this->accessTokenHash = $value;
        return $this;
    }

    public function needsReview(mixed $value): static
    {
        if ($value === null || $value === '') {
            $this->needsReview = null;
        } else {
            $this->needsReview = (bool)$value;
        }
        return $this;
    }

    protected function beforePrepare(): bool
    {
        if (!parent::beforePrepare()) {
            return false;
        }

        $this->joinElementTable('shop_orders');
        if (Order::hiddenFromCurrentRequest()) {
            $this->subQuery->andWhere('0=1');
        }
        $this->query->addSelect([
            'shop_orders.reference',
            'shop_orders.email',
            'shop_orders.stripeCheckoutSessionId',
            'shop_orders.stripePaymentIntentId',
            'shop_orders.stripeCustomerId',
            'shop_orders.amountSubtotal',
            'shop_orders.amountTax',
            'shop_orders.amountTotal',
            'shop_orders.currency',
            'shop_orders.orderStatus',
            'shop_orders.consentAcceptedAt',
            'shop_orders.consentText',
            'shop_orders.marketingOptIn',
            'shop_orders.adConsent',
            'shop_orders.adConsentAt',
            'shop_orders.accessTokenHash',
            'shop_orders.accessTokenCipher',
            'shop_orders.purchaseSiteId',
            'shop_orders.needsReview',
            'shop_orders.reviewReason',
            'shop_orders.disputedAt',
        ]);

        // Identifier and credential columns are matched exactly. These values come from anonymous
        // requests (thanks page, resend form), so Craft's parseParam syntax ('*', '!=', 'not',
        // ':notempty:', comma lists) must never apply to them, and a falsy value like '0' must
        // not silently drop the filter.
        $this->applyExact('shop_orders.stripeCheckoutSessionId', $this->stripeCheckoutSessionId);
        $this->applyExact('shop_orders.stripePaymentIntentId', $this->stripePaymentIntentId);
        $this->applyExact('shop_orders.email', $this->email);
        $this->applyExact('shop_orders.accessTokenHash', $this->accessTokenHash);
        if ($this->orderStatus) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.orderStatus', $this->orderStatus));
        }
        if ($this->needsReview !== null) {
            $this->subQuery->andWhere(['shop_orders.needsReview' => $this->needsReview]);
        }

        return true;
    }

    /**
     * Adds an exact-match condition. null means "no filter". Anything else that is not a
     * non-empty string (or a list of them) matches nothing.
     */
    private function applyExact(string $column, mixed $value): void
    {
        $condition = self::exactCondition($column, $value);
        if ($condition !== null) {
            $this->subQuery->andWhere($condition);
        }
    }

    /**
     * @return array<mixed>|string|null
     * @internal Public for unit tests.
     */
    public static function exactCondition(string $column, mixed $value): array|string|null
    {
        if ($value === null) {
            return null;
        }
        $values = is_array($value) ? $value : [$value];
        $clean = [];
        foreach ($values as $item) {
            if (is_string($item) && $item !== '') {
                $clean[] = $item;
            } elseif (is_int($item)) {
                $clean[] = (string)$item;
            }
        }
        if ($clean === []) {
            return '0=1';
        }

        return [$column => count($clean) === 1 ? $clean[0] : array_values(array_unique($clean))];
    }
}
