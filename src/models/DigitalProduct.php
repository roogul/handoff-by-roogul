<?php

declare(strict_types=1);

namespace roogul\handoff\models;

use craft\base\Model;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use DateTimeImmutable;
use DateTimeInterface;
use roogul\handoff\domain\CrmTags;
use roogul\handoff\domain\GhlAccounts;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\domain\SaleSchedule;
use roogul\handoff\domain\UpsellPricing;
use roogul\handoff\domain\WatermarkText;

/**
 * Value object stored by the Digital Product field.
 */
class DigitalProduct extends Model
{
    /** download (files) or session (no files; a note is shown after purchase). See ProductKind. */
    public string $kind = ProductKind::DOWNLOAD;
    /** Shown to the buyer after a session purchase, for example what happens next. */
    public ?string $sessionNote = null;
    /** @var list<string> GoHighLevel tags added to the buyer's contact after purchase. */
    public array $crmGhlTags = [];
    /**
     * GoHighLevel account ids this product syncs to. Empty means every enabled account.
     *
     * @var list<string>
     */
    public array $crmGhlAccountIds = [];
    public ?int $price = null;
    public string $currency = 'GBP';
    /** @var list<int> */
    public array $fileIds = [];
    public string $taxCode = 'txcd_10302000';
    public ?int $downloadLimit = null;
    public ?int $downloadExpiryDays = null;
    /** inherit | on | off — overrides Settings::$pdfWatermarkEnabled for this product. */
    public string $pdfWatermarkMode = WatermarkText::MODE_INHERIT;
    /** Optional footer text override for this product. */
    public ?string $pdfWatermarkText = null;
    /** Optional position override (header | footer | diagonal) for this product; null inherits global. */
    public ?string $pdfWatermarkPosition = null;
    /** Optional page selection override (e.g. "1, 3-5" or "all") for this product; null inherits global. */
    public ?string $pdfWatermarkPages = null;
    public ?int $offerPrice = null;
    /** @var list<int> */
    public array $upsellEntryIds = [];
    public ?int $salePrice = null;
    public bool $saleEnabled = false;
    public DateTimeInterface|string|null $saleStartsAt = null;
    public DateTimeInterface|string|null $saleEndsAt = null;
    public ?string $stripeProductId = null;
    public ?string $stripePriceId = null;
    public ?string $stripeOfferPriceId = null;
    public ?string $stripeSalePriceId = null;
    public ?int $syncedPrice = null;
    public ?int $syncedOfferPrice = null;
    public ?int $syncedSalePrice = null;
    public ?string $syncedCurrency = null;
    public ?string $syncedTaxBehavior = null;
    public string $syncStatus = 'pending';
    public ?string $syncError = null;
    public bool $priceInvalid = false;
    public bool $offerPriceInvalid = false;
    public bool $salePriceInvalid = false;

    public static function blank(string $currency = 'GBP'): self
    {
        $product = new self();
        $product->currency = strtoupper($currency);

        return $product;
    }

    public static function fromStored(mixed $value): self
    {
        if ($value instanceof self) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return self::blank();
        }

        $product = new self();
        $product->kind = ProductKind::normalise(is_string($value['kind'] ?? null) ? $value['kind'] : null);
        $product->sessionNote = self::nullableString($value['sessionNote'] ?? null);
        $product->crmGhlTags = CrmTags::fromStored($value['crmGhlTags'] ?? []);
        $product->crmGhlAccountIds = GhlAccounts::normaliseIds($value['crmGhlAccountIds'] ?? []);
        $product->price = self::nullableInt($value['price'] ?? null);
        $product->currency = strtoupper((string)($value['currency'] ?? 'GBP'));
        $product->fileIds = self::idList($value['files'] ?? []);
        $product->taxCode = (string)($value['taxCode'] ?? 'txcd_10302000');
        $product->downloadLimit = self::nullableInt($value['downloadLimit'] ?? null);
        $product->downloadExpiryDays = self::nullableInt($value['downloadExpiryDays'] ?? null);
        $wmMode = (string)($value['pdfWatermarkMode'] ?? WatermarkText::MODE_INHERIT);
        $product->pdfWatermarkMode = in_array($wmMode, [WatermarkText::MODE_INHERIT, WatermarkText::MODE_ON, WatermarkText::MODE_OFF], true)
            ? $wmMode
            : WatermarkText::MODE_INHERIT;
        $product->pdfWatermarkText = self::nullableString($value['pdfWatermarkText'] ?? null);
        $wmPos = strtolower(trim((string)($value['pdfWatermarkPosition'] ?? '')));
        $product->pdfWatermarkPosition = in_array($wmPos, WatermarkText::POSITIONS, true) ? $wmPos : null;
        $product->pdfWatermarkPages = self::nullableString($value['pdfWatermarkPages'] ?? null);
        $product->offerPrice = self::nullableInt($value['offerPrice'] ?? null);
        $product->upsellEntryIds = self::idList($value['upsells'] ?? $value['upsellEntryIds'] ?? []);
        $product->salePrice = self::nullableInt($value['salePrice'] ?? null);
        $product->saleEnabled = (bool)($value['saleEnabled'] ?? false);
        $product->saleStartsAt = self::nullableDate($value['saleStartsAt'] ?? null);
        $product->saleEndsAt = self::nullableDate($value['saleEndsAt'] ?? null);
        $product->stripeProductId = self::nullableString($value['stripeProductId'] ?? null);
        $product->stripePriceId = self::nullableString($value['stripePriceId'] ?? null);
        $product->stripeOfferPriceId = self::nullableString($value['stripeOfferPriceId'] ?? null);
        $product->stripeSalePriceId = self::nullableString($value['stripeSalePriceId'] ?? null);
        $product->syncedPrice = self::nullableInt($value['syncedPrice'] ?? null);
        $product->syncedOfferPrice = self::nullableInt($value['syncedOfferPrice'] ?? null);
        $product->syncedSalePrice = self::nullableInt($value['syncedSalePrice'] ?? null);
        $product->syncedCurrency = self::nullableString($value['syncedCurrency'] ?? null);
        $product->syncedTaxBehavior = self::nullableString($value['syncedTaxBehavior'] ?? null);
        $product->syncStatus = (string)($value['syncStatus'] ?? 'pending');
        $product->syncError = self::nullableString($value['syncError'] ?? null);

        return $product;
    }

    /** @param array<string, mixed> $posted */
    public static function fromRequest(array $posted, string $currency): self
    {
        $product = self::blank($currency);
        $product->kind = ProductKind::normalise(is_string($posted['kind'] ?? null) ? $posted['kind'] : null);
        $note = trim((string)($posted['sessionNote'] ?? ''));
        $product->sessionNote = $note !== '' ? $note : null;
        $product->crmGhlTags = CrmTags::fromString(is_string($posted['crmGhlTags'] ?? null) ? $posted['crmGhlTags'] : '');
        $product->crmGhlAccountIds = GhlAccounts::normaliseIds($posted['crmGhlAccountIds'] ?? []);
        $rawPrice = trim((string)($posted['price'] ?? ''));
        if ($rawPrice !== '') {
            try {
                $product->price = Money::toMinor($rawPrice, $currency);
            } catch (\InvalidArgumentException) {
                $product->price = null;
                $product->priceInvalid = true;
            }
        }
        $rawOffer = trim((string)($posted['offerPrice'] ?? ''));
        if ($rawOffer !== '') {
            try {
                $product->offerPrice = Money::toMinor($rawOffer, $currency);
            } catch (\InvalidArgumentException) {
                $product->offerPrice = null;
                $product->offerPriceInvalid = true;
            }
        }
        $rawSale = trim((string)($posted['salePrice'] ?? ''));
        if ($rawSale !== '') {
            try {
                $product->salePrice = Money::toMinor($rawSale, $currency);
            } catch (\InvalidArgumentException) {
                $product->salePrice = null;
                $product->salePriceInvalid = true;
            }
        }
        $product->saleEnabled = (bool)($posted['saleEnabled'] ?? false);
        $product->saleStartsAt = self::postedDate($posted['saleStartsAt'] ?? null);
        $product->saleEndsAt = self::postedDate($posted['saleEndsAt'] ?? null);
        $product->fileIds = self::idList($posted['files'] ?? []);
        $product->upsellEntryIds = self::idList($posted['upsells'] ?? []);
        $taxCode = trim((string)($posted['taxCode'] ?? ''));
        $product->taxCode = $taxCode !== '' ? $taxCode : 'txcd_10302000';
        $product->downloadLimit = self::postedOptionalInt($posted['downloadLimit'] ?? null);
        $product->downloadExpiryDays = self::postedOptionalInt($posted['downloadExpiryDays'] ?? null);
        $wmMode = (string)($posted['pdfWatermarkMode'] ?? WatermarkText::MODE_INHERIT);
        $product->pdfWatermarkMode = in_array($wmMode, [WatermarkText::MODE_INHERIT, WatermarkText::MODE_ON, WatermarkText::MODE_OFF], true)
            ? $wmMode
            : WatermarkText::MODE_INHERIT;
        $wmText = trim((string)($posted['pdfWatermarkText'] ?? ''));
        $product->pdfWatermarkText = $wmText !== '' ? $wmText : null;
        $wmPos = strtolower(trim((string)($posted['pdfWatermarkPosition'] ?? '')));
        $product->pdfWatermarkPosition = in_array($wmPos, WatermarkText::POSITIONS, true) ? $wmPos : null;
        $wmPages = trim((string)($posted['pdfWatermarkPages'] ?? ''));
        $product->pdfWatermarkPages = $wmPages !== '' ? $wmPages : null;

        if ($product->kind === ProductKind::SESSION) {
            // A session has no files or download settings, so anything posted for them is dropped.
            $product->fileIds = [];
            $product->downloadLimit = null;
            $product->downloadExpiryDays = null;
            $product->pdfWatermarkMode = WatermarkText::MODE_INHERIT;
            $product->pdfWatermarkText = null;
            $product->pdfWatermarkPosition = null;
            $product->pdfWatermarkPages = null;
        }

        return $product;
    }

    public function applySync(?SyncState $state): void
    {
        if ($state === null) {
            $this->clearStripe();
            return;
        }

        $this->stripeProductId = $state->stripeProductId;
        $this->stripePriceId = $state->stripePriceId;
        $this->stripeOfferPriceId = $state->stripeOfferPriceId;
        $this->stripeSalePriceId = $state->stripeSalePriceId;
        $this->syncedPrice = $state->syncedPrice;
        $this->syncedOfferPrice = $state->syncedOfferPrice;
        $this->syncedSalePrice = $state->syncedSalePrice;
        $this->syncedCurrency = $state->syncedCurrency;
        $this->syncedTaxBehavior = $state->syncedTaxBehavior;
        $this->syncStatus = $state->status;
        $this->syncError = $state->error;
    }

    public function clearStripe(): void
    {
        $this->stripeProductId = null;
        $this->stripePriceId = null;
        $this->stripeOfferPriceId = null;
        $this->stripeSalePriceId = null;
        $this->syncedPrice = null;
        $this->syncedOfferPrice = null;
        $this->syncedSalePrice = null;
        $this->syncedCurrency = null;
        $this->syncedTaxBehavior = null;
        if ($this->syncStatus === 'synced') {
            $this->syncStatus = 'pending';
        }
    }

    public function isSession(): bool
    {
        return $this->kind === ProductKind::SESSION;
    }

    public function isEmpty(): bool
    {
        return $this->kind === ProductKind::DOWNLOAD
            && $this->sessionNote === null
            && $this->crmGhlTags === []
            && $this->price === null
            && !$this->priceInvalid
            && $this->fileIds === []
            && $this->offerPrice === null
            && !$this->offerPriceInvalid
            && $this->upsellEntryIds === []
            && $this->salePrice === null
            && !$this->salePriceInvalid
            && !$this->saleEnabled
            && $this->saleStartsAt === null
            && $this->saleEndsAt === null;
    }

    /**
     * Whether the synced Stripe Prices still charge what this product shows. After an edit the
     * field holds the new amounts at once, but the Stripe Prices change only when the sync job
     * has run. Until then checkout would charge the old amount, so the product isn't sold.
     * Unknown snapshot values (null, from older installs) are not treated as a mismatch.
     * Pass a null tax behaviour to skip that comparison.
     */
    public function syncedPricesMatch(string $currency, ?string $taxBehavior, ?DateTimeInterface $now = null): bool
    {
        if ($this->syncedPrice !== $this->price) {
            return false;
        }
        if ($this->syncedCurrency !== null && strcasecmp($this->syncedCurrency, $currency) !== 0) {
            return false;
        }
        if ($taxBehavior !== null && $this->syncedTaxBehavior !== null && $this->syncedTaxBehavior !== $taxBehavior) {
            return false;
        }
        if ($this->isOnSale($now) && $this->syncedSalePrice !== $this->salePrice) {
            return false;
        }

        return true;
    }

    /** Whether the synced Offer Price (if any) still matches the Offer price shown. */
    public function syncedOfferPriceMatches(): bool
    {
        return $this->offerPrice === null || $this->syncedOfferPrice === $this->offerPrice;
    }

    public function isOnSale(?DateTimeInterface $now = null): bool
    {
        return SaleSchedule::isOnSale(
            $this->price,
            $this->salePrice,
            $this->saleEnabled,
            $this->saleStartDate(),
            $this->saleEndDate(),
            $now,
        );
    }

    public function effectivePrice(?DateTimeInterface $now = null): ?int
    {
        return SaleSchedule::effectivePrice(
            $this->price,
            $this->salePrice,
            $this->saleEnabled,
            $this->saleStartDate(),
            $this->saleEndDate(),
            $now,
        );
    }

    /** Catalogue / RRP — shown as compare-at when on sale. */
    public function compareAtPrice(?DateTimeInterface $now = null): ?int
    {
        return $this->isOnSale($now) ? $this->price : null;
    }

    public function effectiveStripePriceId(?DateTimeInterface $now = null): ?string
    {
        if ($this->isOnSale($now) && is_string($this->stripeSalePriceId) && $this->stripeSalePriceId !== '') {
            return $this->stripeSalePriceId;
        }

        return $this->stripePriceId;
    }

    public function saleStartDate(): ?DateTimeInterface
    {
        return $this->asDate($this->saleStartsAt);
    }

    public function saleEndDate(): ?DateTimeInterface
    {
        return $this->asDate($this->saleEndsAt);
    }

    public function priceInput(): string
    {
        return $this->formatMinor($this->price);
    }

    public function offerPriceInput(): string
    {
        return $this->formatMinor($this->offerPrice);
    }

    public function salePriceInput(): string
    {
        return $this->formatMinor($this->salePrice);
    }

    /** Amount offered when this product is an upsell (Offer price if set, otherwise the price in effect). */
    public function upsellAmount(?DateTimeInterface $now = null): ?int
    {
        return UpsellPricing::amount($this->offerPrice, $this->effectivePrice($now));
    }

    /** Stripe Price charged when this product is an upsell. Null means it cannot be sold as an upsell yet. */
    public function upsellStripePriceId(?DateTimeInterface $now = null): ?string
    {
        return UpsellPricing::stripePriceId($this->offerPrice, $this->stripeOfferPriceId, $this->effectiveStripePriceId($now));
    }

    public function crmGhlTagsInput(): string
    {
        return implode(', ', $this->crmGhlTags);
    }

    /** @return list<Asset> */
    public function assets(): array
    {
        if ($this->fileIds === []) {
            return [];
        }

        return Asset::find()->id($this->fileIds)->fixedOrder()->status(null)->all();
    }

    /** @return list<Entry> */
    public function upsellEntries(): array
    {
        if ($this->upsellEntryIds === []) {
            return [];
        }

        return Entry::find()
            ->id($this->upsellEntryIds)
            ->fixedOrder()
            ->status(null)
            ->drafts(false)
            ->revisions(false)
            ->site('*')
            ->unique()
            ->all();
    }

    /** @return array<string, mixed> */
    public function toStoredArray(): array
    {
        return [
            'kind' => $this->kind,
            'sessionNote' => $this->sessionNote,
            'crmGhlTags' => $this->crmGhlTags,
            'crmGhlAccountIds' => $this->crmGhlAccountIds,
            'price' => $this->price,
            'currency' => $this->currency,
            'files' => $this->fileIds,
            'taxCode' => $this->taxCode,
            'downloadLimit' => $this->downloadLimit,
            'downloadExpiryDays' => $this->downloadExpiryDays,
            'pdfWatermarkMode' => $this->pdfWatermarkMode,
            'pdfWatermarkText' => $this->pdfWatermarkText,
            'pdfWatermarkPosition' => $this->pdfWatermarkPosition,
            'pdfWatermarkPages' => $this->pdfWatermarkPages,
            'offerPrice' => $this->offerPrice,
            'upsells' => $this->upsellEntryIds,
            'salePrice' => $this->salePrice,
            'saleEnabled' => $this->saleEnabled,
            'saleStartsAt' => $this->dateToStored($this->saleStartsAt),
            'saleEndsAt' => $this->dateToStored($this->saleEndsAt),
            'stripeProductId' => $this->stripeProductId,
            'stripePriceId' => $this->stripePriceId,
            'stripeOfferPriceId' => $this->stripeOfferPriceId,
            'stripeSalePriceId' => $this->stripeSalePriceId,
            'syncedPrice' => $this->syncedPrice,
            'syncedOfferPrice' => $this->syncedOfferPrice,
            'syncedSalePrice' => $this->syncedSalePrice,
            'syncedCurrency' => $this->syncedCurrency,
            'syncedTaxBehavior' => $this->syncedTaxBehavior,
            'syncStatus' => $this->syncStatus,
            'syncError' => $this->syncError,
        ];
    }

    private function formatMinor(?int $amount): string
    {
        if ($amount === null) {
            return '';
        }
        $exponent = Money::exponent($this->currency);
        if ($exponent === 0) {
            return (string)$amount;
        }
        $factor = 10 ** $exponent;
        $negative = $amount < 0;
        $minor = abs($amount);

        return ($negative ? '-' : '') . intdiv($minor, $factor) . '.' . str_pad((string)($minor % $factor), $exponent, '0', STR_PAD_LEFT);
    }

    /** @param mixed $value @return list<int> */
    private static function idList(mixed $value): array
    {
        if ($value instanceof Asset || $value instanceof Entry) {
            return $value->id ? [(int)$value->id] : [];
        }
        if (!is_array($value)) {
            if (is_numeric($value)) {
                return [(int)$value];
            }
            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if (($id instanceof Asset || $id instanceof Entry) && $id->id) {
                $ids[] = (int)$id->id;
            } elseif (is_numeric($id)) {
                $ids[] = (int)$id;
            }
        }

        return array_values(array_unique($ids));
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int)$value;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    private static function postedOptionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int)$value;
    }

    private static function nullableDate(mixed $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = DateTimeHelper::toDateTime($value);

        return $date instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($date)
            : null;
    }

    private static function postedDate(mixed $value): ?DateTimeImmutable
    {
        return self::nullableDate($value);
    }

    private function asDate(DateTimeInterface|string|null $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        return self::nullableDate($value);
    }

    private function dateToStored(DateTimeInterface|string|null $value): ?string
    {
        $date = $this->asDate($value);

        return $date?->format(DATE_ATOM);
    }
}
