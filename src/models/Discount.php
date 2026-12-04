<?php

declare(strict_types=1);

namespace roogul\handoff\models;

use Craft;
use craft\base\Model;
use roogul\handoff\domain\DiscountRules;
use roogul\handoff\domain\Money;

class Discount extends Model
{
    public ?int $id = null;
    public string $name = '';
    public bool $enabled = true;
    public int $requiredQuantity = 2;
    public string $discountType = DiscountRules::TYPE_PERCENT;
    public ?float $percentOff = null;
    /** Minor units (e.g. 1500 for £15.00). */
    public ?int $amountOff = null;
    public string $currency = 'gbp';
    public bool $appliesToAll = false;
    /** @var list<int> Empty means any product is eligible. */
    public array $eligibleEntryIds = [];
    public ?string $stripeCouponId = null;
    public ?string $lastSyncedAt = null;
    public ?string $lastSyncError = null;

    protected function defineRules(): array
    {
        return [
            [['name', 'discountType', 'currency'], 'required'],
            [['name'], 'string', 'max' => 190],
            [['enabled', 'appliesToAll'], 'boolean'],
            [['requiredQuantity'], 'integer', 'min' => 1, 'max' => 50],
            [['discountType'], 'in', 'range' => [DiscountRules::TYPE_PERCENT, DiscountRules::TYPE_FIXED]],
            [['currency'], 'string', 'length' => 3],
            [['percentOff'], 'validatePercentOff', 'skipOnEmpty' => false],
            [['amountOff'], 'validateAmountOff', 'skipOnEmpty' => false],
        ];
    }

    public function validatePercentOff(string $attribute): void
    {
        if ($this->discountType !== DiscountRules::TYPE_PERCENT) {
            return;
        }
        if ($this->percentOff === null || $this->percentOff <= 0 || $this->percentOff > 100) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Enter a percentage between 1 and 100.'));
        }
    }

    public function validateAmountOff(string $attribute): void
    {
        if ($this->discountType !== DiscountRules::TYPE_FIXED) {
            return;
        }
        if ($this->amountOff === null || $this->amountOff <= 0) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Enter a discount amount greater than 0.'));
        } elseif ($this->amountOff > Money::maxAmount((string)$this->currency)) {
            $this->addError($attribute, Craft::t('handoff-by-roogul', 'Discount amounts can be up to {max}.', [
                'max' => Money::format(Money::maxAmount((string)$this->currency), (string)$this->currency),
            ]));
        }
    }

    public function formattedValue(): string
    {
        if ($this->discountType === DiscountRules::TYPE_PERCENT && $this->percentOff !== null) {
            $formatted = rtrim(rtrim(number_format($this->percentOff, 2, '.', ''), '0'), '.');
            return $formatted . '% off';
        }
        if ($this->discountType === DiscountRules::TYPE_FIXED && $this->amountOff !== null) {
            return Money::format($this->amountOff, $this->currency) . ' off';
        }

        return '—';
    }

    public function amountOffDisplay(): string
    {
        if ($this->amountOff === null) {
            return '';
        }

        return number_format(Money::toMajor($this->amountOff, $this->currency), 2, '.', '');
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     enabled: bool,
     *     requiredQuantity: int,
     *     discountType: string,
     *     percentOff: ?float,
     *     amountOff: ?int,
     *     currency: string,
     *     appliesToAll: bool,
     *     eligibleEntryIds: list<int>,
     *     stripeCouponId: ?string,
     * }
     */
    public function toRuleSpec(): array
    {
        return [
            'id' => (int)$this->id,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'requiredQuantity' => $this->requiredQuantity,
            'discountType' => $this->discountType,
            'percentOff' => $this->percentOff,
            'amountOff' => $this->amountOff,
            'currency' => strtolower($this->currency),
            'appliesToAll' => $this->appliesToAll,
            'eligibleEntryIds' => $this->eligibleEntryIds,
            'stripeCouponId' => $this->stripeCouponId,
        ];
    }
}
