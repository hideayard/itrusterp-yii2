<?php
/**
 * Tambah izin restore & force_delete untuk setiap resource yang punya
 * izin delete, lalu hubungkan ke role yang sudah memegang delete tersebut.
 *
 * Idempoten: aman dijalankan berulang.
 *
 * Pemakaian:
 *   php scripts/seed-restore-permissions.php            # tampilkan rencana
 *   php scripts/seed-restore-permissions.php --yes      # eksekusi
 */

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        $opts[$m[1]] = $m[2] ?? true;
    }
}
$execute = isset($opts['yes']);

$host = getenv('AUREUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('AUREUS_DB_PORT') ?: 3307);
$dbName = getenv('AUREUS_DB') ?: 'erp';
$user = getenv('AUREUS_DB_USER') ?: 'root';
$pass = getenv('AUREUS_DB_PASSWORD') ?: 'root_password';

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Gagal konek: ' . $e->getMessage() . "\n");
    exit(1);
}

// 1) Semua izin delete_* / delete_any_*
$rows = $pdo->query("SELECT id, name FROM permissions WHERE name LIKE 'delete%' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

$toCreate = [];
foreach ($rows as $row) {
    $name = $row['name'];
    if (!preg_match('/^delete(_any)?_(.+)$/', $name, $m)) {
        continue;
    }
    $suffix = $m[2];
    $restore = 'restore' . $m[1] . '_' . $suffix;
    $force = 'force_delete' . $m[1] . '_' . $suffix;

    $toCreate[$restore] = ['source' => $row];
    $toCreate[$force] = ['source' => $row];
}

// Buang yang sudah ada
$existing = $pdo->query("SELECT name FROM permissions")->fetchAll(PDO::FETCH_COLUMN);
$existing = array_flip($existing);
$missing = array_diff_key($toCreate, $existing);

echo 'Izin delete ditemukan : ' . count($rows) . "\n";
echo 'Izin baru yang perlu dibuat: ' . count($missing) . "\n";

if (!$execute) {
    $sample = array_slice(array_keys($missing), 0, 10);
    echo "\nContoh:\n  " . implode("\n  ", $sample) . "\n";
    echo "\nJalankan ulang dengan --yes untuk mengeksekusi.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $insertPerm = $pdo->prepare(
        "INSERT INTO permissions (name, guard_name, created_at, updated_at) VALUES (?, 'web', NOW(), NOW())"
    );
    $findPerm = $pdo->prepare("SELECT id FROM permissions WHERE name = ? LIMIT 1");
    $grant = $pdo->prepare(
        "INSERT IGNORE INTO role_has_permissions (permission_id, role_id) VALUES (?, ?)"
    );
    $rolesWithDelete = $pdo->prepare(
        "SELECT DISTINCT role_id FROM role_has_permissions WHERE permission_id = ?"
    );

    $created = 0;
    $granted = 0;

    foreach (array_keys($missing) as $name) {
        $insertPerm->execute([$name]);
        $findPerm->execute([$name]);
        $newId = (int) $findPerm->fetchColumn();
        if ($newId === 0) {
            continue;
        }
        $created++;

        // Beri izin baru ke semua role yang punya izin delete sumbernya.
        $sourceId = (int) ($existing[$toCreate[$name]['source']['name']] ?? 0);
        if ($sourceId === 0) {
            $findPerm->execute([$toCreate[$name]['source']['name']]);
            $sourceId = (int) $findPerm->fetchColumn();
        }
        if ($sourceId > 0) {
            $rolesWithDelete->execute([$sourceId]);
            foreach ($rolesWithDelete->fetchAll(PDO::FETCH_COLUMN) as $roleId) {
                $grant->execute([$newId, (int) $roleId]);
                $granted += $grant->rowCount();
            }
        }
    }

    $pdo->commit();
    echo "Izin dibuat: {$created}\n";
    echo "Pemberian ke role: {$granted}\n";
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}
