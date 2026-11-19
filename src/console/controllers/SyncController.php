<?php

declare(strict_types=1);

namespace roogul\handoff\console\controllers;

use craft\console\Controller;
use roogul\handoff\Plugin;
use yii\console\ExitCode;

class SyncController extends Controller
{
    public $defaultAction = 'index';

    public function actionIndex(): int
    {
        $count = Plugin::getInstance()->products->syncAll(function(string $message): void {
            $this->stdout($message . PHP_EOL);
        });
        $this->stdout("Finished. Touched {$count} product entr" . ($count === 1 ? 'y.' : 'ies.') . PHP_EOL);

        return ExitCode::OK;
    }
}
