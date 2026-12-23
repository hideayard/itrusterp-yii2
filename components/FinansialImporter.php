<?php

namespace app\components;

use Yii;
use yii\db\Expression;
use yii\db\Query;

/**
 * Import & sync database SQLite aplikasi Finansial ke ERP MySQL.
 *
 * Mode:
 *   - insert: tambah data baru; duplikat (nama partner, kode proyek/produk,
 *             akun, jurnal saldo awal, transaksi) dilewati.
 *   - update: perbarui master yang sudah ada (partner, proyek, produk) lalu
 *             tambah data baru. Jurnal/transaksi posted yang sudah ada tetap
 *             dilewati agar tidak dobel.
 */
class FinansialImporter
{
    private $db;
    private int $companyId = 1;
    private int $companyCurrencyId = 1;
    private int $creatorId = 1;
    private string $now = '';
    private string $mode = 'insert';
    private bool $importOpening = true;
    private bool $importTransactions = true;
    private array $softDeleteTables = [];
    private array $accountCache = [];
    private array $finAccounts = [];
    private array $finAccountsByKode = [];
    private array $finProducts = [];
    private array $productMap = [];
    private array $stats = [];

    public function preview(string $file): array
    {
        $src = $this->loadSource($file);

        $opening = 0;
        foreach ($src['journals'] as $j) {
            $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
            if ($type === 'SALDO_AWAL_AKUN' || $type === 'SALDO_AWAL') {
                $opening++;
            }
        }
        $rekening = 0;
        foreach ($src['accounts'] as $a) {
            if ((int) ($a['is_rekening'] ?? 0) === 1) {
                $rekening++;
            }
        }

        return [
            'customer' => count($src['customers']),
            'vendor' => count($src['vendors']),
            'proyek' => count($src['projects']),
            'produk' => count($src['products']),
            'akun' => count($src['accounts']),
            'rekening' => $rekening,
            'jurnal' => count($src['journals']),
            'saldo_awal' => $opening,
            'operasional' => count($src['journals']) - $opening,
            'item_transaksi' => count($src['transaksiItems']),
            'pergerakan_stok' => count($src['pergerakanStok']),
        ];
    }

    public function import(string $file, array $options = []): array
    {
        $this->mode = (string) ($options['mode'] ?? 'insert') === 'update' ? 'update' : 'insert';
        $this->importOpening = ($options['import_opening'] ?? true) !== false;
        $this->importTransactions = ($options['import_transactions'] ?? true) !== false;

        $src = $this->loadSource($file);

        $this->db = Yii::$app->db;
        $this->now = date('Y-m-d H:i:s');
        $this->companyId = (int) ($options['company_id'] ?? ((new Query())->from('companies')->min('id') ?: 1));
        $this->companyCurrencyId = (int) ((new Query())->from('companies')
            ->where(['id' => $this->companyId])->select('currency_id')->scalar() ?: 1);
        $this->creatorId = (int) ($options['creator_id'] ?? ((new Query())->from('users')->min('id') ?: 1));

        $this->stats = [
            'customer_created' => 0, 'customer_updated' => 0,
            'vendor_created' => 0, 'vendor_updated' => 0,
            'partner_skipped' => 0,
            'project_created' => 0, 'project_updated' => 0, 'project_skipped' => 0,
            'product_created' => 0, 'product_updated' => 0, 'product_exists' => 0,
            'account_created' => 0, 'account_mapped' => 0,
            'opening_created' => 0, 'opening_skipped' => 0, 'opening_lines' => 0,
            'purchase_created' => 0, 'sale_created' => 0, 'expense_created' => 0,
            'transaction_skipped' => 0, 'transaction_duplicate' => 0,
            'journal_skipped' => 0,
        ];

        $this->accountCache = [];
        $this->finAccounts = [];
        $this->finAccountsByKode = [];
        foreach ($src['accounts'] as $a) {
            $this->finAccounts[(int) $a['id']] = $a;
            $this->finAccountsByKode[(string) $a['kode']] = $a;
        }
        $this->finProducts = [];
        foreach ($src['products'] as $p) {
            $this->finProducts[(int) $p['id']] = $p;
        }
        $this->productMap = [];
        $this->initSoftDeleteTables();

        $transaction = $this->db->beginTransaction();
        try {
            foreach ($src['customers'] as $row) {
                $res = $this->upsertPartner($row, 'customer_rank');
                if ($res === 'created') {
                    $this->stats['customer_created']++;
                } elseif ($res === 'updated') {
                    $this->stats['customer_updated']++;
                } else {
                    $this->stats['partner_skipped']++;
                }
            }
            foreach ($src['vendors'] as $row) {
                $res = $this->upsertPartner($row, 'supplier_rank');
                if ($res === 'created') {
                    $this->stats['vendor_created']++;
                } elseif ($res === 'updated') {
                    $this->stats['vendor_updated']++;
                } else {
                    $this->stats['partner_skipped']++;
                }
            }

            $stageId = $this->ensureProjectStage();
            foreach ($src['projects'] as $row) {
                $code = trim((string) ($row['kode'] ?? ''));
                $name = trim((string) ($row['nama'] ?? ''));
                if ($code === '' || $name === '') {
                    continue;
                }
                $partnerId = $this->findOrCreateCustomer((string) ($row['pelanggan'] ?? ''));
                $status = strtoupper(trim((string) ($row['status'] ?? 'AKTIF')));
                $isActive = !in_array($status, ['SELESAI', 'BATAL', 'CANCELLED', 'DONE'], true);

                $existing = $this->excludeDeleted(
                    (new Query())->from('projects_projects')->where(['code' => $code]),
                    'projects_projects'
                )->one();
                if ($existing) {
                    if ($this->mode !== 'update') {
                        $this->stats['project_skipped']++;
                        continue;
                    }
                    $this->db->createCommand()->update('projects_projects', [
                        'name' => $name,
                        'partner_id' => $partnerId,
                        'contract_value' => round((float) ($row['nilai_kontrak'] ?? 0), 4),
                        'budget_amount' => round((float) ($row['anggaran_biaya'] ?? 0), 4),
                        'start_date' => ($row['tanggal_mulai'] ?? '') ?: null,
                        'end_date' => ($row['target_selesai'] ?? '') ?: null,
                        'description' => trim((string) ($row['catatan'] ?? '')) ?: null,
                        'is_active' => $isActive ? 1 : 0,
                        'updated_at' => $this->now,
                    ], ['id' => $existing['id']])->execute();
                    $this->stats['project_updated']++;
                } else {
                    $this->db->createCommand()->insert('projects_projects', [
                        'code' => $code,
                        'name' => $name,
                        'partner_id' => $partnerId,
                        'contract_value' => round((float) ($row['nilai_kontrak'] ?? 0), 4),
                        'budget_amount' => round((float) ($row['anggaran_biaya'] ?? 0), 4),
                        'start_date' => ($row['tanggal_mulai'] ?? '') ?: null,
                        'end_date' => ($row['target_selesai'] ?? '') ?: null,
                        'description' => trim((string) ($row['catatan'] ?? '')) ?: null,
                        'visibility' => 'internal',
                        'stage_id' => $stageId,
                        'allow_timesheets' => 1,
                        'allow_milestones' => 0,
                        'allow_task_dependencies' => 0,
                        'is_active' => $isActive ? 1 : 0,
                        'company_id' => $this->companyId,
                        'creator_id' => $this->creatorId,
                        'created_at' => $this->now,
                        'updated_at' => $this->now,
                    ])->execute();
                    $this->stats['project_created']++;
                }
            }

            if ($this->importOpening) {
                foreach ($src['accounts'] as $acc) {
                    if ((int) ($acc['is_rekening'] ?? 0) === 1) {
                        $this->ensureFinanceAccount($acc, true);
                        $this->stats['account_mapped']++;
                    }
                }
                $this->importOpeningBalances($src);
            }

            if ($this->importTransactions) {
                foreach ($src['products'] as $p) {
                    $erpId = $this->syncFinanceProduct($p);
                    if ($erpId) {
                        $this->productMap[(int) $p['id']] = $erpId;
                    }
                }
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        if ($this->importTransactions) {
            $this->syncFinanceTransactions($src);
        }

        return [
            'mode' => $this->mode,
            'stats' => $this->stats,
            'source' => $this->preview($file),
        ];
    }

    private function loadSource(string $file): array
    {
        if (!is_file($file)) {
            throw new ValidationException(['file' => ['File database tidak ditemukan.']]);
        }
        $size = filesize($file);
        if ($size === false || $size <= 0) {
            throw new ValidationException(['file' => ['File database kosong.']]);
        }
        $fh = fopen($file, 'rb');
        $magic = $fh ? fread($fh, 16) : '';
        if ($fh) {
            fclose($fh);
        }
        if ($magic !== "SQLite format 3\0") {
            throw new ValidationException(['file' => ['File bukan database SQLite yang valid.']]);
        }

        try {
            $sqlite = new \PDO('sqlite:' . $file, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\Throwable $e) {
            throw new ValidationException(['file' => ['File SQLite tidak bisa dibuka: ' . $e->getMessage()]]);
        }

        if (!$this->sqliteTableExists($sqlite, 'customer') && !$this->sqliteTableExists($sqlite, 'vendor')
            && !$this->sqliteTableExists($sqlite, 'jurnal')) {
            throw new ValidationException(['file' => ['Isi file bukan database aplikasi Finansial.']]);
        }

        return [
            'customers' => $this->sqliteRows($sqlite, 'customer'),
            'vendors' => $this->sqliteRows($sqlite, 'vendor'),
            'projects' => $this->sqliteRows($sqlite, 'proyek'),
            'accounts' => $this->sqliteRows($sqlite, 'akun'),
            'journals' => $this->sqliteRows($sqlite, 'jurnal'),
            'detailJournals' => $this->sqliteRows($sqlite, 'detail_jurnal'),
            'products' => $this->sqliteRows($sqlite, 'produk'),
            'transaksiItems' => $this->sqliteRows($sqlite, 'transaksi_item'),
            'pergerakanStok' => $this->sqliteRows($sqlite, 'pergerakan_stok'),
        ];
    }

    private function sqliteTableExists(\PDO $pdo, string $table): bool
    {
        return (bool) $pdo->query(
            'SELECT name FROM sqlite_master WHERE type=\'table\' AND name=' . $pdo->quote($table)
        )->fetchColumn();
    }

    private function sqliteRows(\PDO $pdo, string $table): array
    {
        if (!$this->sqliteTableExists($pdo, $table)) {
            return [];
        }
        return $pdo->query("SELECT * FROM \"{$table}\" ORDER BY id")->fetchAll();
    }

    private function initSoftDeleteTables(): void
    {
        $this->softDeleteTables = [];
        try {
            $rows = (new Query())
                ->select('TABLE_NAME')
                ->from('information_schema.COLUMNS')
                ->where(['TABLE_SCHEMA' => new Expression('DATABASE()'), 'COLUMN_NAME' => 'deleted_at'])
                ->column();
            $this->softDeleteTables = array_fill_keys(array_map('strval', $rows), true);
        } catch (\Throwable $e) {
            $this->softDeleteTables = [];
        }
    }

    private function excludeDeleted($query, string $table, ?string $alias = null)
    {
        if (!empty($this->softDeleteTables[$table])) {
            $column = ($alias !== null && $alias !== '') ? ($alias . '.deleted_at') : 'deleted_at';
            $query->andWhere([$column => null]);
        }
        return $query;
    }

    private function upsertPartner(array $src, string $rankCol): string
    {
        $name = trim((string) ($src['nama'] ?? ''));
        if ($name === '') {
            return 'skipped';
        }

        $existing = $this->excludeDeleted(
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
            if ($this->mode !== 'update') {
                return 'skipped';
            }
            $update = [];
            foreach ($fields as $col => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                if ((string) ($existing[$col] ?? '') !== $val) {
                    $update[$col] = $val;
                }
            }
            if ((int) ($existing[$rankCol] ?? 0) < 1) {
                $update[$rankCol] = 1;
            }
            if ($update) {
                $update['updated_at'] = $this->now;
                $this->db->createCommand()->update('partners_partners', $update, ['id' => $existing['id']])->execute();
                return 'updated';
            }
            return 'ok';
        }

        $this->db->createCommand()->insert('partners_partners', [
            'account_type' => 'individual',
            'name' => $name,
            'is_active' => 1,
            'company_id' => $this->companyId,
            'creator_id' => $this->creatorId,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ] + $fields + [$rankCol => 1])->execute();

        return 'created';
    }

    private function ensureProjectStage(): int
    {
        $rows = $this->excludeDeleted(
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

    private function findOrCreateCustomer(string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $existing = $this->excludeDeleted(
            (new Query())->from('partners_partners')->where(['name' => $name]),
            'partners_partners'
        )->select('id')->scalar();
        if ($existing) {
            $this->db->createCommand()->update(
                'partners_partners',
                ['customer_rank' => new Expression('GREATEST(COALESCE(customer_rank, 0), 1)'), 'updated_at' => $this->now],
                ['id' => (int) $existing]
            )->execute();
            return (int) $existing;
        }
        $this->db->createCommand()->insert('partners_partners', [
            'account_type' => 'individual',
            'name' => $name,
            'customer_rank' => 1,
            'is_active' => 1,
            'company_id' => $this->companyId,
            'creator_id' => $this->creatorId,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ])->execute();
        return (int) $this->db->getLastInsertID();
    }

    private function finAccountType(array $acc): string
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

    private function financeAccountMap(): array
    {
        return [
            '1100' => '101501',
            '1120' => '121000',
            '1130' => '110100',
            '1140' => '128000',
            '1160' => '121200',
            '1180' => '132000',
            '1200' => '151000',
            '1290' => '151100',
            '2100' => '211000',
            '2110' => '252000',
            '2111' => '252000',
            '2120' => '230000',
            '2200' => '291000',
            '3100' => '301000',
            '3200' => '999999',
            '3300' => '302000',
            '4100' => '400000',
            '4300' => '450000',
            '5100' => '500000',
            '6100' => '630000',
            '6110' => '612000',
            '6130' => '613000',
            '6140' => '600000',
            '6150' => '600000',
            '6180' => '600000',
            '6190' => '600000',
        ];
    }

    private function ensureFinanceAccount(array $acc, bool $createIfMissing): ?int
    {
        $finId = (int) $acc['id'];
        if (isset($this->accountCache[$finId])) {
            return $this->accountCache[$finId];
        }
        if ((int) ($acc['is_rekening'] ?? 0) !== 1 && !$createIfMissing) {
            return null;
        }

        $kode = trim((string) ($acc['kode'] ?? ''));
        $nama = trim((string) ($acc['nama'] ?? ''));
        $map = $this->financeAccountMap();

        $erpCode = $map[$kode] ?? null;
        if ($erpCode !== null) {
            $row = $this->excludeDeleted(
                (new Query())->from('accounts_accounts')->where(['code' => $erpCode]),
                'accounts_accounts'
            )->select('id')->one();
            if ($row) {
                $this->accountCache[$finId] = (int) $row['id'];
                return (int) $row['id'];
            }
        }

        $row = $this->excludeDeleted(
            (new Query())->from('accounts_accounts')->where(['code' => $kode]),
            'accounts_accounts'
        )->select('id')->one();
        if ($row) {
            $this->accountCache[$finId] = (int) $row['id'];
            return (int) $row['id'];
        }

        $erpType = $this->finAccountType($acc);
        $row = $this->excludeDeleted(
            (new Query())->from('accounts_accounts')->where(['name' => $nama, 'account_type' => $erpType]),
            'accounts_accounts'
        )->select('id')->one();
        if ($row) {
            $this->accountCache[$finId] = (int) $row['id'];
            return (int) $row['id'];
        }

        if (!$createIfMissing && (int) ($acc['is_rekening'] ?? 0) !== 1) {
            return null;
        }

        $codeToUse = $kode !== '' ? $kode : ('FIN-' . $finId);
        $codeExists = (new Query())->from('accounts_accounts')->where(['code' => $codeToUse])->exists();
        if ($codeExists) {
            $codeToUse = 'FIN-' . $kode;
        }

        $this->db->createCommand()->insert('accounts_accounts', [
            'account_type' => $erpType,
            'name' => $nama,
            'code' => $codeToUse,
            'note' => 'Import Finansial',
            'deprecated' => 0,
            'reconcile' => 0,
            'non_trade' => 0,
            'creator_id' => $this->creatorId,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ])->execute();

        $this->stats['account_created']++;
        $id = (int) $this->db->getLastInsertID();
        $this->accountCache[$finId] = $id;

        return $id;
    }

    private function syncFinanceProduct(array $src): ?int
    {
        $name = trim((string) ($src['nama'] ?? ''));
        if ($name === '') {
            return null;
        }
        $kode = trim((string) ($src['kode'] ?? ''));

        $search = $this->excludeDeleted((new Query())->from('products_products'), 'products_products');
        if ($kode !== '') {
            $search->andWhere(['or', ['name' => $name], ['reference' => $kode]]);
        } else {
            $search->andWhere(['name' => $name]);
        }
        $existing = $search->select(['id', 'name', 'reference', 'barcode', 'price', 'cost', 'uom_id'])
            ->orderBy(['id' => SORT_ASC])->one();
        if ($existing) {
            if ($this->mode !== 'update') {
                $this->stats['product_exists']++;
                return (int) $existing['id'];
            }
            $update = [
                'name' => $name,
                'reference' => $kode !== '' ? $kode : null,
                'price' => round((float) ($src['harga_jual'] ?? 0), 4),
                'cost' => round((float) ($src['harga_beli'] ?? 0), 4),
                'barcode' => trim((string) ($src['barcode'] ?? '')) ?: null,
                'updated_at' => $this->now,
            ];
            $this->db->createCommand()->update('products_products', $update, ['id' => $existing['id']])->execute();
            $this->stats['product_updated']++;
            return (int) $existing['id'];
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

        $categoryId = (int) ($this->excludeDeleted(
            (new Query())->from('products_categories'),
            'products_categories'
        )->orderBy(['id' => SORT_ASC])->select('id')->scalar() ?: 1);

        $this->db->createCommand()->insert('products_products', [
            'type' => 'goods',
            'name' => $name,
            'reference' => $kode !== '' ? $kode : null,
            'barcode' => trim((string) ($src['barcode'] ?? '')) ?: null,
            'price' => round((float) ($src['harga_jual'] ?? 0), 4),
            'cost' => round((float) ($src['harga_beli'] ?? 0), 4),
            'uom_id' => $uomId,
            'uom_po_id' => $uomId,
            'category_id' => $categoryId,
            'company_id' => $this->companyId,
            'creator_id' => $this->creatorId,
            'enable_sales' => 1,
            'enable_purchase' => 1,
            'is_storable' => 1,
            'created_at' => $this->now,
            'updated_at' => $this->now,
        ])->execute();

        $this->stats['product_created']++;
        return (int) $this->db->getLastInsertID();
    }

    private function importOpeningBalances(array $src): void
    {
        $generalJournalId = $this->excludeDeleted(
            (new Query())->from('accounts_journals')->where(['type' => 'general']),
            'accounts_journals'
        )->orderBy(['id' => SORT_ASC])->select('id')->scalar();
        if (!$generalJournalId) {
            throw new ValidationException([], 'Jurnal umum (type=general) tidak ditemukan di ERP.');
        }
        $generalJournalId = (int) $generalJournalId;

        $linesByJournal = [];
        foreach ($src['detailJournals'] as $line) {
            $linesByJournal[(int) $line['jurnal_id']][] = $line;
        }

        foreach ($src['journals'] as $j) {
            $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
            if ($type !== 'SALDO_AWAL_AKUN' && $type !== 'SALDO_AWAL') {
                continue;
            }
            $jid = (int) $j['id'];
            $reference = 'FIN-OPEN:' . $jid;
            $already = $this->excludeDeleted(
                (new Query())->from('accounts_account_moves')->where(['reference' => $reference]),
                'accounts_account_moves'
            )->exists();
            if ($already) {
                $this->stats['opening_skipped']++;
                continue;
            }

            $prepared = [];
            $totalDebit = 0.0;
            $totalCredit = 0.0;
            foreach ($linesByJournal[$jid] ?? [] as $line) {
                $accId = (int) $line['akun_id'];
                if (!isset($this->finAccounts[$accId])) {
                    continue;
                }
                $erpAccountId = $this->ensureFinanceAccount($this->finAccounts[$accId], true);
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
                    'name' => $this->finAccounts[$accId]['nama'] ?? null,
                    'debit' => $debit,
                    'credit' => $credit,
                ];
            }

            if (count($prepared) < 2 || abs(round($totalDebit - $totalCredit, 2)) > 0.009) {
                $this->stats['journal_skipped']++;
                continue;
            }

            $date = trim((string) ($j['tanggal'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $date = date('Y-m-d');
            }
            $moveName = trim((string) ($j['keterangan'] ?? '')) ?: 'Saldo Awal';
            $this->db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $generalJournalId,
                'name' => $moveName,
                'reference' => $reference,
                'state' => 'posted',
                'move_type' => 'entry',
                'date' => $date,
                'invoice_date' => $date,
                'company_id' => $this->companyId,
                'currency_id' => $this->companyCurrencyId,
                'creator_id' => $this->creatorId,
                'amount_untaxed' => round($totalDebit, 2),
                'amount_total' => round($totalDebit, 2),
                'amount_residual' => 0,
                'amount_residual_signed' => 0,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ])->execute();
            $moveId = (int) $this->db->getLastInsertID();

            foreach ($prepared as $line) {
                $balance = round($line['debit'] - $line['credit'], 2);
                $this->db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'journal_id' => $generalJournalId,
                    'account_id' => $line['account_id'],
                    'name' => $line['name'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'currency_id' => $this->companyCurrencyId,
                    'company_currency_id' => $this->companyCurrencyId,
                    'parent_state' => 'posted',
                    'date' => $date,
                    'company_id' => $this->companyId,
                    'creator_id' => $this->creatorId,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ])->execute();
                $this->stats['opening_lines']++;
            }
            $this->stats['opening_created']++;
        }
    }

    private function financeCashAccountId(array $journal, array $journalLines): ?int
    {
        $meta = json_decode((string) ($journal['tx_meta'] ?? ''), true);
        if (is_array($meta) && !empty($meta['akun_kas'])) {
            $kode = (string) $meta['akun_kas'];
            if (isset($this->finAccountsByKode[$kode])) {
                $id = $this->ensureFinanceAccount($this->finAccountsByKode[$kode], true);
                if ($id) {
                    return $id;
                }
            }
        }
        foreach ($journalLines as $line) {
            $accId = (int) ($line['akun_id'] ?? 0);
            if (isset($this->finAccounts[$accId]) && (int) ($this->finAccounts[$accId]['is_rekening'] ?? 0) === 1) {
                $id = $this->ensureFinanceAccount($this->finAccounts[$accId], true);
                if ($id) {
                    return $id;
                }
            }
        }
        return null;
    }

    private function financeExpenseCategory(?array $finAcc): string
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

    private function syncFinanceTransactions(array $src): void
    {
        $itemsByJournal = [];
        foreach ($src['transaksiItems'] as $item) {
            $itemsByJournal[(int) $item['jurnal_id']][] = $item;
        }
        $linesByJournal = [];
        foreach ($src['detailJournals'] as $line) {
            $linesByJournal[(int) $line['jurnal_id']][] = $line;
        }
        $stockOutHpp = [];
        foreach ($src['pergerakanStok'] as $move) {
            if (strtoupper((string) ($move['jenis'] ?? '')) === 'KELUAR') {
                $stockOutHpp[(int) $move['jurnal_id']][(int) $move['produk_id']] = (float) ($move['harga'] ?? 0);
            }
        }

        $ops = [];
        foreach ($src['journals'] as $j) {
            $type = strtoupper(trim((string) ($j['tipe_tx'] ?? '')));
            if ($type === 'PEMASUKAN' || $type === 'PENGELUARAN') {
                $ops[] = $j;
            } elseif ($type !== 'SALDO_AWAL_AKUN' && $type !== 'SALDO_AWAL') {
                $this->stats['journal_skipped']++;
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
            $cashAccountId = $this->financeCashAccountId($j, $journalLines);

            if ($type === 'PEMASUKAN') {
                $saleItems = [];
                $gross = 0.0;
                foreach ($items as $item) {
                    $finProductId = isset($item['produk_id']) && $item['produk_id'] !== '' ? (int) $item['produk_id'] : null;
                    $erpProductId = $finProductId !== null ? ($this->productMap[$finProductId] ?? null) : null;
                    $name = trim((string) ($item['deskripsi'] ?? ''));
                    if ($name === '' && $finProductId !== null && isset($this->finProducts[$finProductId])) {
                        $name = (string) $this->finProducts[$finProductId]['nama'];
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
                        } elseif ($finProductId !== null && isset($this->finProducts[$finProductId])) {
                            $hppUnit = (float) ($this->finProducts[$finProductId]['harga_beli'] ?? 0);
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
                    $this->stats['transaction_skipped']++;
                    continue;
                }

                $discount = (float) ($meta['diskon'] ?? 0);
                $shipping = (float) ($meta['ongkir'] ?? 0);
                $transactionFee = (float) ($meta['biaya'] ?? 0);
                $marketplaceFee = (float) ($meta['biaya_mp'] ?? 0);
                $total = round(max(0.0, $gross - $discount + $shipping + $transactionFee), 4);
                $paid = isset($meta['uang_masuk']) ? (float) $meta['uang_masuk'] : $total;
                $paid = round(min($total, max(0.0, $paid)), 4);

                $dupe = $this->excludeDeleted(
                    (new Query())->from('sales_entries')->where(['date' => $date, 'description' => $description]),
                    'sales_entries'
                )->andWhere(['between', 'total', $total - 0.01, $total + 0.01]);
                if ($party !== '') {
                    $dupe->andWhere(['customer_name' => $party]);
                }
                if ($dupe->exists()) {
                    $this->markDuplicateTransaction();
                    continue;
                }
                if (!$cashAccountId) {
                    throw new \RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
                }

                (new SalesEntryService())->create([
                    'company_id' => $this->companyId,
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
                $this->stats['sale_created']++;
                continue;
            }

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
                    $erpProductId = $finProductId !== null ? ($this->productMap[$finProductId] ?? null) : null;
                    $name = trim((string) ($item['deskripsi'] ?? ''));
                    if ($name === '' && $finProductId !== null && isset($this->finProducts[$finProductId])) {
                        $name = (string) $this->finProducts[$finProductId]['nama'];
                    }
                    $qty = (float) ($item['qty'] ?? 0);
                    $price = (float) ($item['harga'] ?? 0);
                    $subtotal = (float) ($item['subtotal'] ?? ($qty * $price));
                    $total += $subtotal;
                    $unit = trim((string) ($item['satuan'] ?? ''));
                    if ($unit === '' && $finProductId !== null && isset($this->finProducts[$finProductId])) {
                        $unit = trim((string) ($this->finProducts[$finProductId]['satuan'] ?? ''));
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
                    $this->stats['transaction_skipped']++;
                    continue;
                }
                $total = round($total, 2);
                $paid = isset($meta['uang_keluar']) ? (float) $meta['uang_keluar'] : $total;
                $paid = round(min($total, max(0.0, $paid)), 4);
                $reference = $nomor !== '' ? $nomor : trim((string) ($j['referensi'] ?? ''));

                $dupe = $this->excludeDeleted(
                    (new Query())->from('purchases_entries')->where(['date' => $date]),
                    'purchases_entries'
                )->andWhere(['between', 'total', $total - 0.01, $total + 0.01]);
                if ($reference !== '') {
                    $dupe->andWhere(['reference' => $reference]);
                } else {
                    $dupe->andWhere(['description' => $description]);
                }
                if ($dupe->exists()) {
                    $this->markDuplicateTransaction();
                    continue;
                }
                if (!$cashAccountId) {
                    throw new \RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
                }

                (new PurchaseEntryService())->create([
                    'company_id' => $this->companyId,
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
                $this->stats['purchase_created']++;
                continue;
            }

            $debitKode = trim((string) ($meta['akun_debit'] ?? ''));
            $finDebit = $debitKode !== '' && isset($this->finAccountsByKode[$debitKode])
                ? $this->finAccountsByKode[$debitKode] : null;
            if (!$finDebit) {
                foreach ($journalLines as $line) {
                    $debit = (float) ($line['debit'] ?? 0);
                    $accId = (int) ($line['akun_id'] ?? 0);
                    if ($debit > 0 && isset($this->finAccounts[$accId])
                        && (int) ($this->finAccounts[$accId]['is_rekening'] ?? 0) !== 1) {
                        $finDebit = $this->finAccounts[$accId];
                        break;
                    }
                }
            }
            if (!$finDebit) {
                $this->stats['transaction_skipped']++;
                continue;
            }
            $erpExpenseAccountId = $this->ensureFinanceAccount($finDebit, true);
            if (!$erpExpenseAccountId) {
                $this->stats['transaction_skipped']++;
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
                        if (isset($this->finAccounts[$accId])
                            && (int) ($this->finAccounts[$accId]['is_rekening'] ?? 0) !== 1) {
                            $total += (float) $line['debit'];
                        }
                    }
                }
            }
            $total = round($total, 2);
            if ($total <= 0) {
                $this->stats['transaction_skipped']++;
                continue;
            }
            $paid = isset($meta['uang_keluar']) ? (float) $meta['uang_keluar'] : $total;
            $paid = round(min($total, max(0.0, $paid)), 4);
            $category = $this->financeExpenseCategory($finDebit);

            $dupe = $this->excludeDeleted(
                (new Query())->from('expenses_expenses')->where([
                    'date' => $date,
                    'description' => $description,
                    'account_id' => $erpExpenseAccountId,
                ]),
                'expenses_expenses'
            )->andWhere(['between', 'amount', $total - 0.01, $total + 0.01]);
            if ($dupe->exists()) {
                $this->markDuplicateTransaction();
                continue;
            }
            if ($paid > 0 && !$cashAccountId) {
                throw new \RuntimeException("Rekening kas untuk jurnal {$jid} tidak ditemukan.");
            }

            (new DirectExpenseService())->create([
                'company_id' => $this->companyId,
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
            $this->stats['expense_created']++;
        }
    }

    private function markDuplicateTransaction(): void
    {
        if ($this->mode === 'update') {
            $this->stats['transaction_duplicate']++;
        } else {
            $this->stats['transaction_skipped']++;
        }
    }
}
