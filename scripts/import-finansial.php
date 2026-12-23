<?php
/**
 * Import & sync database SQLite aplikasi Finansial ke ERP (idempoten).
 *
 * Yang disinkronkan:
 *   - customer & vendor   -> partners_partners (ditandai customer_rank/supplier_rank)
 *   - proyek              -> projects_projects (kode, pelanggan, kontrak, anggaran, tanggal)
 *   - produk              -> products_products (kode referensi, cost, price, stok)
 *   - rekening kas/bank   -> accounts_accounts (asset_cash; akun "Kas" dipetakan ke Cash 101501)
 *   - jurnal saldo awal   -> accounts_account_moves + lines (posted, reference FIN-OPEN:<id>)
 *   - transaksi operasional -> modul ERP yang sudah ada:
 *       * PENGELUARAN + item produk -> Input Pembelian (PurchaseEntryService)
 *       * PEMASUKAN               -> Input Penjualan (SalesEntryService)
 *       * PENGELUARAN non-stok    -> Input Pengeluaran (DirectExpenseService)
 *
 * Catatan:
 *   - Transaksi yang sudah ada di ERP tidak diubah/diduplikasi (dicek dari tanggal, nominal,
 *     partner/deskripsi, referensi).
 *   - Jalankan berulang aman; data dicocokkan lewat nama partner, kode proyek, kode produk,
 *     kode akun, reference jurnal, dan identitas transaksi.
 *
 * Pemakaian (dari folder aureuserp-yii2):
 *   php scripts/import-finansial.php --file=/tmp/finansial.db
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes
 *   php scripts/import-finansial.php --file=/tmp/finansial.db --yes --no-opening
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
new yii\console\Application(require dirname(__DIR__) . '/config/console.php');

use yii\db\Query;

$opts = parseArgs($argv);
$file = (string) ($opts['file'] ?? getenv('FINANSIAL_DB') ?: '/tmp/finansial.db');
$apply = isset($opts['yes']);
$noOpening = isset($opts['no-opening']);
$syncTransactions = !$noOpening && !isset($opts['no-transactions']);

if (!is_file($file)) {
    fwrite(STDERR, "File SQLite tidak ditemukan: {$file}\n");
    fwrite(STDERR, "Copy dulu ke container, mis.: docker cp <file> itrust-api:/tmp/finansial.db\n");
    exit(1);
}

$sqlite = new PDO('sqlite:' . $file, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function sqliteRows(PDO $pdo, string $table, string $order = 'id'): array
{
    $exists = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($table))->fetchColumn();
    if (!$exists) {
        return [];
    }
    return $pdo->query("SELECT * FROM \"{$table}\" ORDER BY {$order}")->fetchAll();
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

$customers = sqliteRows($sqlite, 'customer');
$vendors = sqliteRows($sqlite, 'vendor');
$projects = sqliteRows($sqlite, 'proyek');
$accounts = sqliteRows($sqlite, 'akun');
$journals = sqliteRows($sqlite, 'jurnal');
$detailJournals = sqliteRows($sqlite, 'detail_jurnal');
$productsSrc = sqliteRows($sqlite, 'produk');
$transaksiItems = sqliteRows($sqlite, 'transaksi_item');
$pergerakanStok = sqliteRows($sqlite, 'pergerakan_stok');
$journalCounts = [];
foreach ($journals as $j) {
    $type = strtoupper(trim((string) ($j['tipe_tx'] ?? 'JURNAL')));
    $journalCounts[$type] = ($journalCounts[$type] ?? 0) + 1;
}

$openingJournals = array_values(array_filter($journals, function ($j) {
    $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
    return $type === 'SALDO_AWAL_AKUN' || $type === 'SALDO_AWAL';
}));
$otherJournals = count($journals) - count($openingJournals);

if (!$apply) {
    echo "Sumber: {$file}\n";
    echo "Customer: " . count($customers) . "\n";
    echo "Vendor: " . count($vendors) . "\n";
    echo "Proyek: " . count($projects) . "\n";
    echo "Produk: " . count($productsSrc) . "\n";
    echo "Akun COA: " . count($accounts) . " (rekening kas/bank: "
        . count(array_filter($accounts, fn ($a) => (int) ($a['is_rekening'] ?? 0) === 1)) . ")\n";
    echo "Jurnal: " . count($journals) . " (saldo awal: " . count($openingJournals)
        . ", operasional/lain: {$otherJournals})\n";
    echo "Item transaksi: " . count($transaksiItems) . ", pergerakan stok: " . count($pergerakanStok) . "\n";
    echo "Detail jurnal: " . count($detailJournals) . "\n\n";
    echo "Belum ada perubahan. Jalankan dengan --yes untuk import/sync.\n";
    echo "Opsional: --no-opening (master data saja) atau --no-transactions.\n";
    exit(0);
}

$db = Yii::$app->db;
$now = date('Y-m-d H:i:s');
$companyId = (int) ((new Query())->from('companies')->min('id') ?: 1);
$companyCurrencyId = (int) ((new Query())->from('companies')->where(['id' => $companyId])->select('currency_id')->scalar() ?: 1);
$creatorId = (int) ((new Query())->from('users')->min('id') ?: 1);

$stats = [
    'customer_created' => 0, 'customer_updated' => 0,
    'vendor_created' => 0, 'vendor_updated' => 0,
    'partner_skipped' => 0,
    'project_created' => 0, 'project_updated' => 0,
    'product_created' => 0, 'product_exists' => 0,
    'account_created' => 0, 'account_mapped' => 0,
    'opening_created' => 0, 'opening_skipped' => 0, 'opening_lines' => 0,
    'purchase_created' => 0, 'sale_created' => 0, 'expense_created' => 0,
    'transaction_skipped' => 0, 'journal_skipped' => 0,
];

$accountCache = [];
$finAccounts = [];
$finAccountsByKode = [];
foreach ($accounts as $a) {
    $finAccounts[(int) $a['id']] = $a;
    $finAccountsByKode[(string) $a['kode']] = $a;
}
$finProducts = [];
foreach ($productsSrc as $p) {
    $finProducts[(int) $p['id']] = $p;
}
$productMap = [];
$softDeleteTables = [];
try {
    $tableRows = (new Query())
        ->select('TABLE_NAME')
        ->from('information_schema.COLUMNS')
        ->where(['TABLE_SCHEMA' => new \yii\db\Expression('DATABASE()'), 'COLUMN_NAME' => 'deleted_at'])
        ->column();
    $softDeleteTables = array_fill_keys(array_map('strval', $tableRows), true);
} catch (Throwable $e) {
    $softDeleteTables = [];
}

function excludeDeleted($query, string $table, ?string $alias = null)
{
    global $softDeleteTables;
    if (!empty($softDeleteTables[$table])) {
        $column = ($alias !== null && $alias !== '') ? ($alias . '.deleted_at') : 'deleted_at';
        $query->andWhere([$column => null]);
    }
    return $query;
}

function upsertPartner($db, array $src, string $rankCol, int $companyId, int $creatorId, string $now): string
{
    $name = trim((string) ($src['nama'] ?? ''));
    if ($name === '') {
        return 'skipped';
    }

    $existing = excludeDeleted(
        (new Query())->from('partners_partners')->where(['name' => $name]),
        'partners_partners'
    )->one();

    $fields = [
        'contact_text' => trim((string) ($src['telepon'] ?? '')) ?: null,
        'street1' => trim((string) ($src['alamat'] ?? '')) ?: null,
        'tax_id' => trim((string) ($src['npwp'] ?? '')) ?: null,
        'nitku' => trim((string) ($src['nitku'] ?? '')) ?: null,
        'comment' => trim((string) ($src['catatan'] ?? '')) ?: null,
    ];

    if ($existing) {
        $update = [];
        foreach ($fields as $col => $val) {
            if ($val === null || $val === '') {
                continue;
            }
            if ((string) ($existing[$col] ?? '') !== $val) {
                $update[$col] = $val;
            }
        }
        $currentRank = (int) ($existing[$rankCol] ?? 0);
        if ($currentRank < 1) {
            $update[$rankCol] = 1;
        }
        if ($update) {
            $update['updated_at'] = $now;
            $db->createCommand()->update('partners_partners', $update, ['id' => $existing['id']])->execute();
            return 'updated';
        }
        return 'ok';
    }

    $db->createCommand()->insert('partners_partners', [
        'account_type' => 'individual',
        'name' => $name,
        'is_active' => 1,
        'company_id' => $companyId,
        'creator_id' => $creatorId,
        'created_at' => $now,
        'updated_at' => $now,
    ] + $fields + [$rankCol => 1])->execute();

    return 'created';
}

function ensureProjectStage($db): int
{
    $rows = excludeDeleted(
        (new Query())->from('projects_project_stages'),
        'projects_project_stages'
    )->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->select(['id', 'name'])->all();
    foreach ($rows as $row) {
        if (preg_match('/in progress/i', (string) $row['name'])) {
            return (int) $row['id'];
        }
    }
    return (int) ($rows[0]['id'] ?? 1);
}

function findOrCreateCustomer($db, string $name, int $companyId, int $creatorId, string $now): ?int
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $existing = excludeDeleted(
        (new Query())->from('partners_partners')->where(['name' => $name]),
        'partners_partners'
    )->select('id')->scalar();
    if ($existing) {
        $db->createCommand()->update(
            'partners_partners',
            ['customer_rank' => new yii\db\Expression('GREATEST(COALESCE(customer_rank, 0), 1)'), 'updated_at' => $now],
            ['id' => (int) $existing]
        )->execute();
        return (int) $existing;
    }
    $db->createCommand()->insert('partners_partners', [
        'account_type' => 'individual',
        'name' => $name,
        'customer_rank' => 1,
        'is_active' => 1,
        'company_id' => $companyId,
        'creator_id' => $creatorId,
        'created_at' => $now,
        'updated_at' => $now,
    ])->execute();
    return (int) $db->getLastInsertID();
}

function finAccountType(array $acc): string
{
    $tipe = strtoupper(trim((string) ($acc['tipe'] ?? '')));
    $sub = strtoupper(trim((string) ($acc['subtipe'] ?? '')));
    $nama = strtoupper(trim((string) ($acc['nama'] ?? '')));
    $peran = strtoupper(trim((string) ($acc['peran'] ?? '')));

    if ($tipe === 'ASET') {
        if ((int) ($acc['is_rekening'] ?? 0) === 1) {
            return 'asset_cash';
        }
        if (str_contains($sub, 'TETAP')) {
            return 'asset_fixed';
        }
        if (str_contains($nama, 'DIBAYAR DIMUKA')) {
            return 'asset_prepayments';
        }
        return 'asset_current';
    }
    if ($tipe === 'LIABILITAS') {
        return str_contains($nama, 'USAHA') ? 'liability_payable' : 'liability_current';
    }
    if ($tipe === 'EKUITAS') {
        return 'equity';
    }
    if ($tipe === 'PENDAPATAN') {
        return 'income';
    }
    if ($tipe === 'BEBAN') {
        if ($sub === 'HPP') {
            return 'expense_direct_cost';
        }
        if ($peran === 'PENYUSUTAN') {
            return 'expense_depreciation';
        }
        return 'expense';
    }
    return 'asset_current';
}

/** Pemetaan kode akun finansial -> kode akun ERP yang sudah ada. */
function financeAccountMap(): array
{
    return [
        '1100' => '101501', // Kas -> Cash
        '1120' => '121000', // Piutang Usaha -> Account Receivable
        '1130' => '110100', // Persediaan -> Stock Valuation
        '1140' => '128000', // Biaya Dibayar Dimuka -> Prepaid Expenses
        '1160' => '121200', // Piutang Karyawan
        '1180' => '132000', // PPN Masukan -> Tax Receivable
        '1200' => '151000', // Peralatan -> Fixed Asset
        '1290' => '151100', // Akumulasi Penyusutan
        '2100' => '211000', // Hutang Usaha -> Account Payable
        '2110' => '252000', // Hutang Pajak -> Tax Payable
        '2111' => '252000', // Hutang PPN -> Tax Payable
        '2120' => '230000', // Hutang Gaji -> Salary Payable
        '2200' => '291000', // Hutang Bank -> Non-current Liabilities
        '3100' => '301000', // Modal Pemilik -> Capital
        '3200' => '999999', // Laba Ditahan -> Undistributed Profits/Losses
        '3300' => '302000', // Prive -> Dividends
        '4100' => '400000', // Pendapatan Barang -> Product Sales
        '4300' => '450000', // Pendapatan Lain -> Other Income
        '5100' => '500000', // HPP -> Cost of Goods Sold
        '6100' => '630000', // Beban Gaji -> Salary Expenses
        '6110' => '612000', // Beban Sewa -> Rent
        '6130' => '613000', // Beban Penyusutan -> Depreciation Expense
        '6140' => '600000', // Beban Pemeliharaan -> Expenses
        '6150' => '600000', // Beban Administrasi -> Expenses
        '6180' => '600000', // Beban Lain -> Expenses
        '6190' => '600000', // Beban Kerugian -> Expenses
    ];
}

function ensureFinanceAccount($db, array $acc, bool $createIfMissing, array &$cache, array &$stats, string $now): ?int
{
    global $companyId, $creatorId;

    $finId = (int) $acc['id'];
    if (isset($cache[$finId])) {
        return $cache[$finId];
    }
    if ((int) ($acc['is_rekening'] ?? 0) !== 1 && !$createIfMissing) {
        return null;
    }

    $kode = trim((string) ($acc['kode'] ?? ''));
    $nama = trim((string) ($acc['nama'] ?? ''));
    $map = financeAccountMap();

    $erpCode = $map[$kode] ?? null;
    if ($erpCode !== null) {
        $row = excludeDeleted(
            (new Query())->from('accounts_accounts')->where(['code' => $erpCode]),
            'accounts_accounts'
        )->select('id')->one();
        if ($row) {
            $cache[$finId] = (int) $row['id'];
            return (int) $row['id'];
        }
    }

    $row = excludeDeleted(
        (new Query())->from('accounts_accounts')->where(['code' => $kode]),
        'accounts_accounts'
    )->select('id')->one();
    if ($row) {
        $cache[$finId] = (int) $row['id'];
        return (int) $row['id'];
    }

    $erpType = finAccountType($acc);
    $row = excludeDeleted(
        (new Query())->from('accounts_accounts')->where(['name' => $nama, 'account_type' => $erpType]),
        'accounts_accounts'
    )->select('id')->one();
    if ($row) {
        $cache[$finId] = (int) $row['id'];
        return (int) $row['id'];
    }

    if (!$createIfMissing && (int) ($acc['is_rekening'] ?? 0) !== 1) {
        return null;
    }

    $codeToUse = $kode !== '' ? $kode : ('FIN-' . $finId);
    $codeExists = (new Query())->from('accounts_accounts')
        ->where(['code' => $codeToUse])->exists();
    if ($codeExists) {
        $codeToUse = 'FIN-' . $kode;
    }

    $db->createCommand()->insert('accounts_accounts', [
        'account_type' => $erpType,
        'name' => $nama,
        'code' => $codeToUse,
        'note' => 'Import Finansial',
        'deprecated' => 0,
        'reconcile' => 0,
        'non_trade' => 0,
        'creator_id' => $creatorId,
        'created_at' => $now,
        'updated_at' => $now,
    ])->execute();

    $stats['account_created']++;
    $id = (int) $db->getLastInsertID();
    $cache[$finId] = $id;

    return $id;
}

function syncFinanceProduct($db, array $src, int $companyId, int $creatorId, string $now, array &$stats): ?int
{
    $name = trim((string) ($src['nama'] ?? ''));
    if ($name === '') {
        return null;
    }
    $kode = trim((string) ($src['kode'] ?? ''));

    $search = excludeDeleted((new Query())->from('products_products'), 'products_products');
    if ($kode !== '') {
        $search->andWhere(['or', ['name' => $name], ['reference' => $kode]]);
    } else {
        $search->andWhere(['name' => $name]);
    }
    $existing = $search->select('id')->orderBy(['id' => SORT_ASC])->scalar();
    if ($existing) {
        $stats['product_exists']++;
        return (int) $existing;
    }

    $satuan = trim((string) ($src['satuan'] ?? 'Unit'));
    $uomId = 0;
    $uomRows = (new Query())->from('unit_of_measures')->select(['id', 'name'])->orderBy(['id' => SORT_ASC])->all();
    foreach ($uomRows as $uom) {
        $uName = strtolower(trim((string) $uom['name']));
        if ($uName === strtolower($satuan) || ($uName === 'units' && strtolower($satuan) === 'unit')) {
            $uomId = (int) $uom['id'];
            break;
        }
    }
    if ($uomId <= 0) {
        $uomId = (int) ($uomRows[0]['id'] ?? 1);
    }

    $categoryId = (int) (excludeDeleted(
        (new Query())->from('products_categories'),
        'products_categories'
    )->orderBy(['id' => SORT_ASC])->select('id')->scalar() ?: 1);
    $barcode = trim((string) ($src['barcode'] ?? ''));

    $db->createCommand()->insert('products_products', [
        'type' => 'goods',
        'name' => $name,
        'reference' => $kode !== '' ? $kode : null,
        'barcode' => $barcode !== '' ? $barcode : null,
        'price' => round((float) ($src['harga_jual'] ?? 0), 4),
        'cost' => round((float) ($src['harga_beli'] ?? 0), 4),
        'uom_id' => $uomId,
        'uom_po_id' => $uomId,
        'category_id' => $categoryId,
        'company_id' => $companyId,
        'creator_id' => $creatorId,
        'enable_sales' => 1,
        'enable_purchase' => 1,
        'is_storable' => 1,
        'created_at' => $now,
        'updated_at' => $now,
    ])->execute();

    $stats['product_created']++;
    return (int) $db->getLastInsertID();
}

function financeCashAccountId(
    $db,
    array $journal,
    array $journalLines,
    array $finAccounts,
    array $finAccountsByKode,
    array &$accountCache,
    array &$stats,
    string $now
): ?int {
    $meta = json_decode((string) ($journal['tx_meta'] ?? ''), true);
    if (is_array($meta) && !empty($meta['akun_kas'])) {
        $kode = (string) $meta['akun_kas'];
        if (isset($finAccountsByKode[$kode])) {
            $id = ensureFinanceAccount($db, $finAccountsByKode[$kode], true, $accountCache, $stats, $now);
            if ($id) {
                return $id;
            }
        }
    }
    foreach ($journalLines as $line) {
        $accId = (int) ($line['akun_id'] ?? 0);
        if (isset($finAccounts[$accId]) && (int) ($finAccounts[$accId]['is_rekening'] ?? 0) === 1) {
            $id = ensureFinanceAccount($db, $finAccounts[$accId], true, $accountCache, $stats, $now);
            if ($id) {
                return $id;
            }
        }
    }
    return null;
}

function financeExpenseCategory(?array $finAcc): string
{
    if (!$finAcc) {
        return 'operasional';
    }
    $kode = trim((string) ($finAcc['kode'] ?? ''));
    $nama = strtoupper(trim((string) ($finAcc['nama'] ?? '')));
    $tipe = strtoupper(trim((string) ($finAcc['tipe'] ?? '')));

    if ($kode === '1160') {
        return 'pinjaman_karyawan';
    }
    if ($kode === '3300' || str_contains($nama, 'PRIVE') || str_contains($nama, 'PENARIKAN')) {
        return 'penarikan_owner';
    }
    if ($tipe === 'LIABILITAS' && (str_contains($nama, 'PAJAK') || str_starts_with($kode, '211'))) {
        return 'pajak';
    }
    return 'operasional';
}

function syncFinanceTransactions(
    $db,
    array $journals,
    array $detailJournals,
    array $transaksiItems,
    array $pergerakanStok,
    array $finAccounts,
    array $finAccountsByKode,
    array $finProducts,
    array &$productMap,
    int $companyId,
    int $creatorId,
    string $now,
    array &$accountCache,
    array &$stats
): void {
    $itemsByJournal = [];
    foreach ($transaksiItems as $item) {
        $itemsByJournal[(int) $item['jurnal_id']][] = $item;
    }
    $linesByJournal = [];
    foreach ($detailJournals as $line) {
        $linesByJournal[(int) $line['jurnal_id']][] = $line;
    }
    $stockOutHpp = [];
    foreach ($pergerakanStok as $move) {
        if (strtoupper((string) ($move['jenis'] ?? '')) === 'KELUAR') {
            $stockOutHpp[(int) $move['jurnal_id']][(int) $move['produk_id']] = (float) ($move['harga'] ?? 0);
        }
    }

    $ops = [];
    foreach ($journals as $j) {
        $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
        if ($type === 'PEMASUKAN' || $type === 'PENGELUARAN') {
            $ops[] = $j;
        } elseif ($type !== 'SALDO_AWAL_AKUN' && $type !== 'SALDO_AWAL') {
            $stats['journal_skipped']++;
        }
    }
    usort($ops, function ($a, $b) {
        $dateCmp = strcmp((string) ($a['tanggal'] ?? ''), (string) ($b['tanggal'] ?? ''));
        if ($dateCmp !== 0) {
            return $dateCmp;
        }
        $ta = strtoupper(trim((string) ($a['tipe_tx'] ?? '')));
        $tb = strtoupper(trim((string) ($b['tipe_tx'] ?? '')));
        if ($ta !== $tb) {
            return $ta === 'PENGELUARAN' ? -1 : 1;
        }
        return (int) $a['id'] <=> (int) $b['id'];
    });

    foreach ($ops as $j) {
        $jid = (int) $j['id'];
        $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
        $date = trim((string) ($j['tanggal'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }
        $description = trim((string) ($j['keterangan'] ?? ''));
        $party = trim((string) ($j['pihak'] ?? ''));
        $nomor = trim((string) ($j['nomor_tx'] ?? ''));
        $meta = json_decode((string) ($j['tx_meta'] ?? ''), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $journalLines = $linesByJournal[$jid] ?? [];
        $items = $itemsByJournal[$jid] ?? [];
        $cashAccountId = financeCashAccountId(
            $db, $j, $journalLines, $finAccounts, $finAccountsByKode, $accountCache, $stats, $now
        );

        if ($type === 'PEMASUKAN') {
            $saleItems = [];
            $gross = 0.0;
            foreach ($items as $item) {
                $finProductId = isset($item['produk_id']) && $item['produk_id'] !== '' ? (int) $item['produk_id'] : null;
                $erpProductId = $finProductId !== null ? ($productMap[$finProductId] ?? null) : null;
                $name = trim((string) ($item['deskripsi'] ?? ''));
                if ($name === '' && $finProductId !== null && isset($finProducts[$finProductId])) {
                    $name = (string) $finProducts[$finProductId]['nama'];
                }
                $qty = (float) ($item['qty'] ?? 0);
                $price = (float) ($item['harga'] ?? 0);
                $discountItem = (float) ($item['diskon'] ?? 0);
                $subtotal = (float) ($item['subtotal'] ?? max(0.0, $qty * $price - $discountItem));
                $gross += $subtotal;

                $hppUnit = 0.0;
                if ($erpProductId !== null) {
                    if (isset($stockOutHpp[$jid][$finProductId])) {
                        $hppUnit = (float) $stockOutHpp[$jid][$finProductId];
                    } elseif ($finProductId !== null && isset($finProducts[$finProductId])) {
                        $hppUnit = (float) ($finProducts[$finProductId]['harga_beli'] ?? 0);
                    }
                }
                $saleItems[] = [
                    'product_id' => $erpProductId,
                    'name' => $name,
                    'qty' => $qty,
                    'price_unit' => $price,
                    'discount' => $discountItem,
                    'hpp_unit' => $hppUnit,
                ];
            }
            if ($saleItems === []) {
                $stats['transaction_skipped']++;
                continue;
            }

            $discount = (float) ($meta['diskon'] ?? 0);
            $shipping = (float) ($meta['ongkir'] ?? 0);
            $transactionFee = (float) ($meta['biaya'] ?? 0);
            $marketplaceFee = (float) ($meta['biaya_mp'] ?? 0);
            $total = round(max(0.0, $gross - $discount + $shipping + $transactionFee), 4);
            $paid = isset($meta['uang_masuk']) ? (float) $meta['uang_masuk'] : $total;
            $paid = round(min($total, max(0.0, $paid)), 4);

            $dupe = excludeDeleted(
                (new Query())->from('sales_entries')->where(['date' => $date, 'description' => $description]),
                'sales_entries'
            )->andWhere(['between', 'total', $total - 0.01, $total + 0.01]);
            if ($party !== '') {
                $dupe->andWhere(['customer_name' => $party]);
            }
            if ($dupe->exists()) {
                $stats['transaction_skipped']++;
                continue;
            }
            if (!$cashAccountId) {
                throw new RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
            }

            (new \app\components\SalesEntryService())->create([
                'company_id' => $companyId,
                'date' => $date,
                'description' => $description !== '' ? $description : 'Penjualan (import Finansial)',
                'customer_name' => $party,
                'save_customer' => true,
                'due_date' => $meta['jt'] ?? null,
                'discount' => $discount,
                'shipping' => $shipping,
                'transaction_fee' => $transactionFee,
                'marketplace_fee' => $marketplaceFee,
                'cash_account_id' => $cashAccountId,
                'paid_amount' => $paid,
                'items' => $saleItems,
            ]);
            $stats['sale_created']++;
            continue;
        }

        // PENGELUARAN: pembelian stok bila ada item berproduk/arah MASUK; selain itu pengeluaran.
        $isPurchase = false;
        foreach ($items as $item) {
            if (!empty($item['produk_id']) || strtoupper((string) ($item['arah'] ?? '')) === 'MASUK') {
                $isPurchase = true;
                break;
            }
        }

        if ($isPurchase) {
            $purchaseItems = [];
            $total = 0.0;
            foreach ($items as $item) {
                $finProductId = isset($item['produk_id']) && $item['produk_id'] !== '' ? (int) $item['produk_id'] : null;
                $erpProductId = $finProductId !== null ? ($productMap[$finProductId] ?? null) : null;
                $name = trim((string) ($item['deskripsi'] ?? ''));
                if ($name === '' && $finProductId !== null && isset($finProducts[$finProductId])) {
                    $name = (string) $finProducts[$finProductId]['nama'];
                }
                $qty = (float) ($item['qty'] ?? 0);
                $price = (float) ($item['harga'] ?? 0);
                $subtotal = (float) ($item['subtotal'] ?? ($qty * $price));
                $total += $subtotal;
                $unit = trim((string) ($item['satuan'] ?? ''));
                if ($unit === '' && $finProductId !== null && isset($finProducts[$finProductId])) {
                    $unit = trim((string) ($finProducts[$finProductId]['satuan'] ?? ''));
                }
                $purchaseItems[] = [
                    'product_id' => $erpProductId,
                    'name' => $name,
                    'unit' => $unit !== '' ? $unit : 'Unit',
                    'qty' => $qty,
                    'price_unit' => $price,
                ];
            }
            if ($purchaseItems === []) {
                $stats['transaction_skipped']++;
                continue;
            }
            $total = round($total, 2);
            $paid = isset($meta['uang_keluar']) ? (float) $meta['uang_keluar'] : $total;
            $paid = round(min($total, max(0.0, $paid)), 4);
            $reference = $nomor !== '' ? $nomor : trim((string) ($j['referensi'] ?? ''));

            $dupe = excludeDeleted(
                (new Query())->from('purchases_entries')->where(['date' => $date]),
                'purchases_entries'
            )->andWhere(['between', 'total', $total - 0.01, $total + 0.01]);
            if ($reference !== '') {
                $dupe->andWhere(['reference' => $reference]);
            } else {
                $dupe->andWhere(['description' => $description]);
            }
            if ($dupe->exists()) {
                $stats['transaction_skipped']++;
                continue;
            }
            if (!$cashAccountId) {
                throw new RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
            }

            (new \app\components\PurchaseEntryService())->create([
                'company_id' => $companyId,
                'category' => 'bahan_baku',
                'date' => $date,
                'vendor_name' => $party,
                'save_vendor' => true,
                'description' => $description,
                'reference' => $reference,
                'cash_mode' => 'single',
                'cash_account_id' => $cashAccountId,
                'paid_amount' => $paid,
                'total' => $total,
                'due_date' => $meta['jt'] ?? null,
                'items' => $purchaseItems,
            ]);
            $stats['purchase_created']++;
            continue;
        }

        // Pengeluaran operasional / pajak / prive / pinjaman karyawan.
        $debitKode = trim((string) ($meta['akun_debit'] ?? ''));
        $finDebit = $debitKode !== '' && isset($finAccountsByKode[$debitKode]) ? $finAccountsByKode[$debitKode] : null;
        if (!$finDebit) {
            foreach ($journalLines as $line) {
                $debit = (float) ($line['debit'] ?? 0);
                $accId = (int) ($line['akun_id'] ?? 0);
                if ($debit > 0 && isset($finAccounts[$accId]) && (int) ($finAccounts[$accId]['is_rekening'] ?? 0) !== 1) {
                    $finDebit = $finAccounts[$accId];
                    break;
                }
            }
        }
        if (!$finDebit) {
            $stats['transaction_skipped']++;
            continue;
        }
        $erpExpenseAccountId = ensureFinanceAccount($db, $finDebit, true, $accountCache, $stats, $now);
        if (!$erpExpenseAccountId) {
            $stats['transaction_skipped']++;
            continue;
        }

        $total = 0.0;
        foreach ($items as $item) {
            $total += (float) ($item['subtotal'] ?? ((float) ($item['qty'] ?? 0) * (float) ($item['harga'] ?? 0)));
        }
        if ($total <= 0) {
            foreach ($journalLines as $line) {
                if ((float) ($line['debit'] ?? 0) > 0) {
                    $accId = (int) ($line['akun_id'] ?? 0);
                    if (isset($finAccounts[$accId]) && (int) ($finAccounts[$accId]['is_rekening'] ?? 0) !== 1) {
                        $total += (float) $line['debit'];
                    }
                }
            }
        }
        $total = round($total, 2);
        if ($total <= 0) {
            $stats['transaction_skipped']++;
            continue;
        }
        $paid = isset($meta['uang_keluar']) ? (float) $meta['uang_keluar'] : $total;
        $paid = round(min($total, max(0.0, $paid)), 4);
        $category = financeExpenseCategory($finDebit);

        $dupe = excludeDeleted(
            (new Query())->from('expenses_expenses')->where([
                'date' => $date,
                'description' => $description,
                'account_id' => $erpExpenseAccountId,
            ]),
            'expenses_expenses'
        )->andWhere(['between', 'amount', $total - 0.01, $total + 0.01]);
        if ($dupe->exists()) {
            $stats['transaction_skipped']++;
            continue;
        }
        if ($paid > 0 && !$cashAccountId) {
            throw new RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
        }

        (new \app\components\DirectExpenseService())->create([
            'company_id' => $companyId,
            'category' => $category,
            'date' => $date,
            'description' => $description,
            'vendor_name' => $party,
            'save_vendor' => $party !== '',
            'cash_mode' => 'single',
            'cash_account_id' => $cashAccountId,
            'paid_amount' => $paid,
            'total' => $total,
            'account_id' => $erpExpenseAccountId,
            'due_date' => $meta['jt'] ?? null,
        ]);
        $stats['expense_created']++;
    }
}

$transaction = $db->beginTransaction();
try {
    // 1. Customer & Vendor -> Partners
    foreach ($customers as $row) {
        $res = upsertPartner($db, $row, 'customer_rank', $companyId, $creatorId, $now);
        if ($res === 'created') {
            $stats['customer_created']++;
        } elseif ($res === 'updated') {
            $stats['customer_updated']++;
        } else {
            $stats['partner_skipped']++;
        }
    }
    foreach ($vendors as $row) {
        $res = upsertPartner($db, $row, 'supplier_rank', $companyId, $creatorId, $now);
        if ($res === 'created') {
            $stats['vendor_created']++;
        } elseif ($res === 'updated') {
            $stats['vendor_updated']++;
        } else {
            $stats['partner_skipped']++;
        }
    }

    // 2. Proyek -> Projects
    $stageId = ensureProjectStage($db);
    foreach ($projects as $row) {
        $code = trim((string) ($row['kode'] ?? ''));
        $name = trim((string) ($row['nama'] ?? ''));
        if ($code === '' || $name === '') {
            continue;
        }
        $partnerId = findOrCreateCustomer($db, (string) ($row['pelanggan'] ?? ''), $companyId, $creatorId, $now);
        $status = strtoupper(trim((string) ($row['status'] ?? 'AKTIF')));
        $isActive = !in_array($status, ['SELESAI', 'BATAL', 'CANCELLED', 'DONE'], true);

        $existing = excludeDeleted(
            (new Query())->from('projects_projects')->where(['code' => $code]),
            'projects_projects'
        )->one();

        $payload = [
            'name' => $name,
            'partner_id' => $partnerId,
            'contract_value' => round((float) ($row['nilai_kontrak'] ?? 0), 4),
            'budget_amount' => round((float) ($row['anggaran_biaya'] ?? 0), 4),
            'start_date' => ($row['tanggal_mulai'] ?? '') ?: null,
            'end_date' => ($row['target_selesai'] ?? '') ?: null,
            'description' => trim((string) ($row['catatan'] ?? '')) ?: null,
            'is_active' => $isActive ? 1 : 0,
            'updated_at' => $now,
        ];

        if ($existing) {
            $db->createCommand()->update('projects_projects', $payload, ['id' => $existing['id']])->execute();
            $stats['project_updated']++;
        } else {
            $db->createCommand()->insert('projects_projects', $payload + [
                'code' => $code,
                'visibility' => 'internal',
                'stage_id' => $stageId,
                'allow_timesheets' => 1,
                'allow_milestones' => 0,
                'allow_task_dependencies' => 0,
                'company_id' => $companyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
            ])->execute();
            $stats['project_created']++;
        }
    }

    // 3. Rekening kas/bank (is_rekening=1) -> Accounts ERP
    if (!$noOpening) {
        foreach ($accounts as $acc) {
            if ((int) ($acc['is_rekening'] ?? 0) === 1) {
                ensureFinanceAccount($db, $acc, true, $accountCache, $stats, $now);
                $stats['account_mapped']++;
            }
        }

        // 4. Jurnal saldo awal -> Move + Lines (posted)
        $generalJournalId = excludeDeleted(
            (new Query())->from('accounts_journals')->where(['type' => 'general']),
            'accounts_journals'
        )->orderBy(['id' => SORT_ASC])->select('id')->scalar();
        if (!$generalJournalId) {
            throw new RuntimeException('Jurnal umum (type=general) tidak ditemukan di ERP.');
        }
        $generalJournalId = (int) $generalJournalId;

        $linesByJournal = [];
        foreach ($detailJournals as $line) {
            $linesByJournal[(int) $line['jurnal_id']][] = $line;
        }

        foreach ($journals as $j) {
            $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
            if ($type !== 'SALDO_AWAL_AKUN' && $type !== 'SALDO_AWAL') {
                continue;
            }

            $jid = (int) $j['id'];
            $reference = 'FIN-OPEN:' . $jid;
            $already = excludeDeleted(
                (new Query())->from('accounts_account_moves')->where(['reference' => $reference]),
                'accounts_account_moves'
            )->exists();
            if ($already) {
                $stats['opening_skipped']++;
                continue;
            }

            $sourceLines = $linesByJournal[$jid] ?? [];
            $prepared = [];
            $totalDebit = 0.0;
            $totalCredit = 0.0;
            foreach ($sourceLines as $line) {
                $accId = (int) $line['akun_id'];
                if (!isset($finAccounts[$accId])) {
                    continue;
                }
                $erpAccountId = ensureFinanceAccount($db, $finAccounts[$accId], true, $accountCache, $stats, $now);
                if (!$erpAccountId) {
                    continue;
                }
                $debit = round((float) ($line['debit'] ?? 0), 2);
                $credit = round((float) ($line['kredit'] ?? 0), 2);
                if ($debit == 0.0 && $credit == 0.0) {
                    continue;
                }
                $totalDebit += $debit;
                $totalCredit += $credit;
                $prepared[] = [
                    'account_id' => $erpAccountId,
                    'name' => $finAccounts[$accId]['nama'] ?? null,
                    'debit' => $debit,
                    'credit' => $credit,
                ];
            }

            if (count($prepared) < 2 || abs(round($totalDebit - $totalCredit, 2)) > 0.009) {
                $stats['journal_skipped']++;
                continue;
            }

            $date = trim((string) ($j['tanggal'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $date = date('Y-m-d');
            }
            $moveName = trim((string) ($j['keterangan'] ?? '')) ?: 'Saldo Awal';
            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $generalJournalId,
                'name' => $moveName,
                'reference' => $reference,
                'state' => 'posted',
                'move_type' => 'entry',
                'date' => $date,
                'invoice_date' => $date,
                'company_id' => $companyId,
                'currency_id' => $companyCurrencyId,
                'creator_id' => $creatorId,
                'amount_untaxed' => round($totalDebit, 2),
                'amount_total' => round($totalDebit, 2),
                'amount_residual' => 0,
                'amount_residual_signed' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $moveId = (int) $db->getLastInsertID();

            foreach ($prepared as $line) {
                $balance = round($line['debit'] - $line['credit'], 2);
                $db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'journal_id' => $generalJournalId,
                    'account_id' => $line['account_id'],
                    'name' => $line['name'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'currency_id' => $companyCurrencyId,
                    'company_currency_id' => $companyCurrencyId,
                    'parent_state' => 'posted',
                    'date' => $date,
                    'company_id' => $companyId,
                    'creator_id' => $creatorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
                $stats['opening_lines']++;
            }
            $stats['opening_created']++;
        }
    }

    if ($syncTransactions) {
        foreach ($productsSrc as $p) {
            $erpId = syncFinanceProduct($db, $p, $companyId, $creatorId, $now, $stats);
            if ($erpId) {
                $productMap[(int) $p['id']] = $erpId;
            }
        }
    }

    $transaction->commit();
} catch (Throwable $e) {
    $transaction->rollBack();
    fwrite(STDERR, 'Gagal import: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($syncTransactions) {
    try {
        syncFinanceTransactions(
            $db,
            $journals,
            $detailJournals,
            $transaksiItems,
            $pergerakanStok,
            $finAccounts,
            $finAccountsByKode,
            $finProducts,
            $productMap,
            $companyId,
            $creatorId,
            $now,
            $accountCache,
            $stats
        );
    } catch (Throwable $e) {
        fwrite(STDERR, 'Gagal import transaksi: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

echo "Import/sync selesai.\n";
foreach ($stats as $key => $value) {
    echo "  {$key}: {$value}\n";
}
if ($otherJournals > 0 && !$syncTransactions) {
    echo "  catatan: {$otherJournals} jurnal operasional dilewati (--no-opening / --no-transactions).\n";
}
