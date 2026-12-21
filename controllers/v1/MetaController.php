<?php

namespace app\controllers\v1;

use Yii;
use app\components\ApiController;

/**
 * Metadata untuk UI: daftar resource yang terdaftar di registry
 * (dipakai halaman "Kelola Data" agar CRUD tersedia untuk semua modul).
 */
class MetaController extends ApiController
{
    /**
     * Health check / info API di root `/admin/api/v1` (publik, tanpa token).
     */
    protected function publicActions(): array
    {
        return ['index'];
    }

    public function actionIndex()
    {
        $database = 'connected';
        $databaseError = null;

        try {
            Yii::$app->db->createCommand('SELECT 1')->queryScalar();
        } catch (\Throwable $e) {
            $database = 'unreachable';
            $databaseError = $e->getMessage();

            // Jejak diagnostik ke runtime/logs/app.log: pesan asli + konfigurasi
            // yang dipakai (tanpa password) supaya penyebabnya bisa langsung dilihat.
            Yii::error(
                'Health check DB gagal: ' . $databaseError
                . ' | host=' . (getenv('AUREUS_DB_HOST') ?: '-')
                . ' port=' . (getenv('AUREUS_DB_PORT') ?: '-')
                . ' db=' . (getenv('AUREUS_DB') ?: '-')
                . ' user=' . (getenv('AUREUS_DB_USER') ?: '-'),
                __METHOD__
            );
        }

        $apiRoot = (string) (Yii::$app->params['erpApiPrefix'] ?? '/admin/api/v1');

        $data = [
            'name' => 'iTrustERP API',
            'status' => $database === 'connected' ? 'ok' : 'degraded',
            'database' => $database,
            'version' => '1.0.0',
            'time' => gmdate('c'),
            'endpoints' => [
                'login' => $apiRoot . '/login',
                'resources' => $apiRoot . '/system/resources',
                'example' => $apiRoot . '/products/products',
            ],
        ];

        // Detail error hanya saat debug (mis. YII_DEBUG=true sementara) — endpoint ini publik.
        if ($databaseError !== null && YII_DEBUG) {
            $data['database_error'] = $databaseError;
            $data['database_config'] = [
                'host' => getenv('AUREUS_DB_HOST') ?: '(default: localhost)',
                'port' => getenv('AUREUS_DB_PORT') ?: '(default: 3306)',
                'db' => getenv('AUREUS_DB') ?: '(default: aureuserp)',
                'user' => getenv('AUREUS_DB_USER') ?: '(default: root)',
            ];
        }

        return ['data' => $data];
    }

    /**
     * Daftar perusahaan yang boleh diakses user (untuk dropdown Company).
     *
     * GET /support/companies
     * Response: {"data":[{"id":1,"name":"My Company","active":true}, ...]}
     *
     * Cukup autentikasi (tanpa izin Spatie khusus) karena hanya dipakai sebagai
     * pilihan referensi; tetap dibatasi ke perusahaan yang diizinkan untuk user.
     * Perusahaan aktif milik user diletakkan paling depan.
     */
    public function actionCompanies()
    {
        $access = Yii::$app->access;
        $allowed = $access->allowedCompanyIds();
        $active = $access->activeCompanyIds();

        $query = (new \yii\db\Query())
            ->from('companies')
            ->select(['id', 'name'])
            ->where(['is_active' => 1])
            ->andWhere(['deleted_at' => null]);

        if ($allowed !== []) {
            $query->andWhere(['in', 'id', $allowed]);
        } else {
            // Tidak ada izin perusahaan eksplisit: tampilkan default user bila ada.
            $defaultId = (int) ($access->user()?->default_company_id ?? 0);
            if ($defaultId > 0) {
                $query->andWhere(['id' => $defaultId]);
            } else {
                $query->andWhere('0=1');
            }
        }

        $rows = $query->all();
        usort($rows, static function (array $a, array $b) use ($active): int {
            $aActive = in_array((int) $a['id'], $active, true);
            $bActive = in_array((int) $b['id'], $active, true);
            if ($aActive !== $bActive) {
                return $aActive ? -1 : 1;
            }
            return strcasecmp((string) $a['name'], (string) $b['name']);
        });

        return [
            'data' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'active' => in_array((int) $row['id'], $active, true),
            ], $rows),
        ];
    }

    /**
     * Daftar status plugin untuk sidebar/ pengaturan (semua user login).
     *
     * GET /me/plugins
     * Response: {"data":[{"id":1,"name":"accounting","is_active":true,...}]}
     */
    public function actionPlugins()
    {
        try {
            $rows = (new \yii\db\Query())
                ->from('plugins')
                ->select(['id', 'name', 'summary', 'is_active', 'is_installed', 'sort'])
                ->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC])
                ->all();
        } catch (\Throwable $e) {
            $rows = [];
        }

        return [
            'data' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'summary' => $row['summary'],
                'is_active' => (bool) $row['is_active'],
                'is_installed' => (bool) $row['is_installed'],
            ], $rows),
        ];
    }

    /**
     * Hitung total baris beberapa resource dalam SATU request.
     * Dipakai dashboard supaya tidak menembak puluhan request (di API lokal
     * Apache mengantre dan halaman jadi lambat).
     *
     * GET /system/stats?resources=partners/partners,products/products,…
     * Response: {"data":{"partners/partners":123,"products/products":32199}}
     */
    public function actionStats()
    {
        $raw = (string) Yii::$app->request->get('resources', '');
        $wanted = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn ($p) => $p !== ''));
        if ($wanted === []) {
            throw new \yii\web\BadRequestHttpException('Parameter resources wajib diisi.');
        }

        $registry = require Yii::getAlias('@app/config/resources.php');

        // Hanya pola statis (tanpa parameter) yang bisa dihitung langsung.
        $byPattern = [];
        foreach ($registry as $cfg) {
            $pattern = (string) ($cfg['pattern'] ?? '');
            if ($pattern !== '' && !str_contains($pattern, '<')) {
                $byPattern[$pattern] = $cfg;
            }
        }

        $data = [];
        foreach ($wanted as $pattern) {
            $cfg = $byPattern[$pattern] ?? null;
            $modelClass = $cfg['model'] ?? null;
            if ($cfg === null || !is_string($modelClass) || !class_exists($modelClass)) {
                continue;
            }

            $permission = $cfg['permission'] ?? null;
            if ($permission !== null && !Yii::$app->access->can('view_any_' . $permission)) {
                continue;
            }

            try {
                $query = $modelClass::find();
                $baseWhere = $cfg['baseWhere'] ?? null;
                if (is_array($baseWhere) && $baseWhere !== []) {
                    $query->andWhere($baseWhere);
                }
                $data[$pattern] = (int) $query->count();
            } catch (\Throwable $e) {
                Yii::error('system/stats gagal untuk ' . $pattern . ': ' . $e->getMessage(), __METHOD__);
            }
        }

        return ['data' => $data];
    }

    /**
     * Diagnostik perbandingan lokal vs server.
     *
     * GET /system/schema
     *   → { commit, php, tables: {"sales_orders": "hash", ...} }
     *
     * Hash tabel dihitung dari daftar kolom + tipe, sehingga dua lingkungan
     * bisa dibandingkan tanpa membocorkan data. Dipakai skrip
     * `scripts/compare-deployment.php`.
     */
    public function actionSchema()
    {
        $db = Yii::$app->db;
        $dbName = $db->createCommand('SELECT DATABASE()')->queryScalar();

        $tables = (new \yii\db\Query())
            ->select(['table_name' => 'TABLE_NAME'])
            ->from('information_schema.TABLES')
            ->where(['TABLE_SCHEMA' => $dbName])
            ->andWhere(['TABLE_TYPE' => 'BASE TABLE'])
            ->orderBy(['TABLE_NAME' => SORT_ASC])
            ->column();

        $out = [];
        foreach ($tables as $table) {
            $columns = (new \yii\db\Query())
                ->select(['COLUMN_NAME', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'COLUMN_KEY'])
                ->from('information_schema.COLUMNS')
                ->where(['TABLE_SCHEMA' => $dbName, 'TABLE_NAME' => $table])
                ->orderBy(['ORDINAL_POSITION' => SORT_ASC])
                ->all();

            $signature = '';
            foreach ($columns as $c) {
                $signature .= $c['COLUMN_NAME'] . '|' . $c['COLUMN_TYPE'] . '|' . $c['IS_NULLABLE'] . '|'
                    . ($c['COLUMN_DEFAULT'] ?? 'NULL') . '|' . $c['COLUMN_KEY'] . "\n";
            }

            $out[$table] = substr(sha1($signature), 0, 16);
        }

        return [
            'data' => [
                'app' => (string) (\Yii::$app->id ?? 'app'),
                'env' => defined('YII_ENV') ? YII_ENV : '?',
                'php' => PHP_VERSION,
                'database' => (string) $db->createCommand('SELECT DATABASE()')->queryScalar(),
                'table_count' => count($out),
                'tables' => $out,
            ],
        ];
    }

    /**
     * Rincian kolom satu tabel (untuk melihat selisih setelah hash berbeda).
     *
     * GET /system/table-columns?table=sales_orders
     */
    public function actionTableColumns()
    {
        $db = Yii::$app->db;
        $table = (string) Yii::$app->request->get('table', '');
        if ($table === '') {
            throw new \yii\web\BadRequestHttpException('Parameter table wajib diisi.');
        }

        $dbName = $db->createCommand('SELECT DATABASE()')->queryScalar();
        $rows = (new \yii\db\Query())
            ->select(['COLUMN_NAME', 'COLUMN_TYPE', 'IS_NULLABLE', 'COLUMN_DEFAULT', 'COLUMN_KEY'])
            ->from('information_schema.COLUMNS')
            ->where(['TABLE_SCHEMA' => $dbName, 'TABLE_NAME' => $table])
            ->orderBy(['ORDINAL_POSITION' => SORT_ASC])
            ->all();

        if ($rows === []) {
            throw new \yii\web\NotFoundHttpException('Table not found.');
        }

        $columns = array_map(static fn ($c) => [
            'name' => $c['COLUMN_NAME'],
            'type' => $c['COLUMN_TYPE'],
            'nullable' => $c['IS_NULLABLE'] === 'YES',
            'default' => $c['COLUMN_DEFAULT'],
            'key' => $c['COLUMN_KEY'] ?: null,
        ], $rows);

        return ['data' => ['table' => $table, 'columns' => $columns]];
    }

    public function actionResources()
    {
        // Pakai registry ternormalisasi: flag `soft` diambil dari deteksi model
        // (ada tidaknya kolom `deleted_at`), bukan nilai mentah config.
        $registry = \app\components\Resources::all();
        $rows = [];

        foreach ($registry as $key => $cfg) {
            $permission = $cfg['permission'] ?? null;

            if ($permission !== null && !Yii::$app->access->can('view_any_' . $permission)) {
                continue;
            }

            $actions = $cfg['actions'] ?? null;
            $writable = $actions === null || in_array('create', $actions, true);
            $editable = $actions === null || in_array('update', $actions, true);
            $deletable = $actions === null || in_array('delete', $actions, true);

            $rows[] = [
                'key' => (string) $key,
                'label' => (string) ($cfg['label'] ?? $key),
                'pattern' => (string) ($cfg['pattern'] ?? ''),
                'writable' => $writable,
                'editable' => $editable,
                'deletable' => $deletable,
                'soft' => !empty($cfg['soft']),
            ];
        }

        usort($rows, static fn ($a, $b) => strcmp($a['pattern'], $b['pattern']));

        // Endpoint custom (bukan registry) yang tetap punya CRUD.
        if (Yii::$app->access->can('view_any_point_of_sale_category')) {
            $rows[] = [
                'key' => 'pos-category',
                'label' => 'POS Category',
                'pattern' => 'point-of-sale/categories',
                'writable' => Yii::$app->access->can('create_point_of_sale_category'),
                'editable' => Yii::$app->access->can('update_point_of_sale_category'),
                'deletable' => Yii::$app->access->can('delete_point_of_sale_category'),
                'soft' => true,
            ];
            usort($rows, static fn ($a, $b) => strcmp($a['pattern'], $b['pattern']));
        }

        return ['data' => $rows];
    }
}
