<?php

declare(strict_types=1);

namespace roogul\handoff\elements;

use Craft;
use craft\base\Element;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use DateTime;
use roogul\handoff\domain\Money;
use roogul\handoff\elements\db\OrderQuery;
use roogul\handoff\elements\exporters\OrderExporter;
use roogul\handoff\records\OrderLineRecord;
use roogul\handoff\records\OrderRecord;

class Order extends Element
{
    public ?string $reference = null;
    public ?string $email = null;
    public ?string $stripeCheckoutSessionId = null;
    public ?string $stripePaymentIntentId = null;
    public ?string $stripeCustomerId = null;
    public ?int $amountSubtotal = null;
    public ?int $amountTax = null;
    public ?int $amountTotal = null;
    public ?string $currency = null;
    public ?string $orderStatus = null;
    public DateTime|string|null $consentAcceptedAt = null;
    public ?string $consentText = null;
    public bool $marketingOptIn = false;
    /** The buyer's consent cookie granted marketing when checkout started. Gates ad conversions. */
    public bool $adConsent = false;
    public DateTime|string|null $adConsentAt = null;
    public ?string $accessTokenHash = null;
    public ?string $accessTokenCipher = null;
    public ?int $purchaseSiteId = null;
    public bool $needsReview = false;
    public ?string $reviewReason = null;
    public DateTime|string|null $disputedAt = null;

    public static function displayName(): string
    {
        return Craft::t('handoff-by-roogul', 'Order');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('handoff-by-roogul', 'Orders');
    }

    public static function refHandle(): ?string
    {
        // Orders hold buyer PII and bearer-token material; they are never referenceable from content.
        return null;
    }

    /**
     * Craft's generic element endpoints. They accept any element type and only require control
     * panel access, so they must not return orders to users without the order permissions.
     */
    private const GENERIC_ELEMENT_CONTROLLERS = [
        \craft\controllers\BaseElementsController::class,
        \craft\controllers\ElementSearchController::class,
        \craft\controllers\AppController::class,
        \craft\controllers\RelationalFieldsController::class,
        \craft\controllers\ConditionsController::class,
    ];

    /**
     * Whether the signed-in user may see orders. Console and queue contexts are trusted.
     */
    public static function currentUserCanView(): bool
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return true;
        }
        $user = Craft::$app->getUser()->getIdentity();

        return $user !== null
            && ($user->can('handoff-by-roogul:viewOrders') || $user->can('handoff-by-roogul:manageOrders'));
    }

    /**
     * Whether a request parameter names this element type: `elementType`, or the `type` of any
     * entry in `elements` (app/render-elements).
     *
     * @param mixed $elementType The `elementType` request parameter
     * @param mixed $elements The `elements` body parameter
     */
    public static function isRequestedType(mixed $elementType, mixed $elements = null): bool
    {
        $types = [$elementType];
        if (is_array($elements)) {
            foreach ($elements as $element) {
                $types[] = is_array($element) ? ($element['type'] ?? null) : null;
            }
        }
        foreach ($types as $type) {
            if (is_string($type) && strcasecmp(ltrim(trim($type), '\\'), self::class) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * True while one of Craft's generic element endpoints is handling a request for a user who
     * may not see orders. OrderQuery then matches nothing. This backs up the before-action
     * guard in Plugin::init() and still applies when the plugin is disabled.
     */
    public static function hiddenFromCurrentRequest(): bool
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return false;
        }
        $controller = Craft::$app->controller;
        if ($controller === null) {
            return false;
        }
        foreach (self::GENERIC_ELEMENT_CONTROLLERS as $class) {
            if ($controller instanceof $class) {
                return !self::currentUserCanView();
            }
        }

        return false;
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return false;
    }

    public static function isLocalized(): bool
    {
        return false;
    }

    public static function find(): OrderQuery
    {
        return new OrderQuery(static::class);
    }

    protected static function defineSources(string $context): array
    {
        // Cosmetic: keeps orders out of source lists for users without order permissions.
        // The real controls are the before-action guard in Plugin::init() and
        // hiddenFromCurrentRequest(), because some index requests (source "__IMP__") never
        // look at the sources.
        if (!self::currentUserCanView()) {
            return [];
        }

        return [
            [
                'key' => '*',
                'label' => Craft::t('handoff-by-roogul', 'All'),
                'criteria' => [],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            [
                'key' => 'paid',
                'label' => Craft::t('handoff-by-roogul', 'Paid'),
                'criteria' => ['orderStatus' => 'paid', 'needsReview' => false],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            [
                'key' => 'refunded',
                'label' => Craft::t('handoff-by-roogul', 'Refunded'),
                'criteria' => ['orderStatus' => ['refunded', 'partially_refunded']],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
            [
                'key' => 'review',
                'label' => Craft::t('handoff-by-roogul', 'Needs review'),
                'criteria' => ['needsReview' => true],
                'defaultSort' => ['dateCreated', 'desc'],
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('handoff-by-roogul', 'Reference')],
            'email' => ['label' => Craft::t('handoff-by-roogul', 'Email')],
            'products' => ['label' => Craft::t('handoff-by-roogul', 'Products')],
            'total' => ['label' => Craft::t('handoff-by-roogul', 'Total')],
            'orderStatus' => ['label' => Craft::t('handoff-by-roogul', 'Status')],
            'dateCreated' => ['label' => Craft::t('handoff-by-roogul', 'Date')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['title', 'email', 'products', 'total', 'orderStatus', 'dateCreated'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('handoff-by-roogul', 'Reference'),
            'email' => Craft::t('handoff-by-roogul', 'Email'),
            'amountTotal' => Craft::t('handoff-by-roogul', 'Total'),
            'dateCreated' => Craft::t('handoff-by-roogul', 'Date'),
        ];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['title', 'email', 'reference'];
    }

    protected static function defineActions(string $source): array
    {
        return [];
    }

    protected static function defineExporters(string $source): array
    {
        return [OrderExporter::class];
    }

    /**
     * Keeps bearer-token material out of toArray(), JSON and any generic serialiser.
     */
    public function fields(): array
    {
        $fields = parent::fields();
        unset($fields['accessTokenHash'], $fields['accessTokenCipher'], $fields['stripeCheckoutSessionId']);

        return $fields;
    }

    public function init(): void
    {
        parent::init();
        $this->consentAcceptedAt = $this->asDate($this->consentAcceptedAt);
        $this->disputedAt = $this->asDate($this->disputedAt);
        $this->needsReview = (bool)(int)$this->needsReview;
        $this->marketingOptIn = (bool)(int)$this->marketingOptIn;
        $this->adConsent = (bool)(int)$this->adConsent;
        $this->adConsentAt = $this->asDate($this->adConsentAt);
        foreach (['amountSubtotal', 'amountTax', 'amountTotal', 'purchaseSiteId'] as $name) {
            if ($this->$name !== null && $this->$name !== '') {
                $this->$name = (int)$this->$name;
            }
        }
    }

    public function canView(User $user): bool
    {
        return $user->can('handoff-by-roogul:viewOrders') || $user->can('handoff-by-roogul:manageOrders');
    }

    public function canSave(User $user): bool
    {
        return false;
    }

    public function canDelete(User $user): bool
    {
        return false;
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    protected function cpEditUrl(): ?string
    {
        return $this->id ? UrlHelper::cpUrl('handoff-by-roogul/orders/' . $this->id) : null;
    }

    protected function uiLabel(): ?string
    {
        return $this->reference ?: $this->title;
    }

    protected function searchKeywords(string $attribute): string
    {
        return match ($attribute) {
            'email' => (string)$this->email,
            'reference' => (string)$this->reference,
            default => parent::searchKeywords($attribute),
        };
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'email' => $this->email ? Html::mailto(Html::encode($this->email)) : '',
            'products' => Html::encode(implode(', ', $this->productTitles())),
            'total' => Html::encode($this->totalLabel()),
            'orderStatus' => Html::tag('span', Html::encode($this->statusLabel()), [
                'class' => 'shop-order-status shop-order-status-' . ($this->needsReview ? 'review' : $this->orderStatus),
            ]),
            default => parent::attributeHtml($attribute),
        };
    }

    public function totalLabel(): string
    {
        if ($this->amountTotal === null || $this->currency === null) {
            return '';
        }

        return Money::format($this->amountTotal, $this->currency);
    }

    public function statusLabel(): string
    {
        $label = match ($this->orderStatus) {
            'paid' => Craft::t('handoff-by-roogul', 'Paid'),
            'refunded' => Craft::t('handoff-by-roogul', 'Refunded'),
            'partially_refunded' => Craft::t('handoff-by-roogul', 'Partially refunded'),
            default => (string)$this->orderStatus,
        };
        if ($this->needsReview) {
            $label .= ' · ' . Craft::t('handoff-by-roogul', 'Needs review');
        }

        return $label;
    }

    /** @return list<string> */
    public function productTitles(): array
    {
        if (!$this->id) {
            return [];
        }

        return OrderLineRecord::find()
            ->select(['titleSnapshot'])
            ->where(['orderId' => $this->id])
            ->column();
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            $record = OrderRecord::findOne($this->id) ?? new OrderRecord();
            $record->id = (int)$this->id;
            $record->reference = (string)$this->reference;
            $record->email = (string)$this->email;
            $record->stripeCheckoutSessionId = (string)$this->stripeCheckoutSessionId;
            $record->stripePaymentIntentId = $this->stripePaymentIntentId;
            $record->stripeCustomerId = $this->stripeCustomerId;
            $record->amountSubtotal = (int)$this->amountSubtotal;
            $record->amountTax = (int)$this->amountTax;
            $record->amountTotal = (int)$this->amountTotal;
            $record->currency = (string)$this->currency;
            $record->orderStatus = (string)$this->orderStatus;
            $record->consentAcceptedAt = $this->consentAcceptedAt;
            $record->consentText = $this->consentText;
            $record->marketingOptIn = $this->marketingOptIn;
            $record->adConsent = $this->adConsent;
            $record->adConsentAt = $this->adConsentAt;
            $record->accessTokenHash = (string)$this->accessTokenHash;
            $record->accessTokenCipher = $this->accessTokenCipher;
            $record->purchaseSiteId = (int)$this->purchaseSiteId;
            $record->needsReview = $this->needsReview;
            $record->reviewReason = $this->reviewReason;
            $record->disputedAt = $this->disputedAt;
            $record->save(false);
        }

        parent::afterSave($isNew);
    }

    private function asDate(DateTime|string|null $value): ?DateTime
    {
        if ($value instanceof DateTime) {
            return $value;
        }
        $date = DateTimeHelper::toDateTime($value);

        return $date instanceof DateTime ? $date : null;
    }
}
