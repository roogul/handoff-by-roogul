<?php

declare(strict_types=1);

namespace roogul\handoff\controllers;

use craft\web\Controller;
use roogul\handoff\errors\WebhookBusyException;
use roogul\handoff\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\Response;

class WebhookController extends Controller
{
    public $enableCsrfValidation = false;
    protected array|bool|int $allowAnonymous = ['handle'];

    public function actionHandle(): Response
    {
        $this->requirePostRequest();
        $payload = $this->request->getRawBody();
        $signature = $this->request->getHeaders()->get('Stripe-Signature');
        try {
            Plugin::getInstance()->webhooks->handle($payload, is_string($signature) ? $signature : null);
        } catch (BadRequestHttpException $e) {
            $this->response->setStatusCode(400);
            return $this->asJson(['received' => false]);
        } catch (WebhookBusyException $e) {
            // Another request is processing this event. Any non-2xx makes Stripe deliver it again later.
            $this->response->setStatusCode(409);
            return $this->asJson(['received' => false]);
        } catch (\Throwable $e) {
            $this->response->setStatusCode(500);
            return $this->asJson(['received' => false]);
        }

        return $this->asJson(['received' => true]);
    }
}
