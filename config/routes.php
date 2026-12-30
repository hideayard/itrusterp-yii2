<?php

$resources = require __DIR__ . '/resources.php';

$rules = [
    // Root: membuka http://localhost:8888 langsung di browser menampilkan info/status API
    // (base path sebenarnya tetap /admin/api/v1).
    ['class' => 'yii\web\UrlRule', 'pattern' => '', 'route' => 'v1/meta/index', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1', 'route' => 'v1/meta/index', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1<slash:/>', 'route' => 'v1/meta/index', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/system/resources', 'route' => 'v1/meta/resources', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/system/stats', 'route' => 'v1/meta/stats', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/system/schema', 'route' => 'v1/meta/schema', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/system/table-columns', 'route' => 'v1/meta/table-columns', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/support/companies', 'route' => 'v1/meta/companies', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/me/settings', 'route' => 'v1/user-setting/show', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/me/settings', 'route' => 'v1/user-setting/update', 'verb' => ['PUT', 'PATCH', 'POST']],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/me/plugins', 'route' => 'v1/meta/plugins', 'verb' => 'GET'],
    // Snapshot TV JWS (dipakai server JWS Astro / klien offline).
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/jws-tv/snapshot', 'route' => 'v1/jws-tv/snapshot', 'verb' => ['GET', 'POST', 'PUT']],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/dashboard', 'route' => 'v1/account-dashboard/summary', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/transactions', 'route' => 'v1/transaction/index', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/transactions/<id:\d+>', 'route' => 'v1/transaction/view', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/reports', 'route' => 'v1/report/summary', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/cashflow', 'route' => 'v1/cashflow/summary', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/cashflow/accounts', 'route' => 'v1/cashflow/accounts', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/cashflow/entries', 'route' => 'v1/cashflow/entries', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/database/customers', 'route' => 'v1/database/customers', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/database/vendors', 'route' => 'v1/database/vendors', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/finansial/import', 'route' => 'v1/finansial-import/import', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/finansial/backups', 'route' => 'v1/finansial-import/backups', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/finansial/backups/download', 'route' => 'v1/finansial-import/backup-download', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/opening-balance', 'route' => 'v1/opening-balance/show', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/opening-balance', 'route' => 'v1/opening-balance/create', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/accounting/opening-balance', 'route' => 'v1/opening-balance/delete', 'verb' => 'DELETE'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/funds/summary', 'route' => 'v1/fund/summary', 'verb' => 'GET'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/funds/income', 'route' => 'v1/fund/income', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/funds/spend', 'route' => 'v1/fund/spend', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/system/purge', 'route' => 'v1/purge/run', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/login', 'route' => 'v1/auth/login', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/logout', 'route' => 'v1/auth/logout', 'verb' => 'POST'],
    ['class' => 'yii\web\UrlRule', 'pattern' => 'admin/api/v1/<path:.*>', 'route' => 'v1/error/options', 'verb' => 'OPTIONS'],
];

foreach ($resources as $key => $cfg) {
    $base = 'admin/api/v1/' . $cfg['pattern'];
    $controller = $cfg['controller'] ?? 'v1/resource';
    $defaults = ['resource' => $key];

    $add = function (array $methods, string $pattern, string $action) use ($controller, $defaults, &$rules) {
        $rules[] = [
            'class' => 'yii\web\UrlRule',
            'pattern' => $pattern,
            'route' => $controller . '/' . $action,
            'defaults' => $defaults,
            'verb' => $methods,
        ];
    };

    $add(['GET'], $base, 'index');
    $add(['POST'], $base, 'create');
    $add(['GET'], $base . '/<id:\d+>', 'view');
    $add(['PUT', 'PATCH'], $base . '/<id:\d+>', 'update');
    $add(['DELETE'], $base . '/<id:\d+>', 'delete');

    // Restore & force-delete didaftarkan untuk SEMUA resource. Ini perlu karena
    // saat file ini dimuat, schema DB belum bisa dibaca (autoloader/alias belum
    // siap) sehingga deteksi soft delete tidak dapat diandalkan. Action-nya
    // sendiri yang memvalidasi: bila model tidak memakai soft delete, API
    // mengembalikan pesan jelas (bukan 404 route).
    $add(['POST'], $base . '/<id:\d+>/restore', 'restore');
    $add(['DELETE'], $base . '/<id:\d+>/force', 'force-delete');

    foreach ($cfg['extraRoutes'] ?? [] as $extra) {
        $rules[] = [
            'class' => 'yii\web\UrlRule',
            'pattern' => $base . '/' . $extra['pattern'],
            'route' => $controller . '/' . $extra['action'],
            'defaults' => $defaults,
            'verb' => $extra['verb'],
        ];
    }
}

$posBase = 'admin/api/v1/point-of-sale';
$pos = [
    [['GET'], $posBase . '/registers', 'registers'],
    [['GET'], $posBase . '/categories', 'categories'],
    [['POST'], $posBase . '/categories', 'create-category'],
    [['GET'], $posBase . '/categories/<id:\d+>', 'category'],
    [['PUT', 'PATCH'], $posBase . '/categories/<id:\d+>', 'update-category'],
    [['DELETE'], $posBase . '/categories/<id:\d+>', 'delete-category'],
    [['POST'], $posBase . '/registers/<config:\d+>/discard', 'discard'],
    [['GET'], $posBase . '/configs/<config:\d+>/catalog', 'catalog'],
    [['GET'], $posBase . '/configs/<config:\d+>/session', 'current-session'],
    [['POST'], $posBase . '/configs/<config:\d+>/session', 'open-session'],
    [['POST'], $posBase . '/sessions/<session:\d+>/opening-control', 'opening-control'],
    [['POST'], $posBase . '/sessions/<session:\d+>/closing-control', 'closing-control'],
    [['POST'], $posBase . '/sessions/<session:\d+>/close', 'close-session'],
    [['POST'], $posBase . '/sessions/<session:\d+>/cash-movements', 'cash-movement'],
    [['GET'], $posBase . '/sessions/<session:\d+>/orders', 'orders'],
    [['GET'], $posBase . '/sessions/<session:\d+>/sales-details', 'sales-details'],
    [['GET'], $posBase . '/sessions/<session:\d+>/closing-control-report', 'closing-report'],
    [['GET'], $posBase . '/sessions/<session:\d+>/boot', 'boot'],
    [['POST'], $posBase . '/sessions/<session:\d+>/cancel-draft-orders', 'cancel-draft-orders'],
    [['POST'], $posBase . '/orders/sync', 'sync-orders'],
    [['GET'], $posBase . '/orders', 'order-history'],
    [['GET'], $posBase . '/orders/<order:[^/]+>/refundable-lines', 'refundable-lines'],
    [['POST'], $posBase . '/orders/<order:[^/]+>/refund', 'refund'],
    [['POST'], $posBase . '/orders/<order:[^/]+>/invoice', 'invoice'],
    [['GET'], $posBase . '/orders/<order:[^/]+>/invoice-pdf', 'invoice-pdf'],
    [['GET'], $posBase . '/orders/<order:[^/]+>/receipt', 'receipt'],
];

foreach ($pos as [$methods, $pattern, $action]) {
    $rules[] = [
        'class' => 'yii\web\UrlRule',
        'pattern' => $pattern,
        'route' => 'v1/point-of-sale/' . $action,
        'verb' => $methods,
    ];
}

return $rules;
