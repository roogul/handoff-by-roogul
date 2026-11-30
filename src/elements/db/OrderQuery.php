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

        if ($this->stripeCheckoutSessionId) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.stripeCheckoutSessionId', $this->stripeCheckoutSessionId));
        }
        if ($this->stripePaymentIntentId) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.stripePaymentIntentId', $this->stripePaymentIntentId));
        }
        if ($this->email) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.email', $this->email));
        }
        if ($this->orderStatus) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.orderStatus', $this->orderStatus));
        }
        if ($this->accessTokenHash) {
            $this->subQuery->andWhere(Db::parseParam('shop_orders.accessTokenHash', $this->accessTokenHash));
        }
        if ($this->needsReview !== null) {
            $this->subQuery->andWhere(['shop_orders.needsReview' => $this->needsReview]);
        }

        return true;
    }
}
