<?php

declare(strict_types=1);

namespace roogul\handoff\fields;

use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\Html;
use roogul\handoff\domain\Money;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\Plugin;
use roogul\handoff\stripe\DashboardLinks;
use roogul\handoff\validators\DigitalProductValidator;
use yii\db\Schema;

class DigitalProductField extends Field
{
    public static function displayName(): string
    {
        return Craft::t('handoff-by-roogul', 'Digital Product');
    }

    public static function icon(): string
    {
        return 'download';
    }

    public static function phpType(): string
    {
        return DigitalProduct::class;
    }

    public static function dbType(): array|string|null
    {
        return Schema::TYPE_JSON;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof DigitalProduct) {
            return $value;
        }

        $product = DigitalProduct::fromStored($value);
        $this->overlaySync($product, $element);

        return $product;
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        $posted = is_array($value) ? $value : [];
        $currency = Plugin::getInstance()->getSettings()->currency;
        $product = DigitalProduct::fromRequest($posted, $currency);
        $this->overlaySync($product, $element);

        return $product;
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if (!$value instanceof DigitalProduct || ($value->isEmpty() && !$value->stripeProductId)) {
            return null;
        }

        return $value->toStoredArray();
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return !$value instanceof DigitalProduct || $value->isEmpty();
    }

    public function getElementValidationRules(): array
    {
        return [
            [DigitalProductValidator::class, 'skipOnEmpty' => true],
        ];
    }

    public function getSearchKeywords(mixed $value, ElementInterface $element): string
    {
        if (!$value instanceof DigitalProduct || $value->price === null) {
            return '';
        }

        return (string)$value->priceInput();
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        if (!$value instanceof DigitalProduct) {
            $normalized = $this->normalizeValue($value, $element);
            $value = $normalized instanceof DigitalProduct ? $normalized : DigitalProduct::blank();
        }

        $settings = Plugin::getInstance()->getSettings();
        return Craft::$app->getView()->renderTemplate('handoff-by-roogul/_components/field.twig', [
            'field' => $this,
            'element' => $element,
            'value' => $value,
            'name' => $this->handle,
            'id' => Html::id($this->handle),
            'inline' => $inline,
            'currency' => $settings->currency,
            'currencySymbol' => Money::symbol($settings->currency),
            'stripeProductUrl' => DashboardLinks::product($value->stripeProductId, $settings->keyMode()),
            'stripePriceUrl' => null,
        ]);
    }

    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        if (!$element instanceof Entry || !$element->id || $this->id === null) {
            return;
        }

        $value = $element->getFieldValue($this->handle);
        $ids = $value instanceof DigitalProduct ? $value->fileIds : [];
        $this->saveFileRelations($element, $ids);
    }

    private function overlaySync(DigitalProduct $product, ?ElementInterface $element): void
    {
        if (!$element?->id || !$this->id) {
            $product->clearStripe();
            return;
        }

        $state = Plugin::getInstance()->products->syncState((int)$this->id, (int)$element->id);
        $product->applySync($state);
    }

    /** @param list<int> $targetIds */
    private function saveFileRelations(ElementInterface $element, array $targetIds): void
    {
        $db = Craft::$app->getDb();
        Db::delete(Table::RELATIONS, [
            'fieldId' => $this->id,
            'sourceId' => $element->id,
        ], [], $db);

        if ($targetIds === []) {
            return;
        }

        $rows = [];
        foreach (array_values(array_unique($targetIds)) as $index => $targetId) {
            $rows[] = [$this->id, $element->id, null, $targetId, $index + 1];
        }
        Db::batchInsert(Table::RELATIONS, ['fieldId', 'sourceId', 'sourceSiteId', 'targetId', 'sortOrder'], $rows, $db);
    }
}
