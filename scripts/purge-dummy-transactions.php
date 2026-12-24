<?php
/**
 * Hapus data dummy transaksi (Sales Order, Purchase Order, Expenses) yang
 * tanggalnya SEBELUM tanggal tertentu.
 *
 * Default: SOFT DELETE (isi `deleted_at`, bisa dipulihkan lewat API /restore).
 * `--hard`: hapus permanen beserta turunannya (baris, invoice/jurnal, tautan
 * stok, pembayaran). Baris master tidak disentuh.
 *
 * Pemakaian (lokal atau di dalam container API):
 *   php scripts/purge-dummy-transactions.php                    # lihat rencana
 *   php scripts/purge-dummy-transactions.php --yes              # soft delete
 *   php scripts/purge-dummy-transactions.php --yes --hard       # hapus permanen
 *   php scripts/purge-dummy-transactions.php --before=2026-12-21 --yes
 *   php scripts/purge-dummy-transactions.php --yes --only=sales_orders,purchases_orders,expenses_expenses
 *
 * Opsi koneksi (default dari env AUREUS_DB_*, lalu default lokal):
 *   --host=127.0.0.1 --port=3307 --db=erp --user=root --pass=rahasia
 *
 * ⚠️  Backup dulu sebelum --hard:
 *   docker exec itrust-db sh -c 'MYSQL_PWD=PASS mysqldump -uroot erp' > backup-erp.sql
 *
 * Catatan tanggal:
 *   sales_orders.date_order      (DATE)     < before
 *   purchases_orders.ordered_at  (DATETIME) < before 00:00:00
 *   expenses_expenses.date       (DATE)     < before
 * Contoh: --before=2026-12-21 menghapus semua yang bertanggal s.d. 20 Des 2026.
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
$withFunds = isset($opts['with-funds']);
$before = normaliseDate((string) ($opts['before'] ?? '2026-12-21'));

$onlyList = isset($opts['only'])
    ? array_values(array_filter(array_map('trim', explode(',', (string) $opts['only']))))
    : null;

/** @var array<string,array{date:string,label:string}> */
$targets = [
    'sales_orders' => ['date' => 'date_order', 'label' => 'Penjualan', 'kind' => 'date'],
    'purchases_orders' => ['date' => 'ordered_at', 'label' => 'Pembelian', 'kind' => 'datetime'],
    'expenses_expenses' => ['date' => 'date', 'label' => 'Pengeluaran', 'kind' => 'date'],
];
if ($onlyList !== null) {
    $targets = array_intersect_key($targets, array_flip($onlyList));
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

$beforeDate = $before;
$beforeDateTime = $before . ' 00:00:00';

echo "Target : {$host}:{$port} / {$dbName}\n";
echo "Batas  : sebelum {$beforeDate} (eksklusif)\n";
echo "Mode   : " . ($hard ? 'HARD DELETE (permanen)' : 'SOFT DELETE (deleted_at)') . "\n\n";

// ---------------------------------------------------------------- rencana
echo "== Data yang cocok ==\n";
$counts = [];
$samples = [];
foreach ($targets as $table => $cfg) {
    if (!tableExists($pdo, $table)) {
        echo "  - {$table}: tabel tidak ada (dilewati)\n";
        continue;
    }
    $col = $cfg['date'];
    $cond = "`{$col}` < ?";
    $bind = [$cfg['kind'] === 'datetime' ? $beforeDateTime : $beforeDate];

    $where = "{$cond}";
    if (!$hard && columnExists($pdo, $table, 'deleted_at')) {
        $where .= ' AND `deleted_at` IS NULL';
    }

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
    $stmt->execute($bind);
    $count = (int) $stmt->fetchColumn();
    $counts[$table] = $count;

    $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE {$where} ORDER BY id LIMIT 5");
    $stmt->execute($bind);
    $samples[$table] = $stmt->fetchAll(PDO::FETCH_COLUMN);

    printf("  %-20s %-12s %d baris%s\n",
        $table,
        $cfg['label'],
        $count,
        $samples[$table] ? ' (contoh id: ' . implode(',', $samples[$table]) . ')' : ''
    );
}

$total = array_sum($counts);

if ($total === 0) {
    echo "\nTidak ada data yang perlu dihapus.\n";
    exit(0);
}

if (!$execute) {
    echo "\nDRY-RUN — belum ada yang diubah. Jalankan ulang dengan --yes untuk mengeksekusi.\n";
    exit(0);
}

// ---------------------------------------------------------------- eksekusi
echo "\n== Eksekusi (" . ($hard ? 'HARD' : 'SOFT') . " delete) ==\n";

try {
    if (!$hard) {
        foreach ($targets as $table => $cfg) {
            if (!tableExists($pdo, $table)) {
                continue;
            }
            $bound = $cfg['kind'] === 'datetime' ? $beforeDateTime : $beforeDate;
            $where = "`{$cfg['date']}` < :before";
            if (!columnExists($pdo, $table, 'deleted_at')) {
                echo "  ! {$table}: kolom deleted_at tidak ada — jalankan migrate-soft-delete.sql dulu\n";
                continue;
            }
            $where .= ' AND `deleted_at` IS NULL';
            $stmt = $pdo->prepare("UPDATE `{$table}` SET `deleted_at` = NOW() WHERE {$where}");
            $stmt->execute([':before' => $bound]);
            $n = isset($counts[$table]) ? $counts[$table] : 0;
            echo "  ✓ {$table}: {$n} baris di-soft-delete\n";

            if (in_array($table, ['sales_orders', 'purchases_orders'], true)) {
                $docs = softDeleteLinkedMoves($pdo, $table, $bound);
                if ($docs > 0) {
                    echo "    ↳ {$docs} dokumen/jurnal terkait ikut di-soft-delete\n";
                }
            }
        }
    } else {
        $pdo->beginTransaction();

        // --- Sales Orders -------------------------------------------------
        if (!empty($counts['sales_orders'])) {
            $ids = idsOf($pdo, 'sales_orders', 'date_order', $beforeDate);
            hardDeleteSalesOrders($pdo, $ids);
            echo "  ✓ sales_orders: " . count($ids) . " order dihapus permanen\n";
        }

        // --- Purchase Orders ---------------------------------------------
        if (!empty($counts['purchases_orders'])) {
            $ids = idsOf($pdo, 'purchases_orders', 'ordered_at', $beforeDateTime);
            hardDeletePurchaseOrders($pdo, $ids);
            echo "  ✓ purchases_orders: " . count($ids) . " order dihapus permanen\n";
        }

        // --- Expenses -----------------------------------------------------
        if (!empty($counts['expenses_expenses'])) {
            $ids = idsOf($pdo, 'expenses_expenses', 'date', $beforeDate);
            hardDeleteExpenses($pdo, $ids, $withFunds);
            echo "  ✓ expenses_expenses: " . count($ids) . " pengeluaran dihapus permanen\n";
        }

        $pdo->commit();
    }
} catch (\Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "\nGAGAL: " . $e->getMessage() . "\n");
    echo "Semua perubahan dibatalkan (rollback).\n";
    exit(1);
}

// ---------------------------------------------------------------- verifikasi
echo "\n== Sisa data yang cocok (harus 0) ==\n";
$remaining = 0;
foreach ($targets as $table => $cfg) {
    if (!tableExists($pdo, $table)) {
        continue;
    }
    $col = $cfg['date'];
    $bound = $cfg['kind'] === 'datetime' ? $beforeDateTime : $beforeDate;
    $where = "`{$col}` < ?";
    if (!$hard && columnExists($pdo, $table, 'deleted_at')) {
        $where .= ' AND `deleted_at` IS NULL';
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE {$where}");
    $stmt->execute([$bound]);
    $left = (int) $stmt->fetchColumn();
    $remaining += $left;
    printf("  %-20s %d\n", $table, $left);
}

echo "\nSELESAI. " . ($hard ? 'Data dihapus permanen.' : 'Data di-soft-delete (bisa dipulihkan lewat POST /restore).') . "\n";
exit($remaining === 0 ? 0 : 1);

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

function normaliseDate(string $value): string
{
    $dt = \DateTimeImmutable::createFromFormat('Y-m-d', trim($value));
    if (!$dt || $dt->format('Y-m-d') !== trim($value)) {
        fwrite(STDERR, "Format --before harus YYYY-MM-DD, mis. 2026-12-21\n");
        exit(1);
    }
    return $dt->format('Y-m-d');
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

/** Ambil semua id yang `column` < `bound`. */
function idsOf(PDO $pdo, string $table, string $column, string $bound): array
{
    $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE `{$column}` < ? ORDER BY id");
    $stmt->execute([$bound]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function scalarList(PDO $pdo, string $sql, array $params = []): array
{
    if ($params !== []) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Soft-delete invoice/bill + baris jurnal terkait order yang cocok tanggal.
 * Mengembalikan jumlah jurnal (moves) yang ikut ditandai.
 */
function softDeleteLinkedMoves(PDO $pdo, string $orderTable, string $bound): int
{
    $map = [
        'sales_orders' => ['sales_order_invoices', 'order_id', 'move_id', 'date_order'],
        'purchases_orders' => ['purchases_order_account_moves', 'order_id', 'move_id', 'ordered_at'],
    ];
    $cfg = $map[$orderTable] ?? null;
    if ($cfg === null) {
        return 0;
    }
    [$pivot, $orderCol, $moveCol, $dateCol] = $cfg;

    if (!tableExists($pdo, $pivot)) {
        return 0;
    }
    $orderIds = scalarList($pdo, "SELECT id FROM `{$orderTable}` WHERE `{$dateCol}` < ?", [$bound]);
    if ($orderIds === []) {
        return 0;
    }

    $moves = scalarList(
        $pdo,
        "SELECT `{$moveCol}` FROM `{$pivot}` WHERE `{$orderCol}` IN (" . placeholders($orderIds) . ')',
        $orderIds
    );
    $moves = array_values(array_unique(array_filter(array_map('intval', $moves))));
    if ($moves === []) {
        return 0;
    }

    for ($i = 0; $i < 2; $i++) {
        if (!tableExists($pdo, 'accounts_accounts_move_payment') || !tableExists($pdo, 'accounts_account_payments')) {
            break;
        }
        $paymentIds = scalarList(
            $pdo,
            'SELECT payment_id FROM accounts_accounts_move_payment WHERE invoice_id IN (' . placeholders($moves) . ')',
            $moves
        );
        if ($paymentIds === []) {
            break;
        }
        $payMoves = scalarList(
            $pdo,
            'SELECT move_id FROM accounts_account_payments WHERE id IN (' . placeholders($paymentIds) . ')',
            $paymentIds
        );
        $merged = array_values(array_unique(array_merge($moves, array_map('intval', $payMoves))));
        if (count($merged) === count($moves)) {
            break;
        }
        $moves = $merged;
    }

    $count = 0;
    if (columnExists($pdo, 'accounts_account_moves', 'deleted_at')) {
        $stmt = $pdo->prepare('UPDATE accounts_account_moves SET deleted_at = NOW() WHERE deleted_at IS NULL AND id IN (' . placeholders($moves) . ')');
        $stmt->execute($moves);
        $count += $stmt->rowCount();
    }
    if (columnExists($pdo, 'accounts_account_move_lines', 'deleted_at')) {
        $stmt = $pdo->prepare('UPDATE accounts_account_move_lines SET deleted_at = NOW() WHERE deleted_at IS NULL AND move_id IN (' . placeholders($moves) . ')');
        $stmt->execute($moves);
    }

    return $count;
}

/** Hapus order + invoice/jurnal + tautan stok yang terkait. */
function hardDeleteSalesOrders(PDO $pdo, array $orderIds): void
{
    if ($orderIds === []) {
        return;
    }
    $inOrders = placeholders($orderIds);

    $lineIds = scalarList($pdo, "SELECT id FROM sales_order_lines WHERE order_id IN ({$inOrders})", $orderIds);
    $moveIds = scalarList($pdo, "SELECT move_id FROM sales_order_invoices WHERE order_id IN ({$inOrders})", $orderIds);

    if ($lineIds !== []) {
        $pdo->prepare('UPDATE inventories_moves SET sale_order_line_id = NULL WHERE sale_order_line_id IN (' . placeholders($lineIds) . ')')
            ->execute($lineIds);
    }
    // inventories_operations.sale_order_id / inventories_procurement_groups.sale_order_id
    if (columnExists($pdo, 'inventories_operations', 'sale_order_id')) {
        $pdo->prepare('UPDATE inventories_operations SET sale_order_id = NULL WHERE sale_order_id IN (' . placeholders($orderIds) . ')')
            ->execute($orderIds);
    }
    if (columnExists($pdo, 'inventories_procurement_groups', 'sale_order_id')) {
        $pdo->prepare('UPDATE inventories_procurement_groups SET sale_order_id = NULL WHERE sale_order_id IN (' . placeholders($orderIds) . ')')
            ->execute($orderIds);
    }

    deleteAccountMoves($pdo, $moveIds);

    $pdo->prepare('DELETE FROM sales_orders WHERE id IN (' . placeholders($orderIds) . ')')->execute($orderIds);
}

function hardDeletePurchaseOrders(PDO $pdo, array $orderIds): void
{
    if ($orderIds === []) {
        return;
    }
    $inOrders = placeholders($orderIds);

    $lineIds = scalarList($pdo, "SELECT id FROM purchases_order_lines WHERE order_id IN ({$inOrders})", $orderIds);
    $moveIds = scalarList($pdo, "SELECT move_id FROM purchases_order_account_moves WHERE order_id IN ({$inOrders})", $orderIds);

    if ($lineIds !== []) {
        $pdo->prepare('UPDATE inventories_moves SET purchase_order_line_id = NULL WHERE purchase_order_line_id IN (' . placeholders($lineIds) . ')')
            ->execute($lineIds);
    }

    deleteAccountMoves($pdo, $moveIds);

    $pdo->prepare('DELETE FROM purchases_orders WHERE id IN (' . placeholders($orderIds) . ')')->execute($orderIds);
}

/**
 * Hapus jurnal (accounts_account_moves) + baris + rekonsiliasi + pembayaran
 * yang menempel padanya. Aman bila daftar kosong.
 */
function deleteAccountMoves(PDO $pdo, array $moveIds): void
{
    if ($moveIds === []) {
        return;
    }

    // Kumpulkan payment yang terkait invoice (accounts_accounts_move_payment),
    // lalu move milik payment tsb ikut dihapus (bukan ditinggal sebagai orphan).
    $allMoves = $moveIds;
    for ($i = 0; $i < 2; $i++) {
        $inMoves = placeholders($allMoves);
        $paymentIds = scalarList($pdo, "SELECT payment_id FROM accounts_accounts_move_payment WHERE invoice_id IN ({$inMoves})", $allMoves);
        if ($paymentIds === []) {
            break;
        }
        $payMoves = scalarList($pdo, 'SELECT move_id FROM accounts_account_payments WHERE id IN (' . placeholders($paymentIds) . ')', $paymentIds);
        $new = array_values(array_diff(array_unique(array_merge($allMoves, $payMoves)), $allMoves));
        if ($new === []) {
            break;
        }
        $allMoves = array_values(array_unique(array_merge($allMoves, $payMoves)));
    }

    $paymentIds = scalarList($pdo, 'SELECT id FROM accounts_account_payments WHERE move_id IN (' . placeholders($allMoves) . ')', $allMoves);

    $lineIds = scalarList($pdo, 'SELECT id FROM accounts_account_move_lines WHERE move_id IN (' . placeholders($allMoves) . ')', $allMoves);
    if ($lineIds !== []) {
        $inLines = placeholders($lineIds);
        $pdo->prepare("DELETE FROM accounts_partial_reconciles WHERE debit_move_id IN ({$inLines}) OR credit_move_id IN ({$inLines})")
            ->execute(array_merge($lineIds, $lineIds));
    }

    if ($paymentIds !== []) {
        $inPay = placeholders($paymentIds);
        $pdo->prepare("DELETE FROM accounts_accounts_move_payment WHERE invoice_id IN (" . placeholders($allMoves) . ") OR payment_id IN ({$inPay})")
            ->execute(array_merge($allMoves, $paymentIds));
        $pdo->prepare("DELETE FROM payments_payment_transactions WHERE move_id IN (" . placeholders($allMoves) . ')')
            ->execute($allMoves);
        $pdo->prepare("DELETE FROM accounts_account_payments WHERE id IN ({$inPay})")->execute($paymentIds);
    } else {
        $pdo->prepare("DELETE FROM accounts_accounts_move_payment WHERE invoice_id IN (" . placeholders($allMoves) . ')')->execute($allMoves);
        $pdo->prepare("DELETE FROM payments_payment_transactions WHERE move_id IN (" . placeholders($allMoves) . ')')->execute($allMoves);
    }

    $pdo->prepare("DELETE FROM accounts_account_moves WHERE id IN (" . placeholders($allMoves) . ')')->execute($allMoves);
}

function hardDeleteExpenses(PDO $pdo, array $expenseIds, bool $withFunds): void
{
    if ($expenseIds === []) {
        return;
    }

    $inExp = placeholders($expenseIds);

    if ($withFunds && tableExists($pdo, 'funds_transactions')) {
        // Balikkan efek ledger dana (source_type='expense') sebelum dihapus.
        $stmt = $pdo->prepare("SELECT fund_account_id, direction, amount FROM funds_transactions WHERE source_type = 'expense' AND source_id IN ({$inExp})");
        $stmt->execute($expenseIds);
        $perFund = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $fid = (int) $row['fund_account_id'];
            $amt = (float) $row['amount'];
            $delta = $row['direction'] === 'out' ? $amt : -$amt;
            $perFund[$fid] = ($perFund[$fid] ?? 0) + $delta;
        }
        foreach ($perFund as $fid => $delta) {
            $pdo->prepare('UPDATE funds_accounts SET balance = balance + ?, updated_at = NOW() WHERE id = ?')
                ->execute([$delta, $fid]);
        }
        $pdo->prepare("DELETE FROM funds_transactions WHERE source_type = 'expense' AND source_id IN ({$inExp})")
            ->execute($expenseIds);

        if (tableExists($pdo, 'funds_requests')) {
            $pdo->prepare("UPDATE funds_requests SET state = 'cancelled' WHERE state IN ('draft','submitted','approved') AND id IN (SELECT fund_request_id FROM expenses_expenses WHERE fund_request_id IS NOT NULL AND id IN ({$inExp}))")
                ->execute($expenseIds);
        }
    }

    $pdo->prepare("DELETE FROM expenses_expenses WHERE id IN ({$inExp})")->execute($expenseIds);
}
