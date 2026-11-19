<?php

declare(strict_types=1);

namespace roogul\handoff\web\assets\storefront;

use craft\web\AssetBundle;

class StorefrontAsset extends AssetBundle
{
    public function init(): void
    {
        $this->sourcePath = __DIR__;
        $this->css = ['storefront.css'];
        parent::init();
    }
}
