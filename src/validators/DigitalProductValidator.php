<?php

declare(strict_types=1);

namespace roogul\handoff\validators;

use Craft;
use craft\elements\Asset;
use roogul\handoff\domain\Money;
use roogul\handoff\domain\ProductKind;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\Plugin;
use yii\validators\Validator;

class DigitalProductValidator extends Validator
{
    public function validateAttribute($model, $attribute): void
    {
        $handle = str_starts_with($attribute, 'field:') ? substr($attribute, 6) : $attribute;
        $value = $model->getFieldValue($handle);
        if (!$value instanceof DigitalProduct || $value->isEmpty()) {
            return;
        }

        if ($value->priceInvalid) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Enter a price like 12.00.'));
            return;
        }
        if ($value->offerPriceInvalid) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Enter an offer price like 9.00.'));
            return;
        }
        if ($value->salePriceInvalid) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Enter a sale price like 9.00.'));
            return;
        }

        if ($value->price === null) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Set a price.'));
        } elseif ($value->price < 1) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Price must be greater than zero. Free products are not part of this version.'));
        } else {
            $currency = strtoupper($value->currency ?: Plugin::getInstance()->getSettings()->currency);
            $max = Money::maxAmount($currency);
            if ($value->price > $max) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Prices can be up to {max}.', [
                    'max' => Money::format($max, $currency),
                ]));
            }
        }

        if ($value->offerPrice !== null) {
            if ($value->offerPrice < 1) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Offer price must be greater than zero.'));
            } elseif ($value->price !== null && $value->offerPrice >= $value->price) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Offer price must be lower than the catalogue price.'));
            }
        }

        if ($value->saleEnabled || $value->salePrice !== null || $value->saleStartsAt || $value->saleEndsAt) {
            if ($value->salePrice === null || $value->salePrice < 1) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Set a sale price greater than zero when configuring a sale.'));
            } elseif ($value->price !== null && $value->salePrice >= $value->price) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Sale price must be lower than the catalogue price.'));
            }
            $start = $value->saleStartDate();
            $end = $value->saleEndDate();
            if ($start && $end && $end <= $start) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Sale end must be after the sale start.'));
            }
        }

        $sourceId = isset($model->id) ? (int)$model->id : 0;
        foreach ($value->upsellEntryIds as $upsellId) {
            if ($sourceId > 0 && $upsellId === $sourceId) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'A product cannot upsell itself.'));
                break;
            }
        }

        if (ProductKind::requiresFiles($value->kind)) {
            $this->validateFiles($model, $attribute, $value);
        }

        if ($value->downloadLimit !== null && $value->downloadLimit < 1) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Download limit must be at least 1.'));
        }
        if ($value->downloadExpiryDays !== null && $value->downloadExpiryDays < 1) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Download expiry must be at least 1 day.'));
        }
        if ($value->taxCode === '') {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'A Stripe tax code is required.'));
        }
    }

    /**
     * Download products only. Sessions have no files and do not need a private volume.
     */
    private function validateFiles(object $model, string $attribute, DigitalProduct $value): void
    {
        if ($value->fileIds === []) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Choose at least one file.'));
        }

        $settings = Plugin::getInstance()->getSettings();
        $volume = $settings->getPrivateVolume();
        if ($volume === null) {
            $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Choose a private volume in Shop settings before selling files.'));
            return;
        }

        if ($value->fileIds !== []) {
            $assets = Asset::find()->id($value->fileIds)->status(null)->all();
            if (count($assets) !== count($value->fileIds)) {
                $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'One of the selected files could not be found.'));
            }
            foreach ($assets as $asset) {
                if ((int)$asset->getVolumeId() !== (int)$volume->id) {
                    $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Files must live on the private volume “{name}”.', ['name' => $volume->name]));
                    break;
                }
                $fs = $asset->getVolume()->getFs();
                if (isset($fs->hasUrls) && $fs->hasUrls) {
                    $this->addError($model, $attribute, Craft::t('handoff-by-roogul', 'Files must live on a volume with no public URLs.'));
                    break;
                }
            }
        }
    }
}
