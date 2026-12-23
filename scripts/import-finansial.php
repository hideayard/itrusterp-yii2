<?php
/**
 * Import & sync database SQLite aplikasi Finansial ke ERP (idempoten).
 *
 * Pemakaian (dari folder aureuserp-yii2):
 *   php scripts/import-finansial.php --file=/tmp/finansial.db
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes --mode=update
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes --no-opening
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes --no-transactions
 *
 * Mode:
 *   insert (default) = tambah data baru; duplikat dilewati.
 *   update           = perbarui master duplikat (partner, proyek, produk);
 *                      transaksi posted yang sudah ada tetap dilewati.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require dirname(__DIR__) . '/config/console.php');

use app\components\FinansialImporter;

$opts = parseArgs($argv);
$file = (string) ($opts['file'] ?? getenv('FINANSIAL_DB') ?: '/tmp/finansial.db');
$apply = isset($opts['yes']);
$noOpening = isset($opts['no-opening']);
$noTransactions = isset($opts['no-transactions']);
$mode = (string) ($opts['mode'] ?? 'insert') === 'update' ? 'update' : 'insert';

if (!is_file($file)) {
    fwrite(STDERR, "File SQLite tidak ditemukan: {$file}\n");
    fwrite(STDERR, "Copy dulu ke container, mis.: docker cp <file> itrust-api:/tmp/finansial.db\n");
    exit(1);
}

function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--')) {
            $parts = explode('=', substr($arg, 2), 2);
            $out[$parts[0]] = $parts[1] ?? true;
        }
    }
    return $out;
}

$importer = new FinansialImporter();

try {
    $preview = $importer->preview($file);
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal membaca file: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!$apply) {
    echo "Sumber: {$file}\n";
    echo "Customer: {$preview['customer']}\n";
    echo "Vendor: {$preview['vendor']}\n";
    echo "Proyek: {$preview['proyek']}\n";
    echo "Produk: {$preview['produk']}\n";
    echo "Akun COA: {$preview['akun']} (rekening kas/bank: {$preview['rekening']})\n";
    echo "Jurnal: {$preview['jurnal']} (saldo awal: {$preview['saldo_awal']}, operasional/lain: {$preview['operasional']})\n";
    echo "Item transaksi: {$preview['item_transaksi']}, pergerakan stok: {$preview['pergerakan_stok']}\n\n";
    echo "Belum ada perubahan. Jalankan dengan --yes untuk import/sync.\n";
    echo "Mode: --mode=insert (default) atau --mode=update (update duplikat master).\n";
    echo "Opsional: --no-opening (master data saja) atau --no-transactions.\n";
    exit(0);
}

try {
    $result = $importer->import($file, [
        'mode' => $mode,
        'import_opening' => !$noOpening,
        'import_transactions' => !$noOpening && !$noTransactions,
        'creator_id' => (int) (((new yii\db\Query())->from('users')->min('id')) ?: 1),
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal import: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "Import/sync selesai.\n";
foreach ($result['stats'] as $key => $value) {
    echo "  {$key}: {$value}\n";
}
if (!$noOpening && $noTransactions) {
    $operasional = (int) ($result['source']['operasional'] ?? 0);
    if ($operasional > 0) {
        echo "  catatan: {$operasional} jurnal operasional dilewati (--no-opening / --no-transactions).\n";
    }
}
