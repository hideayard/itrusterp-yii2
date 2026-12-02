<?php
/**
 * Pastikan setiap resource di config/resources.php punya izin standar, lalu
 * berikan ke role Admin.
 *
 * Dipakai setelah menambah modul baru (mis. Expenses, Payroll) agar API-nya
 * langsung bisa diakses dari UI tanpa menambah izin manual.
 *
 * Idempoten — aman dijalankan berulang.
 *
 * Pemakaian:
 *   php scripts/seed-resource-permissions.php            # tampilkan rencana
 *   php scripts/seed-resource-permissions.php --yes      # eksekusi
 *   php scripts/seed-resource-permissions.php --yes --admin=Admin
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

new yii\console\Application(require __DIR__ . '/../config/console.php');

use yii\db\Query;

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}

$execute = isset($opts['yes']);
$adminRole = (string) ($opts['admin'] ?? 'Admin');

/**
 * Aksi izin yang benar-benar dipakai ResourceController (lihat konstanta
 * ABILITIES di components/ResourceController.php). Varian `*_any` sengaja
 * tidak dibuat karena tidak diperiksa oleh API.
 */
$abilities = [
    'view_any', 'view', 'create', 'update', 'delete',
    'restore', 'force_delete',
];

$registry = \app\components\Resources::all();

$keys = [];
foreach ($registry as $cfg) {
    $permission = $cfg['permission'] ?? null;
    if (is_string($permission) && $permission !== '') {
        $keys[$permission] = true;
    }
}
$keys = array_keys($keys);
sort($keys);

$db = Yii::$app->db;
$existing = (new Query())->from('permissions')->select('name')->column();
$existing = array_flip($existing);

$planned = [];
foreach ($keys as $key) {
    foreach ($abilities as $ability) {
        $name = $ability . '_' . $key;
        if (!isset($existing[$name])) {
            $planned[] = $name;
        }
    }
}

echo 'Resource dengan izin : ' . count($keys) . "\n";
echo 'Izin baru yang dibuat: ' . count($planned) . "\n";
echo 'Role tujuan          : ' . $adminRole . "\n";

if (!$execute) {
    foreach (array_slice($planned, 0, 10) as $name) {
        echo "  {$name}\n";
    }
    if (count($planned) > 10) {
        echo '  ... (' . (count($planned) - 10) . " lagi)\n";
    }
    echo "\nJalankan ulang dengan --yes untuk mengeksekusi.\n";
    exit(0);
}

$roleId = (new Query())->from('roles')->where(['name' => $adminRole])->select('id')->scalar();
if ($roleId === false || $roleId === null) {
    fwrite(STDERR, "Role '{$adminRole}' tidak ditemukan.\n");
    exit(1);
}

$transaction = $db->beginTransaction();
try {
    $created = 0;
    foreach ($planned as $name) {
        $db->createCommand()->insert('permissions', [
            'name' => $name,
            'guard_name' => 'web',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ])->execute();
        $created++;
    }

    // Berikan SEMUA izin resource terdaftar ke role Admin (superuser operasional).
    $names = [];
    foreach ($keys as $key) {
        foreach ($abilities as $ability) {
            $names[] = $ability . '_' . $key;
        }
    }

    $granted = 0;
    foreach (array_chunk($names, 500) as $chunk) {
        $granted += $db->createCommand(
            'INSERT IGNORE INTO role_has_permissions (permission_id, role_id)
             SELECT id, :rid FROM permissions WHERE name IN (' . implode(',', array_map([$db, 'quoteValue'], $chunk)) . ')',
            [':rid' => (int) $roleId]
        )->execute();
    }

    $transaction->commit();
    echo "Izin dibuat : {$created}\n";
    echo "Izin diberikan ke role {$adminRole}: {$granted}\n";
} catch (\Throwable $e) {
    $transaction->rollBack();
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
