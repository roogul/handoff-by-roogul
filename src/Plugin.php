<?php

declare(strict_types=1);

namespace roogul\handoff;

use Craft;
use craft\base\Element;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\controllers\AppController;
use craft\elements\Entry;
use craft\events\ConfigEvent;
use craft\events\PluginEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\ElementHelper;
use craft\helpers\Queue as QueueHelper;
use craft\helpers\UrlHelper;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Gc;
use craft\services\Plugins;
use craft\services\UserPermissions;
use craft\web\Controller as WebController;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\Response;
use craft\web\View;
use roogul\handoff\elements\Order;
use roogul\handoff\fields\DigitalProductField;
use roogul\handoff\jobs\ResyncTaxBehaviorJob;
use roogul\handoff\domain\StorefrontRoutes;
use roogul\handoff\models\Settings;
use roogul\handoff\records\ConsentVersionRecord;
use roogul\handoff\services\Ads;
use roogul\handoff\services\Cart;
use roogul\handoff\services\Checkout;
use roogul\handoff\services\Crm;
use roogul\handoff\services\Discounts;
use roogul\handoff\services\Downloads;
use roogul\handoff\services\Health;
use roogul\handoff\services\Mailer;
use roogul\handoff\services\Orders;
use roogul\handoff\services\PdfWatermark;
use roogul\handoff\services\Products;
use roogul\handoff\services\Webhooks;
use roogul\handoff\variables\HandoffVariable;
use yii\base\ActionEvent;
use yii\base\Application;
use yii\base\Controller;
use yii\base\Event;
use yii\web\ForbiddenHttpException;

/**
 * @property Products $products
 * @property Checkout $checkout
 * @property Cart $cart
 * @property Orders $orders
 * @property Downloads $downloads
 * @property Webhooks $webhooks
 * @property Mailer $mailer
 * @property Health $health
 * @property Crm $crm
 * @property Ads $ads
 * @property Discounts $discounts
 * @property PdfWatermark $pdfWatermark
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public string $schemaVersion = '1.10.2';

    /** Cache key held while a ResyncTaxBehaviorJob is waiting, so pushes don't pile up. */
    public const TAX_RESYNC_PENDING_KEY = 'handoff-by-roogul:tax-resync-pending';

    private bool $taxResyncScheduled = false;
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    public static function config(): array
    {
        return [
            'components' => [
                'products' => Products::class,
                'checkout' => Checkout::class,
                'cart' => Cart::class,
                'orders' => Orders::class,
                'downloads' => Downloads::class,
                'webhooks' => Webhooks::class,
                'mailer' => Mailer::class,
                'health' => Health::class,
                'crm' => Crm::class,
                'ads' => Ads::class,
                'discounts' => Discounts::class,
                'pdfWatermark' => PdfWatermark::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = DigitalProductField::class;
        });
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = Order::class;
        });
        // Stripe Prices carry their tax behaviour, so a change needs new Prices for every product.
        // Project config fires this for CP saves and for deploys (`craft up`, project-config/apply),
        // which never call afterSaveSettings(). Craft reports changes at the settings level, so the
        // handler listens there and compares the one key. The first save of the plugin's settings
        // is an add rather than an update; until then the plugin ran on the model defaults.
        $taxChanged = function(ConfigEvent $event) {
            $old = is_array($event->oldValue) ? ($event->oldValue['taxBehavior'] ?? null) : null;
            $old = is_string($old) && $old !== '' ? $old : (new Settings())->taxBehavior;
            $new = is_array($event->newValue) ? ($event->newValue['taxBehavior'] ?? null) : null;
            if (!is_string($new) || $new === '' || $new === $old) {
                return;
            }
            // A config/handoff-by-roogul.php (or `pluginConfigs`) override wins over project
            // config, so this value isn't the one in use. See README: run
            // `php craft handoff-by-roogul/sync` instead.
            if (
                isset(Craft::$app->getPlugins()->pluginConfigs[$this->handle]['settings']['taxBehavior'])
                || array_key_exists('taxBehavior', Craft::$app->getConfig()->getConfigFromFile($this->handle))
            ) {
                return;
            }
            $this->scheduleTaxResync();
        };
        $settingsPath = 'plugins.' . $this->handle . '.settings';
        Craft::$app->getProjectConfig()->onAdd($settingsPath, $taxChanged);
        Craft::$app->getProjectConfig()->onUpdate($settingsPath, $taxChanged);
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => 'Handoff by ROOGUL',
                'permissions' => [
                    'handoff-by-roogul:viewOrders' => ['label' => Craft::t('handoff-by-roogul', 'View orders')],
                    'handoff-by-roogul:manageOrders' => ['label' => Craft::t('handoff-by-roogul', 'Manage orders')],
                    'handoff-by-roogul:manageSettings' => ['label' => Craft::t('handoff-by-roogul', 'Manage settings')],
                ],
            ];
        });
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['handoff-by-roogul'] = 'handoff-by-roogul/orders/index';
            $event->rules['handoff-by-roogul/orders'] = 'handoff-by-roogul/orders/index';
            $event->rules['handoff-by-roogul/orders/<orderId:\d+>'] = 'handoff-by-roogul/orders/edit';
            $event->rules['handoff-by-roogul/discounts'] = 'handoff-by-roogul/discounts/index';
            $event->rules['handoff-by-roogul/discounts/new'] = 'handoff-by-roogul/discounts/edit';
            $event->rules['handoff-by-roogul/discounts/<discountId:\d+>'] = 'handoff-by-roogul/discounts/edit';
            $event->rules['handoff-by-roogul/settings'] = 'handoff-by-roogul/settings/edit';
            $event->rules['handoff-by-roogul/settings/<tab:[a-z]+>'] = 'handoff-by-roogul/settings/edit';
        });
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_SITE_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $prefix = $this->storefrontPrefix();
            $event->rules[$prefix . '/thanks'] = 'handoff-by-roogul/orders/thanks';
            $event->rules[$prefix . '/offer'] = 'handoff-by-roogul/offer/index';
            $event->rules[$prefix . '/cart'] = 'handoff-by-roogul/cart/index';
            $event->rules[$prefix . '/resend'] = 'handoff-by-roogul/orders/resend-form';
            $event->rules[$prefix . '/thanks/download/<gate:[A-Za-z0-9_-]+>/<grantId:\d+>'] = 'handoff-by-roogul/downloads/thanks';
            $event->rules[$prefix . '/orders/<token:[A-Za-z0-9_-]+>'] = 'handoff-by-roogul/orders/view';
            $event->rules[$prefix . '/orders/<token:[A-Za-z0-9_-]+>/download/<grantId:\d+>'] = 'handoff-by-roogul/downloads/order';
            $event->rules[$prefix . '/download/<token:[A-Za-z0-9_-]+>'] = 'handoff-by-roogul/downloads/token';
            $event->rules['handoff-by-roogul/webhook'] = 'handoff-by-roogul/webhook/handle';

            // Stop Craft's direct template routing from serving site override templates under
            // templates/handoff/ directly (which would render empty without controller data).
            $blocked = $prefix !== StorefrontRoutes::DEFAULT_PREFIX
                ? ['thanks', 'offer', 'cart', 'resend', 'order', 'download-denied']
                : ['order', 'download-denied'];
            foreach ($blocked as $page) {
                $event->rules[StorefrontRoutes::DEFAULT_PREFIX . '/' . $page] = 'handoff-by-roogul/orders/not-found';
            }
        });
        // Craft's element index, selector, search, render-elements, relational-field and condition
        // endpoints accept any element type and only require control panel access. Refuse any
        // request that names the Order type from users who lack the order permissions.
        // OrderQuery backs this up for nested configs (see Order::hiddenFromCurrentRequest()).
        Event::on(WebController::class, Controller::EVENT_BEFORE_ACTION, function(ActionEvent $event) {
            $request = Craft::$app->getRequest();
            if ($request->getIsConsoleRequest() || Craft::$app->getUser()->getIsGuest()) {
                return;
            }
            $elements = $event->action->controller instanceof AppController ? $request->getBodyParam('elements') : null;
            if (Order::isRequestedType($request->getParam('elementType'), $elements) && !Order::currentUserCanView()) {
                throw new ForbiddenHttpException('User is not permitted to view orders.');
            }
        });
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->webhooks->prune();
            // Catches a tax change the handler above missed: made while the plugin was disabled,
            // or whose re-sync couldn't be queued.
            $this->queueTaxResyncIfNeeded();
        });
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('handoff', HandoffVariable::class);
        });
        Event::on(Entry::class, Element::EVENT_AFTER_SAVE, function(Event $event) {
            /** @var Entry $entry */
            $entry = $event->sender;
            if (
                !$entry instanceof Entry
                || $this->products->suppressSync
                || ElementHelper::isDraftOrRevision($entry)
                || $entry->resaving
                || $entry->propagating
            ) {
                return;
            }
            $field = $this->products->productField($entry);
            if ($field === null) {
                return;
            }
            $this->products->queueSync($entry, $field);
        });
        Event::on(Entry::class, Element::EVENT_AFTER_DELETE, function(Event $event) {
            $entry = $event->sender;
            if (!$entry instanceof Entry || ElementHelper::isDraftOrRevision($entry)) {
                return;
            }
            $field = $this->products->productField($entry);
            if ($field !== null) {
                $this->products->queueArchive($entry, $field);
            }
        });
        Event::on(Plugins::class, Plugins::EVENT_AFTER_INSTALL_PLUGIN, function(PluginEvent $event) {
            if ($event->plugin === $this) {
                $this->flagSetupRedirect();
            }
        });
        Event::on(Plugins::class, Plugins::EVENT_AFTER_ENABLE_PLUGIN, function(PluginEvent $event) {
            if ($event->plugin === $this) {
                $this->flagSetupRedirect();
                // A disabled plugin has no handlers, so a tax change made meanwhile went unnoticed.
                $this->scheduleTaxResync();
            }
        });
        // Once per project-config version, after the request: catches a tax change that no
        // handler above saw, such as one deployed while the plugin was disabled and then enabled
        // through project config (which fires no enable event), or a re-sync that couldn't be
        // queued. One cache read per request; the check itself runs only when the version moves.
        Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() {
            try {
                // A change this request made is already being queued.
                if ($this->taxResyncScheduled || !Craft::$app->getIsInstalled() || Craft::$app->getUpdates()->getIsUpdatePending()) {
                    return;
                }
                $cache = Craft::$app->getCache();
                $key = 'handoff-by-roogul:tax-check:' . Craft::$app->getInfo()->configVersion;
                // Read first: on DbCache, add() of an existing key is a failing INSERT and a
                // logged warning, which would happen on every request.
                if ($cache->get($key) === false && $cache->add($key, true, 30 * 86400)) {
                    $this->queueTaxResyncIfNeeded();
                }
            } catch (\Throwable $e) {
                Craft::warning('Could not check products for an outdated tax behaviour: ' . $e->getMessage(), __METHOD__);
            }
        });

        Craft::$app->onInit(function() {
            $this->handleSetupSignals();
        });
    }

    /**
     * Queues ResyncTaxBehaviorJob once this request has finished, at most once per request.
     *
     * Not straight away: a project-config change is only written to the database when the
     * request ends (ProjectConfig::flush() runs first, at the start of EVENT_AFTER_REQUEST). A
     * worker that picked the job up sooner would load the old tax behaviour, re-sync nothing and
     * leave the products on their old Prices. The job reads the stored setting when it runs.
     */
    public function scheduleTaxResync(): void
    {
        if ($this->taxResyncScheduled) {
            return;
        }
        $this->taxResyncScheduled = true;
        Craft::$app->on(Application::EVENT_AFTER_REQUEST, function() {
            try {
                $this->pushTaxResync();
            } catch (\Throwable $e) {
                Craft::error('Could not queue a product re-sync after a tax behaviour change: ' . $e->getMessage() . ' Run `php craft handoff-by-roogul/sync`.', __METHOD__);
            }
        });
    }

    /** Queues ResyncTaxBehaviorJob if any synced product has Prices with another tax behaviour. */
    public function queueTaxResyncIfNeeded(): void
    {
        try {
            $current = $this->products->currentTaxBehavior();
            // A re-sync to this value has queued its product syncs, which haven't all run yet.
            if (Craft::$app->getCache()->get(Products::taxResyncBatchKey($current)) !== false) {
                return;
            }
            if ($this->products->hasStaleTaxBehavior($current)) {
                $this->pushTaxResync();
            }
        } catch (\Throwable $e) {
            Craft::error('Could not check products for an outdated tax behaviour: ' . $e->getMessage(), __METHOD__);
        }
    }

    /**
     * Pushes ResyncTaxBehaviorJob unless one is already waiting. The waiting job reads the
     * stored setting when it starts, so it covers any change made before then.
     *
     * The marker holds the job's ID and is trusted only while the queue still has that job
     * waiting: a job that was released, or run by a worker that doesn't share this cache,
     * mustn't block the next change.
     */
    private function pushTaxResync(): void
    {
        $cache = Craft::$app->getCache();
        // 'pushing' can't be checked against the queue, so it only covers the moment it takes to
        // push. A job ID can be, so it's kept for as long as the queue might leave the job
        // waiting (a stopped worker, a long backlog): an expired marker would let every later
        // check push another job, and each would re-queue every stale product.
        if (!$cache->add(self::TAX_RESYNC_PENDING_KEY, 'pushing', 300)) {
            $marker = $cache->get(self::TAX_RESYNC_PENDING_KEY);
            if ($marker === 'pushing' || (is_string($marker) && $this->queueJobIsWaiting($marker))) {
                Craft::info('A tax-behaviour re-sync is already waiting in the queue.', __METHOD__);
                return;
            }
        }
        try {
            $id = QueueHelper::push(new ResyncTaxBehaviorJob());
            if ($id !== null && $id !== '') {
                $cache->set(self::TAX_RESYNC_PENDING_KEY, (string)$id, 30 * 86400);
            } else {
                // Nothing to check later (a driver that returns no ID), so don't block the next
                // change. Duplicates are cheap: product syncs skip products that have caught up.
                $cache->delete(self::TAX_RESYNC_PENDING_KEY);
            }
        } catch (\Throwable $e) {
            $cache->delete(self::TAX_RESYNC_PENDING_KEY);
            throw $e;
        }
    }

    private function queueJobIsWaiting(string $id): bool
    {
        try {
            return Craft::$app->getQueue()->status($id) === \yii\queue\Queue::STATUS_WAITING;
        } catch (\Throwable) {
            // The queue can't say (for example a driver without status lookups): push again.
            // Duplicates are cheap, since each product sync skips products that have caught up.
            return false;
        }
    }

    /** The URL prefix for storefront pages, for example "handoff" or "shop". */
    public function storefrontPrefix(): string
    {
        $prefix = StorefrontRoutes::normalise((string)$this->getSettings()->storefrontRoutePrefix);

        return $prefix !== '' ? $prefix : StorefrontRoutes::DEFAULT_PREFIX;
    }

    /**
     * Absolute URL for a storefront page. $path is relative to the prefix, for example 'cart'
     * or 'orders/abc123'. An empty path returns the prefix itself.
     *
     * @param array<string, scalar> $query
     */
    public function storefrontUrl(string $path = '', array $query = []): string
    {
        $path = ltrim($path, '/');
        $full = $path === '' ? $this->storefrontPrefix() : $this->storefrontPrefix() . '/' . $path;

        return UrlHelper::siteUrl($full, $query !== [] ? $query : null);
    }

    /** @param array<string, mixed> $variables */
    public function renderStorefront(string $preferred, string $fallback, array $variables, int $status = 200): Response
    {
        $variables = $this->withStorefrontChrome($variables);
        $view = Craft::$app->getView();
        $previous = $view->getTemplateMode();
        try {
            $view->setTemplateMode(View::TEMPLATE_MODE_SITE);
            if ($preferred !== '' && $view->doesTemplateExist($preferred)) {
                $html = $view->renderTemplate($preferred, $variables);
            } else {
                $view->setTemplateMode(View::TEMPLATE_MODE_CP);
                $html = $view->renderTemplate($fallback, $variables);
            }
        } finally {
            $view->setTemplateMode($previous);
        }

        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->statusCode = $status;
        $response->content = $html;
        $response->getHeaders()
            ->set('Cache-Control', 'private, no-store')
            ->set('Pragma', 'no-cache')
            ->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->controller->redirect(UrlHelper::cpUrl('handoff-by-roogul/settings/setup'));
    }

    /** @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function withStorefrontChrome(array $variables): array
    {
        $settings = $this->getSettings();
        $published = Craft::$app->getAssetManager()->publish($this->getBasePath() . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'storefront');
        $siteName = (string)($variables['siteName'] ?? Craft::$app->getSites()->getCurrentSite()->name);
        $support = $settings->emailFromAddress ?: null;

        $variables['storefrontAssetBase'] = $published[1] ?? null;
        $variables['siteName'] = $siteName;
        $variables['supportEmail'] = $variables['supportEmail'] ?? $support;
        $variables['emailFromAddress'] = $variables['emailFromAddress'] ?? $support;
        $variables['storeLine'] = $variables['storeLine'] ?? trim($siteName . ($support ? ' · ' . $support : ''));

        return $variables;
    }

    private function flagSetupRedirect(): void
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest()) {
            return;
        }
        Craft::$app->getSession()->set('handoff-by-roogul:redirect-setup', true);
        Craft::$app->getSession()->remove('handoff-by-roogul:setup-notice-shown');
    }

    private function handleSetupSignals(): void
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || !$request->getIsCpRequest()) {
            return;
        }

        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null || !$user->can('handoff-by-roogul:manageSettings')) {
            return;
        }

        $session = Craft::$app->getSession();
        if ($session->get('handoff-by-roogul:redirect-setup')) {
            $session->remove('handoff-by-roogul:redirect-setup');
            $path = trim($request->getPathInfo(), '/');
            if ($path !== 'handoff-by-roogul/settings/setup') {
                Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('handoff-by-roogul/settings/setup'));
                Craft::$app->end();
            }
        }

        if ($session->get('handoff-by-roogul:setup-notice-shown')) {
            return;
        }

        $path = trim($request->getPathInfo(), '/');
        if (str_starts_with($path, 'handoff-by-roogul/settings')) {
            $session->set('handoff-by-roogul:setup-notice-shown', true);
            return;
        }

        if ($this->health->isSetupComplete()) {
            $session->set('handoff-by-roogul:setup-notice-shown', true);
            return;
        }

        $session->set('handoff-by-roogul:setup-notice-shown', true);
        $session->setNotice(Craft::t(
            'handoff-by-roogul',
            'Handoff by ROOGUL still needs setup. {link}',
            [
                'link' => '<a class="go" href="' . UrlHelper::cpUrl('handoff-by-roogul/settings/setup') . '">' .
                    Craft::t('handoff-by-roogul', 'Open the Setup checklist') . '</a>',
            ]
        ));
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    public function beforeSaveSettings(): bool
    {
        $settings = $this->getSettings();
        $latest = ConsentVersionRecord::find()->orderBy(['version' => SORT_DESC])->one();
        $previous = $latest ? (string)$latest->text : '';
        if ($previous !== $settings->consentText) {
            $version = ($latest ? (int)$latest->version : 0) + 1;
            $record = new ConsentVersionRecord();
            $record->version = $version;
            $record->text = $settings->consentText;
            $record->save(false);
            $settings->consentTextVersion = $version;
        }

        return parent::beforeSaveSettings();
    }

    public function getCpNavItem(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return null;
        }
        $view = $user->can('handoff-by-roogul:viewOrders') || $user->can('handoff-by-roogul:manageOrders');
        $settings = $user->can('handoff-by-roogul:manageSettings');
        if (!$view && !$settings) {
            return null;
        }

        $item = parent::getCpNavItem();
        if ($item === null) {
            return null;
        }

        $item['label'] = Craft::t('handoff-by-roogul', 'Handoff');
        $item['url'] = $view ? 'handoff-by-roogul/orders' : 'handoff-by-roogul/settings';
        $item['subnav'] = [];
        if ($view) {
            $item['subnav']['orders'] = [
                'label' => Craft::t('handoff-by-roogul', 'Orders'),
                'url' => 'handoff-by-roogul/orders',
            ];
        }
        if ($settings) {
            $item['subnav']['discounts'] = [
                'label' => Craft::t('handoff-by-roogul', 'Discounts'),
                'url' => 'handoff-by-roogul/discounts',
            ];
            $item['subnav']['settings'] = [
                'label' => Craft::t('handoff-by-roogul', 'Settings'),
                'url' => 'handoff-by-roogul/settings',
            ];
        }

        return $item;
    }
}
