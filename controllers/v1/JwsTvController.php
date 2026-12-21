<?php

namespace app\controllers\v1;

use Yii;
use app\components\ApiController;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\UnauthorizedHttpException;

/**
 * Penyimpanan snapshot TV JWS (JSON) untuk sinkronisasi pusat.
 *
 * GET  /admin/api/v1/jws-tv/snapshot   publik  → snapshot terakhir (atau null)
 * PUT  /admin/api/v1/jws-tv/snapshot   token   → simpan/update snapshot
 * POST /admin/api/v1/jws-tv/snapshot   token   → simpan/update snapshot
 *
 * Token memakai env `JWS_TV_API_TOKEN` (header Authorization: Bearer ... atau X-JWS-Token).
 */
class JwsTvController extends ApiController
{
    private const TABLE = 'jws_tv_snapshots';
    private const SNAPSHOT_KEY = 'default';
    private const MAX_PAYLOAD_BYTES = 8 * 1024 * 1024;

    private static bool $tableEnsured = false;

    protected function publicActions(): array
    {
        return ['snapshot'];
    }

    protected function verbs(): array
    {
        return [
            'snapshot' => ['GET', 'POST', 'PUT'],
        ];
    }

    public function actionSnapshot()
    {
        if (Yii::$app->request->getIsGet()) {
            return $this->readSnapshot();
        }

        return $this->writeSnapshot();
    }

    private function readSnapshot(): array
    {
        $this->ensureTable();

        $row = (new Query())
            ->from(self::TABLE)
            ->where(['snapshot_key' => self::SNAPSHOT_KEY])
            ->one();

        if ($row === false || $row === null) {
            return [
                'data' => null,
                'version' => null,
                'updated_at' => null,
            ];
        }

        $payload = json_decode((string) $row['payload'], true);

        return [
            'data' => $payload,
            'version' => $row['version'],
            'updated_at' => $this->isoUtc((string) $row['updated_at']),
        ];
    }

    private function writeSnapshot(): array
    {
        $expected = trim((string) getenv('JWS_TV_API_TOKEN'));
        if ($expected === '') {
            Yii::$app->response->setStatusCode(503);
            return [
                'message' => 'JWS_TV_API_TOKEN belum dikonfigurasi di server.',
            ];
        }

        $token = $this->requestToken();
        if ($token === '' || !hash_equals($expected, $token)) {
            throw new UnauthorizedHttpException('Invalid JWS TV token.');
        }

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            throw new BadRequestHttpException('Body harus berupa JSON object.');
        }

        $data = (array_key_exists('data', $body) && is_array($body['data']))
            ? $body['data']
            : $body;

        if ($data === []) {
            throw new BadRequestHttpException('Payload snapshot kosong.');
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new BadRequestHttpException('Payload snapshot tidak dapat di-encode.');
        }
        if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
            throw new BadRequestHttpException('Payload snapshot terlalu besar (maks 8 MB).');
        }

        $version = '';
        if (isset($body['version']) && is_string($body['version'])) {
            $version = preg_replace('/[^A-Za-z0-9._-]/', '', $body['version']) ?? '';
            $version = substr($version, 0, 64);
        }
        if ($version === '') {
            $version = hash('sha256', $json);
        }

        $now = gmdate('Y-m-d H:i:s');
        $this->ensureTable();

        Yii::$app->db->createCommand(
            'INSERT INTO `' . self::TABLE . '` (`snapshot_key`, `payload`, `version`, `created_at`, `updated_at`)
             VALUES (:key, :payload, :version, :now, :now)
             ON DUPLICATE KEY UPDATE
               `payload` = VALUES(`payload`),
               `version` = VALUES(`version`),
               `updated_at` = VALUES(`updated_at`)',
            [
                ':key' => self::SNAPSHOT_KEY,
                ':payload' => $json,
                ':version' => $version,
                ':now' => $now,
            ]
        )->execute();

        $stored = json_decode($json, true);

        return [
            'data' => $stored,
            'version' => $version,
            'updated_at' => $this->isoUtc($now),
        ];
    }

    private function requestToken(): string
    {
        $headers = Yii::$app->request->getHeaders();

        $authorization = trim((string) $headers->get('Authorization', ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            return trim($matches[1]);
        }

        return trim((string) $headers->get('X-JWS-Token', ''));
    }

    private function ensureTable(): void
    {
        if (self::$tableEnsured) {
            return;
        }

        Yii::$app->db->createCommand(
            'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `snapshot_key` VARCHAR(64) NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `version` VARCHAR(64) NOT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_jws_tv_snapshot_key` (`snapshot_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        )->execute();

        self::$tableEnsured = true;
    }

    private function isoUtc(string $dateTime): string
    {
        try {
            return (new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC')))
                ->format('Y-m-d\TH:i:s\Z');
        } catch (\Throwable $e) {
            return $dateTime;
        }
    }
}
