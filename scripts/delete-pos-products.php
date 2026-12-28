<?php
/**
 * Hapus data produk POS.
 *
 * Default: DRY-RUN (tidak mengubah apa pun). Tambahkan --yes untuk eksekusi.
 * Default: SOFT DELETE (isi `deleted_at`) — produk hilang dari daftar produk,
 * katalog POS, dan stok, tapi masih bisa dipulihkan lewat API /restore.
 * Opsi --hard: hapus permanen (backup database dulu!).
 *
 * Scope (--scope=...):
 *   pos        (default) produk aktif POS: available_in_pos = 1
 *   warehouse  produk hasil import CSV Toko Meka: toko_stock_min IS NOT NULL
 *   all        semua produk (hati-hati!)
 * Opsi --ids=5,6 : batasi ke ID produk tertentu (mengabaikan --scope).
 *
 * Pemakaian (lokal atau di dalam container API):
 *   php scripts/delete-pos-products.php                         # lihat rencana
 *   php scripts/delete-pos-products.php --yes                   # soft delete
 *   php scripts/delete-pos-products.php --yes --scope=warehouse
 *   php scripts/delete-pos-products.php --yes --hard            # hapus permanen
 *   php scripts/delete-pos-products.php --ids=3,4,5,6 --yes
 *
 * Opsi koneksi (default dari env AUREUS_DB_*, lalu default lokal):
 *   --host=127.0.0.1 --port=3307 --db=erp --user=root --pass=rahasia
 *
 * ⚠️  Backup dulu sebelum --hard:
 *   docker exec itrust-db sh -c 'MYSQL_PWD=PASS mysqldump -uroot erp' > backup-erp.sql
 */

$opts = parseArgs($argv);

$opt = static function (array $opts, string $name, string $env, string $default): string {
    if (array_key_exists($name, $opts) && $opts[$name] !== true) {
        return (string) $opts[$name];
    }
    $value = getenv($env);
    return $value === false ? $default : (string) $value;
};

$host = $opt($opts, 'host', 'AUREUS_DB_HOST', '127.0.0.1');
$port = (int) $opt($opts, 'port', 'AUREUS_DB_PORT', '3307');
$dbName = $opt($opts, 'db', 'AUREUS_DB', 'erp');
$user = $opt($opts, 'user', 'AUREUS_DB_USER', 'root');
$pass = $opt($opts, 'pass', 'AUREUS_DB_PASSWORD', 'root_password');

$execute = isset($opts['yes']);
$hard = isset($opts['hard']);
$scope = strtolower((string) ($opts['scope'] ?? 'pos'));

$idFilter = [];
if (isset($opts['ids']) && $opts['ids'] !== true) {
    $idFilter = array_values(array_filter(array_map('intval', explode(',', (string) $opts['ids'])), static fn ($v) => $v > 0));
}

if (!in_array($scope, ['pos', 'warehouse', 'all'], true)) {
    fwrite(STDERR, "--scope harus pos | warehouse | all\n");
    exit(1);
}

try {
    $dsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, "Gagal konek ke {$host}:{$port}/{$dbName}: " . $e->getMessage() . "\n");
    exit(1);
}

if (!tableExists($pdo, 'products_products')) {
    fwrite(STDERR, "Tabel products_products tidak ditemukan di database {$dbName}.\n");
    exit(1);
}

// ------------------------------------------------------------- kondisi target
$where = [];
$bind = [];

if ($idFilter !== []) {
    $where[] = 'id IN (' . placeholders($idFilter) . ')';
    $bind = array_merge($bind, $idFilter);
    $scopeLabel = 'ID ' . implode(',', $idFilter);
} elseif ($scope === 'pos') {
    $where[] = 'available_in_pos = 1';
    $scopeLabel = 'produk POS (available_in_pos = 1)';
} elseif ($scope === 'warehouse') {
    if (!columnExists($pdo, 'products_products', 'toko_stock_min')) {
        fwrite(STDERR, "Kolom toko_stock_min tidak ada — scope warehouse tidak tersedia.\n");
        exit(1);
    }
    $where[] = 'toko_stock_min IS NOT NULL';
    $scopeLabel = 'produk POS warehouse/import Toko Meka (toko_stock_min IS NOT NULL)';
} else {
    $where[] = '1=1';
    $scopeLabel = 'SEMUA produk';
}

$baseWhere = implode(' AND ', $where);

echo "Target : {$host}:{$port} / {$dbName}\n";
echo "Scope  : {$scopeLabel}\n";
echo "Mode   : " . ($hard ? 'HARD DELETE (permanen)' : 'SOFT DELETE (deleted_at)') . "\n\n";

if (!$hard && columnExists($pdo, 'products_products', 'deleted_at')) {
    $countWhere = "{$baseWhere} AND deleted_at IS NULL";
} else {
    $countWhere = $baseWhere;
}

$stmt = $pdo->prepare("SELECT COUNT(*) FROM products_products WHERE {$countWhere}");
$stmt->execute($bind);
$total = (int) $stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT id, name, reference, available_in_pos FROM products_products WHERE {$countWhere} ORDER BY id LIMIT 10");
$stmt->execute($bind);
$samples = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo "== Data yang cocok ==\n";
echo "  {$total} produk\n";
foreach ($samples as $row) {
    printf("  #%d %s (%s) available_in_pos=%d\n",
        (int) $row['id'],
        (string) $row['name'],
        (string) ($row['reference'] ?? '-'),
        (int) $row['available_in_pos']
    );
}

if ($total === 0) {
    echo "\nTidak ada data yang perlu dihapus.\n";
    exit(0);
}

// Hitung baris terkait (hanya informasi untuk pratinjau).
$relatedInfo = [
    'pos_category_products' => 'pos_category_products.product_id',
    'inventories_product_quantities' => 'inventories_product_quantities.product_id',
    'products_product_attributes' => 'products_product_attributes.product_id',
    'products_product_tag' => 'products_product_tag.product_id',
    'pos_order_lines' => 'pos_order_lines.product_id',
];
echo "\n== Data terkait ==\n";
foreach ($relatedInfo as $table => $col) {
    if (!tableExists($pdo, $table)) {
        continue;
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$col} IN (SELECT id FROM products_products WHERE {$countWhere})");
    $stmt->execute($bind);
    printf("  %-32s %d\n", $table, (int) $stmt->fetchColumn());
}

if (!$execute) {
    echo "\nDRY-RUN — belum ada yang diubah. Jalankan ulang dengan --yes untuk mengeksekusi.\n";
    exit(0);
}

try {
    if (!$hard) {
        if (!columnExists($pdo, 'products_products', 'deleted_at')) {
            throw new RuntimeException('Kolom deleted_at tidak ada di products_products. Jalankan migrate-soft-delete.sql dulu.');
        }

        $pdo->beginTransaction();
        $idsToDelete = idsMatching($pdo, "SELECT id FROM products_products WHERE {$countWhere} ORDER BY id", $bind);
        $stmt = $pdo->prepare("UPDATE products_products SET deleted_at = NOW(), updated_at = NOW() WHERE {$countWhere}");
        $stmt->execute($bind);
        $affected = $stmt->rowCount();

        // Tautan kategori POS dibersihkan agar hitungan produk di kategori POS
        // tidak menghitung produk yang sudah terhapus.
        if ($idsToDelete !== [] && tableExists($pdo, 'pos_category_products')) {
            $in = placeholders($idsToDelete);
            $pdo->prepare("DELETE FROM pos_category_products WHERE product_id IN ({$in})")->execute($idsToDelete);
        }

        $pdo->commit();

        echo "\n✓ {$affected} produk di-soft-delete (bisa dipulihkan lewat POST /products/products/{id}/restore).\n";
        echo "  Tautan kategori POS produk terkait ikut dihapus.\n";
        exit(0);
    }

    // ----------------------------------------------------------- HARD DELETE
    $ids = idsMatching($pdo, "SELECT id FROM products_products WHERE {$baseWhere} ORDER BY id", $bind);
    if ($ids === []) {
        echo "\nTidak ada data.\n";
        exit(0);
    }

    $safeTables = [
        'pos_category_products',
        'products_product_attributes',
        'products_product_attribute_values',
        'products_product_tag',
        'products_product_combinations',
        'products_packagings',
        'products_product_price_lists',
        'products_product_suppliers',
        'products_price_rule_items',
        'accounts_product_taxes',
        'accounts_product_supplier_taxes',
        'products_product_company_accounts',
        'inventories_product_quantities',
        'inventories_product_routes',
        'inventories_storage_category_capacities',
    ];

    $refs = referencingColumns($pdo, 'products_products');
    $blockers = [];

    foreach ($refs as [$table, $column]) {
        if ($table === 'products_products' || in_array($table, $safeTables, true)) {
            continue;
        }
        if (!tableExists($pdo, $table) || !columnExists($pdo, $table, $column)) {
            continue;
        }
        $in = placeholders($ids);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` IN ({$in})");
        $stmt->execute($ids);
        $n = (int) $stmt->fetchColumn();
        if ($n > 0) {
            $blockers["{$table}.{$column}"] = $n;
        }
    }

    if ($blockers !== []) {
        echo "\nGAGAL: produk masih dipakai data transaksi/histori berikut:\n";
        foreach ($blockers as $ref => $n) {
            printf("  %-45s %d baris\n", $ref, $n);
        }
        echo "Gunakan soft delete (tanpa --hard) atau bersihkan data transaksi tersebut dulu.\n";
        exit(1);
    }

    $pdo->beginTransaction();

    // Varian yang menunjuk ke produk target: lepaskan parent-nya.
    $in = placeholders($ids);
    $pdo->prepare("UPDATE products_products SET parent_id = NULL WHERE parent_id IN ({$in})")->execute($ids);

    foreach ($refs as [$table, $column]) {
        if ($table === 'products_products' || !in_array($table, $safeTables, true)) {
            continue;
        }
        if (!tableExists($pdo, $table) || !columnExists($pdo, $table, $column)) {
            continue;
        }
        $pdo->prepare("DELETE FROM `{$table}` WHERE `{$column}` IN ({$in})")->execute($ids);
    }

    $pdo->prepare("DELETE FROM products_products WHERE id IN ({$in})")->execute($ids);
    $pdo->commit();

    echo "\n✓ " . count($ids) . " produk dihapus permanen beserta tabel relasi yang aman.\n";
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "\nGAGAL: " . $e->getMessage() . "\n");
    exit(1);
}

/* ======================================================================== */

function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([a-zA-Z0-9_-]+)(?:=(.*))?$/', $arg, $m)) {
            $out[$m[1]] = $m[2] ?? true;
        }
    }
    return $out;
}

function tableExists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $stmt->execute([$table, $column]);
        return (bool) $stmt->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

function placeholders(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

function idsMatching(PDO $pdo, string $sql, array $bind): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($bind);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** @return array<int,array{0:string,1:string}> [table, column] yang punya FK ke products_products.id */
function referencingColumns(PDO $pdo, string $table): array
{
    $stmt = $pdo->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE '
        . 'WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?'
    );
    $stmt->execute([$table, 'id']);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_NUM) as $row) {
        $out[] = [(string) $row[0], (string) $row[1]];
    }
    return $out;
}
