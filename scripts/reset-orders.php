<?php
/**
 * Hapus seluruh data Sales Order & Purchase Order.
 *
 * Menjalankan setiap statement SATU PER SATU sehingga aman dipakai dari mana pun
 * (terminal, php, skrip deploy) — tidak seperti menempel seluruh isi .sql ke
 * editor GUI yang sering gagal "1064" karena multi-statement dimatikan.
 *
 * Pemakaian:
 *   php scripts/reset-orders.php                 # hanya menampilkan rencana
 *   php scripts/reset-orders.php --yes           # eksekusi
 *   php scripts/reset-orders.php --yes --keep-moves
 *
 * Opsi koneksi (default dari env AUREUS_DB_*, lalu default lokal):
 *   --host=127.0.0.1 --port=3307 --db=erp --user=root --pass=rahasia
 *
 * PENTING: buat backup dulu.
 *   docker exec itrust-db sh -c 'MYSQL_PWD=pass mysqldump -uroot erp' > backup-erp.sql
 */

$opts = parseArgs($argv);

$host = (string) ($opts['host'] ?? getenv('AUREUS_DB_HOST') ?: '127.0.0.1');
$port = (int) ($opts['port'] ?? getenv('AUREUS_DB_PORT') ?: 3307);
$dbName = (string) ($opts['db'] ?? getenv('AUREUS_DB') ?: 'erp');
$user = (string) ($opts['user'] ?? getenv('AUREUS_DB_USER') ?: 'root');
$pass = (string) ($opts['pass'] ?? getenv('AUREUS_DB_PASSWORD') ?: 'root_password');

$execute = isset($opts['yes']);
$keepMoves = isset($opts['keep-moves']);

/** Urutan penting: anak dulu, induk terakhir. */
$groups = [
    'Rekonsiliasi & pembayaran' => [
        'accounts_partial_reconciles',
        'accounts_full_reconciles',
        'accounts_accounts_move_payment',
        'accounts_account_payments',
    ],
    'Baris jurnal' => [
        'accounts_account_move_lines',
    ],
    'Pivot Sales Order' => [
        'sales_order_line_invoices',
        'sales_order_line_taxes',
        'sales_order_invoices',
        'sales_order_tags',
        'sales_order_options',
        'sales_advance_payment_invoice_order_sales',
    ],
    'Pivot Purchase Order' => [
        'purchases_order_line_taxes',
        'purchases_order_line_moves',
        'purchases_order_account_moves',
        'purchases_order_operations',
    ],
    'Baris order' => [
        'sales_order_lines',
        'purchases_order_lines',
    ],
    'Header order' => [
        'sales_orders',
        'purchases_orders',
    ],
];

if (!$keepMoves) {
    $groups['Header jurnal'] = ['accounts_account_moves'];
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

echo "Target: {$host}:{$port} / {$dbName}\n\n";

// ---------------------------------------------------------------- ringkasan
echo "== Kondisi sekarang ==\n";
$before = [];
foreach ($groups as $tables) {
    foreach ($tables as $table) {
        $count = countOf($pdo, $table);
        $before[$table] = $count;
        printf("  %-40s %s\n", $table, $count === null ? '(tabel tidak ada)' : $count);
    }
}

$totalRows = array_sum(array_map(static fn ($v) => (int) $v, $before));

// ---------------------------------------------------------------- pengaman
$posLinked = countOf($pdo, 'pos_orders', 'account_move_id IS NOT NULL');
if (!$keepMoves && $posLinked) {
    echo "\n! PERINGATAN: {$posLinked} baris pos_orders merujuk accounts_account_moves.\n";
    echo "  TRUNCATE accounts_account_moves akan memutus referensi POS.\n";
    echo "  Tambahkan --keep-moves untuk membiarkan jurnal tidak dihapus.\n";
}

if (!$execute) {
    echo "\nRENCANA: " . count($groups) . " grup, ~{$totalRows} baris akan dikosongkan.\n";
    echo "Jalankan ulang dengan --yes untuk mengeksekusi.\n";
    exit(0);
}

// ---------------------------------------------------------------- eksekusi
echo "\n== Mengeksekusi ==\n";
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

$errors = 0;
foreach ($groups as $group => $tables) {
    echo "  [{$group}]\n";
    foreach ($tables as $table) {
        if (countOf($pdo, $table) === null) {
            echo "    - {$table}: dilewati (tidak ada)\n";
            continue;
        }
        try {
            // Satu statement per exec() → tidak butuh allowMultiQueries.
            $pdo->exec("TRUNCATE TABLE `{$table}`");
            echo "    ✓ {$table}\n";
        } catch (\Throwable $e) {
            $errors++;
            echo "    ✗ {$table}: " . $e->getMessage() . "\n";
        }
    }
}

$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// ---------------------------------------------------------------- verifikasi
echo "\n== Sesudah ==\n";
$remaining = 0;
foreach ($groups as $tables) {
    foreach ($tables as $table) {
        $count = countOf($pdo, $table);
        if ($count === null) {
            continue;
        }
        $remaining += $count;
        printf("  %-40s %s\n", $table, $count);
    }
}

echo "\n== Data master (harus tetap utuh) ==\n";
foreach (['partners_partners', 'products_products', 'accounts_accounts', 'accounts_journals', 'currencies'] as $table) {
    printf("  %-24s %s\n", $table, countOf($pdo, $table) ?? '(n/a)');
}

echo "\n" . str_repeat('-', 60) . "\n";
if ($errors === 0 && $remaining === 0) {
    echo "SELESAI: semua tabel order sudah kosong.\n";
    exit(0);
}

echo "SELESAI dengan " . $errors . " error; sisa baris: {$remaining}.\n";
exit(1);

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

/** Jumlah baris; null bila tabel tidak ada. */
function countOf(PDO $pdo, string $table, string $where = ''): ?int
{
    try {
        $sql = "SELECT COUNT(*) FROM `{$table}`" . ($where !== '' ? " WHERE {$where}" : '');
        $value = $pdo->query($sql)->fetchColumn();

        return $value === false ? null : (int) $value;
    } catch (\Throwable $e) {
        return null;
    }
}
