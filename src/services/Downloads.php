<?php

declare(strict_types=1);

namespace roogul\handoff\services;

use Craft;
use craft\base\Component;
use craft\base\FsInterface;
use craft\elements\Asset;
use craft\helpers\Db;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use roogul\handoff\domain\DownloadPolicy;
use roogul\handoff\domain\Entitlement;
use roogul\handoff\domain\Secret;
use roogul\handoff\domain\ThanksGate;
use roogul\handoff\domain\Token;
use roogul\handoff\domain\WatermarkText;
use roogul\handoff\elements\Order;
use roogul\handoff\errors\DownloadDeniedException;
use roogul\handoff\models\DigitalProduct;
use roogul\handoff\Plugin;
use roogul\handoff\records\DownloadRecord;
use roogul\handoff\records\OrderLineRecord;
use yii\db\Expression;
use yii\db\Query;
use yii\web\Response;

class Downloads extends Component
{
    private DownloadPolicy $policy;

    public function init(): void
    {
        parent::init();
        $this->policy = new DownloadPolicy();
    }

    /** @param list<int> $fileIds */
    public function createGrants(Order $order, DigitalProduct $product, array $fileIds): void
    {
        $line = OrderLineRecord::findOne(['orderId' => $order->id]);
        if ($line === null) {
            return;
        }
        $this->createGrantsForLine($line, $product, $fileIds);
    }

    /** @param list<int> $fileIds */
    public function createGrantsForLine(OrderLineRecord $line, DigitalProduct $product, array $fileIds): void
    {
        $settings = Plugin::getInstance()->getSettings();
        $limit = $product->downloadLimit ?? $settings->defaultDownloadLimit;
        $days = $product->downloadExpiryDays ?? $settings->defaultDownloadExpiryDays;
        $expires = (new DateTimeImmutable('now'))->add(new DateInterval('P' . max(1, $days) . 'D'));

        foreach ($fileIds as $assetId) {
            $grant = new DownloadRecord();
            $grant->orderLineId = (int)$line->id;
            $grant->assetId = $assetId;
            $grant->tokenHash = Token::hash(Token::generate());
            $grant->downloadCount = 0;
            $grant->downloadLimit = max(1, $limit);
            $grant->expiresAt = DateTime::createFromInterface($expires);
            $grant->save(false);
        }
    }

    public function revokeOrder(int $orderId): void
    {
        $lineIds = $this->lineIds($orderId);
        if ($lineIds === []) {
            return;
        }
        DownloadRecord::updateAll(
            ['revokedAt' => Db::prepareDateForDb(new DateTime())],
            ['and', ['orderLineId' => $lineIds], ['revokedAt' => null]],
        );
    }

    public function resetCounts(int $orderId): void
    {
        $lineIds = $this->lineIds($orderId);
        if ($lineIds === []) {
            return;
        }
        DownloadRecord::updateAll(['downloadCount' => 0], ['orderLineId' => $lineIds]);
    }

    /**
     * Issues (or recovers) order and file download links for email delivery.
     * When $rotate is false, existing sealed tokens are reused so public resend
     * cannot invalidate a buyer's active links. Legacy rows without ciphers fall
     * back to a one-time rotation.
     *
     * @return array{accessToken: string, orderUrl: string, files: list<array{grantId: int, token: string, filename: string, url: string, expiresAt: string, limit: int}>}
     */
    public function issueLinks(Order $order, bool $resetExpiry, bool $rotate = true): array
    {
        if (!$rotate) {
            $recovered = $this->recoverLinks($order, $resetExpiry);
            if ($recovered !== null) {
                return $recovered;
            }
        }

        // All tokens rotate together or not at all, so a failure never leaves a mix of old and
        // new links (SendOrderEmailJob retries a failed rotation from scratch).
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $links = $this->rotateLinks($order, $resetExpiry);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $links;
    }

    /**
     * @return array{accessToken: string, orderUrl: string, files: list<array<string, mixed>>}
     */
    private function rotateLinks(Order $order, bool $resetExpiry): array
    {
        $accessToken = Token::generate();
        $previousHash = $order->accessTokenHash;
        $previousCipher = $order->accessTokenCipher;
        $order->accessTokenHash = Token::hash($accessToken);
        $order->accessTokenCipher = Secret::seal($accessToken);
        try {
            // Tokens aren't searchable, so skip the search index: re-indexing inside this
            // transaction would hold searchindex locks that concurrent rotations deadlock on.
            Craft::$app->getElements()->saveElement($order, false, true, false);
        } catch (\Throwable $e) {
            // Keep the in-memory order in step with the rolled-back row.
            $order->accessTokenHash = $previousHash;
            $order->accessTokenCipher = $previousCipher;
            throw $e;
        }

        $files = [];
        foreach ($this->grantsForOrder((int)$order->id) as $grant) {
            $token = Token::generate();
            $update = [
                'tokenHash' => Token::hash($token),
                'tokenCipher' => Secret::seal($token),
            ];
            if ($resetExpiry) {
                $update['expiresAt'] = Db::prepareDateForDb($this->extendedExpiry($grant));
            }
            DownloadRecord::updateAll($update, ['id' => $grant['id']]);
            $asset = $grant['assetId'] ? Asset::find()->id((int)$grant['assetId'])->status(null)->one() : null;
            $files[] = [
                'grantId' => (int)$grant['id'],
                'token' => $token,
                'filename' => $asset?->getFilename() ?: 'Download',
                'url' => Plugin::getInstance()->storefrontUrl('download/' . $token),
                'expiresAt' => (string)($update['expiresAt'] ?? $grant['expiresAt']),
                'limit' => (int)$grant['downloadLimit'],
            ];
        }

        return [
            'accessToken' => $accessToken,
            'orderUrl' => Plugin::getInstance()->storefrontUrl('orders/' . $accessToken),
            'files' => $files,
        ];
    }

    public function responseForToken(string $token): Response
    {
        $grant = $this->grantByHash(Token::hash($token));
        if ($grant === null) {
            throw new DownloadDeniedException('unknown', 404);
        }

        return $this->sendGrant($grant);
    }

    public function responseForOrderToken(string $token, int $grantId): Response
    {
        $order = Plugin::getInstance()->orders->findByAccessToken($token);
        if ($order === null) {
            throw new DownloadDeniedException('unknown', 404);
        }
        $grant = $this->grantForOrder((int)$order->id, $grantId);
        if ($grant === null) {
            throw new DownloadDeniedException('unknown', 404);
        }

        return $this->sendGrant($grant);
    }

    public function responseForThanksGate(string $gate, int $grantId): Response
    {
        $orderId = ThanksGate::orderId($gate);
        if ($orderId === null) {
            throw new DownloadDeniedException('unknown', 404);
        }
        $order = Order::find()->id($orderId)->status(null)->one();
        if (!$order instanceof Order) {
            throw new DownloadDeniedException('unknown', 404);
        }
        $grant = $this->grantForOrder((int)$order->id, $grantId);
        if ($grant === null) {
            throw new DownloadDeniedException('unknown', 404);
        }

        return $this->sendGrant($grant);
    }

    /**
     * @return array{accessToken: string, orderUrl: string, files: list<array{grantId: int, token: string, filename: string, url: string, expiresAt: string, limit: int}>}|null
     */
    private function recoverLinks(Order $order, bool $resetExpiry): ?array
    {
        $accessToken = Secret::open($order->accessTokenCipher);
        if ($accessToken === null || !Token::matches((string)$order->accessTokenHash, $accessToken)) {
            return null;
        }

        $files = [];
        foreach ($this->grantsForOrder((int)$order->id) as $grant) {
            $token = Secret::open(isset($grant['tokenCipher']) ? (string)$grant['tokenCipher'] : null);
            if ($token === null || !Token::matches((string)$grant['tokenHash'], $token)) {
                return null;
            }
            $expiresAt = (string)$grant['expiresAt'];
            if ($resetExpiry) {
                $expiresAt = (string)Db::prepareDateForDb($this->extendedExpiry($grant));
                DownloadRecord::updateAll(['expiresAt' => $expiresAt], ['id' => $grant['id']]);
            }
            $asset = $grant['assetId'] ? Asset::find()->id((int)$grant['assetId'])->status(null)->one() : null;
            $files[] = [
                'grantId' => (int)$grant['id'],
                'token' => $token,
                'filename' => $asset?->getFilename() ?: 'Download',
                'url' => Plugin::getInstance()->storefrontUrl('download/' . $token),
                'expiresAt' => $expiresAt,
                'limit' => (int)$grant['downloadLimit'],
            ];
        }

        return [
            'accessToken' => $accessToken,
            'orderUrl' => Plugin::getInstance()->storefrontUrl('orders/' . $accessToken),
            'files' => $files,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function grantsForOrder(int $orderId): array
    {
        $lineIds = $this->lineIds($orderId);
        if ($lineIds === []) {
            return [];
        }

        return (new Query())
            ->from('{{%shop_downloads}}')
            ->where(['orderLineId' => $lineIds])
            ->orderBy(['id' => SORT_ASC])
            ->all();
    }

    /** @param array<string, mixed> $grant */
    private function sendGrant(array $grant): Response
    {
        $order = $this->orderForGrant($grant);
        $now = new DateTimeImmutable('now');
        $decision = $this->policy->decide(new Entitlement(
            revoked: $grant['revokedAt'] !== null,
            expiresAt: $this->immutable($grant['expiresAt'] ?? null),
            downloadCount: (int)$grant['downloadCount'],
            downloadLimit: (int)$grant['downloadLimit'],
            orderStatus: (string)($order->orderStatus ?? ''),
        ), $now);

        if (!$decision->allowed) {
            throw new DownloadDeniedException((string)$decision->reason, 403);
        }

        // HEAD requests (link checkers, mail scanners, download managers probing the size)
        // get the headers without using up a download.
        if (Craft::$app->getRequest()->getIsHead()) {
            return $this->headResponse($grant);
        }

        $updated = Craft::$app->getDb()->createCommand()->update('{{%shop_downloads}}', [
            'downloadCount' => new Expression('[[downloadCount]] + 1'),
            'lastDownloadedAt' => Db::prepareDateForDb(new DateTime()),
            'lastIp' => $this->ipHash(),
        ], [
            'and',
            ['id' => $grant['id']],
            ['revokedAt' => null],
            ['<', 'downloadCount', new Expression('[[downloadLimit]]')],
            ['or', ['expiresAt' => null], ['>', 'expiresAt', Db::prepareDateForDb(new DateTime())]],
        ])->execute();

        if ($updated !== 1) {
            throw new DownloadDeniedException('limit', 403);
        }

        $asset = !empty($grant['assetId'])
            ? Asset::find()->id((int)$grant['assetId'])->status(null)->one()
            : null;
        if (!$asset instanceof Asset) {
            $this->refundAttempt((int)$grant['id']);
            throw new DownloadDeniedException('missing', 404);
        }

        try {
            $watermarked = $this->tryWatermarkedPdf($asset, $grant, $order);
            if ($watermarked !== null) {
                return $watermarked;
            }
            return $this->streamAsset($asset);
        } catch (DownloadDeniedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Craft::error('Download stream failed: ' . $e->getMessage(), __METHOD__);
            $this->refundAttempt((int)$grant['id']);
            throw new DownloadDeniedException('missing', 404);
        }
    }

    /** @param array<string, mixed> $grant */
    private function isFirstFileGrant(array $grant): bool
    {
        $lineId = (int)($grant['orderLineId'] ?? 0);
        $grantId = (int)($grant['id'] ?? 0);
        if ($lineId === 0 || $grantId === 0) {
            return true;
        }

        $rows = (new Query())
            ->select(['id', 'assetId'])
            ->from('{{%shop_downloads}}')
            ->where(['orderLineId' => $lineId])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        $assetIds = array_map(static fn(array $row): int => (int)$row['assetId'], $rows);
        $assets = $assetIds === []
            ? []
            : Asset::find()->id($assetIds)->status(null)->indexBy('id')->all();

        foreach ($rows as $row) {
            $file = $assets[(int)$row['assetId']] ?? null;
            if ($file instanceof Asset && strtolower((string)$file->extension) === 'pdf') {
                return (int)$row['id'] === $grantId;
            }
        }

        return true;
    }

    private function refundAttempt(int $grantId): void
    {
        Craft::$app->getDb()->createCommand()->update('{{%shop_downloads}}', [
            'downloadCount' => new Expression('GREATEST([[downloadCount]] - 1, 0)'),
        ], ['id' => $grantId])->execute();
    }

    /** @param array<string, mixed> $grant */
    private function tryWatermarkedPdf(Asset $asset, array $grant, ?Order $order): ?Response
    {
        if ($order === null || strtolower((string)$asset->extension) !== 'pdf') {
            return null;
        }

        // A product can ship several files. Only its first PDF is stamped; later PDFs are served
        // as stored. Grants are created in the product's file order.
        if (!$this->isFirstFileGrant($grant)) {
            return null;
        }

        $settings = Plugin::getInstance()->getSettings();
        $productMode = WatermarkText::MODE_INHERIT;
        $productTemplate = null;

        $entryId = (new Query())
            ->select(['productEntryId'])
            ->from('{{%shop_order_lines}}')
            ->where(['id' => $grant['orderLineId'] ?? 0])
            ->scalar();
        $productPosition = null;
        $productPages = null;
        if ($entryId) {
            $entry = \craft\elements\Entry::find()->id((int)$entryId)->status(null)->one();
            $product = $entry ? Plugin::getInstance()->products->value($entry) : null;
            if ($product !== null) {
                $productMode = $product->pdfWatermarkMode;
                $productTemplate = $product->pdfWatermarkText;
                $productPosition = $product->pdfWatermarkPosition;
                $productPages = $product->pdfWatermarkPages;
            }
        }

        $template = WatermarkText::resolve(
            (bool)$settings->pdfWatermarkEnabled,
            (string)$settings->pdfWatermarkText,
            $productMode,
            $productTemplate,
        );
        if ($template === null) {
            return null;
        }

        $footer = WatermarkText::render($template, (string)$order->reference);
        $position = WatermarkText::resolvePosition((string)$settings->pdfWatermarkPosition, $productPosition);
        $pages = WatermarkText::resolvePages((string)$settings->pdfWatermarkPages, $productPages);

        // Key on the asset's identity, not on a temp copy, so repeat downloads hit the same file.
        $fingerprint = $asset->id . '|' . ($asset->dateModified?->getTimestamp() ?? 0) . '|' . (int)$asset->size;
        $watermark = Plugin::getInstance()->pdfWatermark;
        $targetPath = $watermark->cachePathFor((int)$grant['id'], $footer, $position, $fingerprint, $pages);

        if (!$watermark->isCached($targetPath)) {
            $tempPath = $asset->getCopyOfFile();
            try {
                $stamped = $watermark->stampToCache($tempPath, $targetPath, $footer, $position, $pages);
            } finally {
                @unlink($tempPath);
            }
            if (!$stamped) {
                return null;
            }
        }

        $stampedPath = $targetPath;

        $response = Craft::$app->getResponse();
        $response->getHeaders()
            ->set('Cache-Control', 'private, no-store')
            ->set('Pragma', 'no-cache')
            ->set('X-Content-Type-Options', 'nosniff');

        return $response->sendFile($stampedPath, $asset->filename, ['mimeType' => 'application/pdf']);
    }

    /** @param array<string, mixed> $grant */
    private function headResponse(array $grant): Response
    {
        $asset = !empty($grant['assetId'])
            ? Asset::find()->id((int)$grant['assetId'])->status(null)->one()
            : null;
        if (!$asset instanceof Asset) {
            throw new DownloadDeniedException('missing', 404);
        }

        // A watermarked PDF is a different size from the stored file, so PDFs get no length.
        $length = (int)$asset->size > 0 && strtolower((string)$asset->extension) !== 'pdf' ? (int)$asset->size : null;
        $response = Craft::$app->getResponse();
        $response->format = Response::FORMAT_RAW;
        $response->content = '';
        $response->setDownloadHeaders($asset->getFilename(), $asset->getMimeType() ?: 'application/octet-stream', false, $length);
        $response->getHeaders()
            ->set('Accept-Ranges', 'bytes')
            ->set('Cache-Control', 'private, no-store')
            ->set('Pragma', 'no-cache')
            ->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function streamAsset(Asset $asset): Response
    {
        $fs = $asset->getVolume()->getFs();
        $path = $asset->getPath();
        $presigned = $this->presignedUrl($fs, $path);
        $response = Craft::$app->getResponse();

        if ($presigned !== null) {
            $response->redirect($presigned, 302);
            $response->getHeaders()
                ->set('Cache-Control', 'private, no-store')
                ->set('Pragma', 'no-cache')
                ->set('X-Robots-Tag', 'noindex, nofollow');
            return $response;
        }

        $stream = $fs->getFileStream($path);
        $options = [
            'mimeType' => $asset->getMimeType() ?: 'application/octet-stream',
            'inline' => false,
        ];
        if ((int)$asset->size > 0) {
            $options['fileSize'] = (int)$asset->size;
        }
        $response->sendStreamAsFile($stream, $asset->getFilename(), $options);
        $response->getHeaders()
            ->set('Cache-Control', 'private, no-store')
            ->set('Pragma', 'no-cache')
            ->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    private function presignedUrl(FsInterface $fs, string $path): ?string
    {
        $expires = new DateTimeImmutable('+60 seconds');
        foreach (['getTemporaryUrl', 'temporaryUrl', 'createTemporaryUrl'] as $method) {
            if (!method_exists($fs, $method)) {
                continue;
            }
            try {
                $url = $fs->$method($path, $expires);
                if (is_string($url) && str_starts_with($url, 'https://')) {
                    return $url;
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }

    /** @return list<int> */
    private function lineIds(int $orderId): array
    {
        return array_map('intval', (new Query())
            ->select(['id'])
            ->from('{{%shop_order_lines}}')
            ->where(['orderId' => $orderId])
            ->column());
    }

    /** @return array<string, mixed>|null */
    private function grantByHash(string $hash): ?array
    {
        $row = (new Query())->from('{{%shop_downloads}}')->where(['tokenHash' => $hash])->one();

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function grantForOrder(int $orderId, int $grantId): ?array
    {
        $lineIds = $this->lineIds($orderId);
        if ($lineIds === []) {
            return null;
        }
        $row = (new Query())
            ->from('{{%shop_downloads}}')
            ->where(['id' => $grantId, 'orderLineId' => $lineIds])
            ->one();

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $grant */
    private function orderForGrant(array $grant): Order
    {
        $orderId = (new Query())
            ->select(['orderId'])
            ->from('{{%shop_order_lines}}')
            ->where(['id' => $grant['orderLineId']])
            ->scalar();
        $order = Order::find()->id((int)$orderId)->status(null)->one();
        if (!$order instanceof Order) {
            throw new DownloadDeniedException('order', 403);
        }

        return $order;
    }

    /** @param array<string, mixed> $grant */
    private function extendedExpiry(array $grant): DateTimeImmutable
    {
        $created = $this->immutable($grant['dateCreated'] ?? null) ?? new DateTimeImmutable('now');
        $expires = $this->immutable($grant['expiresAt'] ?? null) ?? $created;
        $seconds = max(86400, $expires->getTimestamp() - $created->getTimestamp());

        return (new DateTimeImmutable('now'))->modify('+' . $seconds . ' seconds');
    }

    private function immutable(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if ($value instanceof \DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = date_create_immutable($value, new DateTimeZone('UTC'));

        return $date instanceof DateTimeImmutable ? $date : null;
    }

    private function ipHash(): string
    {
        $ip = (string)Craft::$app->getRequest()->getUserIP();
        $key = (string)Craft::$app->getConfig()->getGeneral()->securityKey;

        return hash_hmac('sha256', $ip, $key);
    }
}
