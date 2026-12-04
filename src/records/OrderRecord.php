<?php

declare(strict_types=1);

namespace roogul\handoff\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $reference
 * @property string $email
 * @property string $stripeCheckoutSessionId
 * @property string|null $stripePaymentIntentId
 * @property string|null $stripeCustomerId
 * @property int $amountSubtotal
 * @property int $amountTax
 * @property int $amountTotal
 * @property string $currency
 * @property string $orderStatus
 * @property string|null $consentAcceptedAt
 * @property string|null $consentText
 * @property bool $marketingOptIn
 * @property bool $adConsent
 * @property string|null $adConsentAt
 * @property string $accessTokenHash
 * @property string|null $accessTokenCipher
 * @property int $purchaseSiteId
 * @property bool $needsReview
 * @property string|null $reviewReason
 * @property string|null $disputedAt
 * @property string|null $pendingEffects JSON list of follow-up work still owed (OrderEffects)
 */
class OrderRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%shop_orders}}';
    }
}
