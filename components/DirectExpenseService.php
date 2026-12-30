<?php

namespace app\components;

use Yii;
use yii\db\Query;
use app\models\Expense;
use app\models\Partner;

/**
 * Input Pengeluaran langsung (tiruan /pengeluaran di referensi finansial).
 *
 * Memakai tabel expenses_expenses (modul Expenses yang sudah ada) dan langsung
 * menandai state paid + jurnal posted:
 *  - Dr akun biaya / pajak / prive / piutang karyawan
 *  - Cr Kas/Bank (single atau multi rekening)
 *  - Cr Hutang (payment_term; muncul di Documents → Tagihan Vendor)
 */
class DirectExpenseService
{
    private const CATEGORIES = [
        'operasional' => ['label' => 'Operasional', 'code' => 'OPEX'],
        'pajak' => ['label' => 'Pajak', 'code' => 'TAX'],
        'penarikan_owner' => ['label' => 'Penarikan Owner', 'code' => 'PRIVE'],
        'pinjaman_karyawan' => ['label' => 'Pinjaman Karyawan', 'code' => 'LOAN'],
        'bunga' => ['label' => 'Bunga', 'code' => 'BUNGA'],
    ];

    public function create(array $input): array
    {
        $category = $this->resolveCategory($input['category'] ?? 'operasional');
        $meta = self::CATEGORIES[$category];

        $date = $this->normalizeDate((string) ($input['date'] ?? '')) ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ValidationException(['date' => ['Tanggal pengeluaran tidak boleh di masa depan.']]);
        }
        $dueDate = $this->normalizeDate((string) ($input['due_date'] ?? ''));

        $companyId = $this->resolveCompanyId($input['company_id'] ?? null);
        $currencyId = $this->resolveCurrencyId($companyId, $input['currency_id'] ?? null);
        $creatorId = Yii::$app->access?->currentUserId();
        $now = date('Y-m-d H:i:s');

        $description = trim((string) ($input['description'] ?? ''));
        $employeeName = trim((string) ($input['employee_name'] ?? ''));
        if ($category === 'pinjaman_karyawan' && $employeeName === '') {
            throw new ValidationException(['employee_name' => ['Nama karyawan wajib diisi untuk pinjaman karyawan.']]);
        }

        $dpp = $this->number($input['total'] ?? 0, 'total');
        if ($dpp <= 0) {
            throw new ValidationException(['total' => ['Nominal pengeluaran harus lebih dari nol.']]);
        }
        $dpp = round($dpp, 4);
        $ppnPersen = $this->number($input['ppn_persen'] ?? 0, 'ppn_persen');
        $pph23Persen = $this->number($input['pph23_persen'] ?? 0, 'pph23_persen');
        if ($ppnPersen < 0 || $pph23Persen < 0) {
            throw new ValidationException(['ppn_persen' => ['Tarif pajak tidak boleh negatif.']]);
        }
        $tax = TaxCalculator::forPurchase($dpp, $ppnPersen, $pph23Persen);
        $ppnAmount = $tax['ppn'];
        $pph23Amount = $tax['pph23'];
        $total = $tax['total'];
        $netDue = $tax['net_due'];
        $saleEntryId = $this->resolveSaleEntry($input['sale_entry_id'] ?? null);

        $paid = $this->number($input['paid_amount'] ?? 0, 'paid_amount');
        if ($paid < 0) {
            throw new ValidationException(['paid_amount' => ['Uang keluar tidak boleh negatif.']]);
        }
        if ($paid > $netDue + 0.0001) {
            throw new ValidationException(['paid_amount' => ['Uang keluar melebihi total pengeluaran setelah PPh dipotong.']]);
        }
        $paid = round($paid, 4);
        if ($category === 'pinjaman_karyawan' && $paid < $netDue - 0.0001) {
            throw new ValidationException(['paid_amount' => ['Pinjaman karyawan wajib dibayar penuh dari kas/bank (tanpa hutang).']]);
        }
        $payable = round(max(0.0, $netDue - $paid), 4);

        $cashMode = (string) ($input['cash_mode'] ?? 'single') === 'multi' ? 'multi' : 'single';
        $cashLines = $this->resolveCashLines($input, $cashMode, $paid);
        $accountId = $saleEntryId !== null
            ? $this->resolveDirectCostAccount()
            : $this->resolveExpenseAccount($category, $input['account_id'] ?? null);
        $payableAccountId = null;
        if ($payable > 0.0001) {
            $rawPayable = $input['payable_account_id'] ?? null;
            $hasRawPayable = $rawPayable !== null && $rawPayable !== '' && (int) $rawPayable > 0;
            $payableAccountId = $category === 'penarikan_owner' && !$hasRawPayable
                ? $this->resolveOwnerPayableAccount()
                : $this->resolvePayableAccount($rawPayable);
        }
        $vatAccountId = $ppnAmount > 0.0001 ? TaxAccounts::inputVat() : null;
        $pph23AccountId = $pph23Amount > 0.0001 ? TaxAccounts::payablePph23() : null;
        $vendorName = trim((string) ($input['vendor_name'] ?? ''));
        $saveVendor = $this->toBool($input['save_vendor'] ?? false);

        $expenseName = $description !== '' ? $description : 'Pengeluaran ' . $meta['label'];
        $reference = SequenceService::next('expenses.expense.' . $companyId, null, [
            'name' => 'Expense',
            'prefix' => 'EXP/%(year)/',
            'padding' => 5,
            'initial_from' => [
                'table' => 'expenses_expenses',
                'column' => 'reference',
                'pattern' => '#^EXP/\d{4}/(\d+)$#',
            ],
        ], $date);

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $categoryId = $this->ensureExpenseCategory($category, $meta, $companyId, $creatorId);
            $partnerId = $this->resolveVendor($vendorName, $saveVendor, $companyId, $creatorId);

            $expense = new Expense();
            $expense->setAttributes([
                'reference' => $reference,
                'name' => $expenseName,
                'description' => $description !== '' ? $description : null,
                'category_id' => $categoryId,
                'partner_id' => $partnerId,
                'employee_name' => $employeeName !== '' ? $employeeName : null,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'account_id' => $accountId,
                'payment_mode' => Expense::PAY_COMPANY,
                'type' => Expense::TYPE_EMPLOYEE,
                'state' => Expense::STATE_PAID,
                'date' => $date,
                'due_date' => $dueDate,
                'amount' => $total,
                'ppn_persen' => round($ppnPersen, 4),
                'ppn_amount' => $ppnAmount,
                'pph23_persen' => round($pph23Persen, 4),
                'pph23_amount' => $pph23Amount,
                'sale_entry_id' => $saleEntryId,
                'actual_amount' => $total,
                'fund_committed_amount' => 0,
                'returned_amount' => 0,
                'paid_at' => $now,
                'settled_at' => $now,
                'notes' => 'Kategori: ' . $meta['label'] . ($category === 'pinjaman_karyawan' ? ' — Karyawan: ' . $employeeName : ''),
                'creator_id' => $creatorId,
            ], false);
            if (!$expense->save(false)) {
                throw new ValidationException($expense->getErrors());
            }
            $expenseId = (int) $expense->id;

            $move = $this->createExpenseMove([
                'reference' => $reference,
                'expense_id' => $expenseId,
                'date' => $date,
                'due_date' => $dueDate,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'creator_id' => $creatorId,
                'description' => $expenseName,
                'dpp' => $dpp,
                'total' => $total,
                'paid' => $paid,
                'payable' => $payable,
                'ppn_amount' => $ppnAmount,
                'vat_account_id' => $vatAccountId,
                'pph23_amount' => $pph23Amount,
                'pph23_account_id' => $pph23AccountId,
                'cash_lines' => $cashLines,
                'account_id' => $accountId,
                'payable_account_id' => $payableAccountId,
            ]);

            $db->createCommand()->update('expenses_expenses', [
                'move_id' => $move['move_id'],
                'updated_at' => $now,
            ], ['id' => $expenseId])->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'id' => $expenseId,
            'reference' => $reference,
            'name' => $expenseName,
            'move_id' => $move['move_id'],
            'move_name' => $move['name'],
            'total' => $total,
            'ppn_amount' => $ppnAmount,
            'pph23_amount' => $pph23Amount,
            'paid_amount' => $paid,
            'payable_amount' => $payable,
            'sale_entry_id' => $saleEntryId,
        ];
    }

    private function resolveCategory($raw): string
    {
        $raw = strtolower(trim((string) $raw));
        if (in_array($raw, ['pajak', 'tax'], true)) return 'pajak';
        if (in_array($raw, ['penarikan_owner', 'penarikan', 'prive', 'owner'], true)) return 'penarikan_owner';
        if (in_array($raw, ['pinjaman_karyawan', 'pinjaman', 'loan', 'employee_loan'], true)) return 'pinjaman_karyawan';
        if (in_array($raw, ['bunga', 'interest'], true)) return 'bunga';

        return 'operasional';
    }

    private function resolveSaleEntry($raw): ?int
    {
        if ($raw === null || $raw === '' || (int) $raw <= 0) {
            return null;
        }
        $id = (int) $raw;
        $exists = (new Query())->from('sales_entries')->where(['id' => $id, 'deleted_at' => null])->exists();
        if (!$exists) {
            throw new ValidationException(['sale_entry_id' => ['Penjualan terkait tidak ditemukan.']]);
        }

        return $id;
    }

    private function resolveExpenseAccount(string $category, $raw): int
    {
        if ($category === 'pinjaman_karyawan') {
            return $this->ensureLoanAccount();
        }
        $accountId = $raw !== null && $raw !== '' && (int) $raw > 0 ? (int) $raw : null;

        if ($category === 'operasional' || $category === 'bunga') {
            if ($accountId !== null) {
                $row = (new Query())->from('accounts_accounts')->select(['id', 'account_type'])->where(['id' => $accountId])->one();
                if (!$row || !str_starts_with((string) $row['account_type'], 'expense')) {
                    throw new ValidationException(['account_id' => ['Akun biaya harus akun beban (expense).']]);
                }
                return $accountId;
            }
            $rows = (new Query())->from('accounts_accounts')->where(['account_type' => 'expense'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
            if ($category === 'bunga') {
                foreach ($rows as $row) {
                    if (preg_match('/bunga|interest/i', (string) ($row['name'] ?? ''))) {
                        return (int) $row['id'];
                    }
                }
            }
            foreach ($rows as $row) {
                if (($row['code'] ?? '') === '600000') return (int) $row['id'];
            }
            if ($rows !== []) return (int) $rows[0]['id'];
            throw new ValidationException(['account_id' => ['Akun beban belum tersedia di Bagan Akun.']]);
        }

        if ($category === 'pajak') {
            if ($accountId !== null) {
                $row = (new Query())->from('accounts_accounts')->select(['id', 'account_type'])->where(['id' => $accountId])->one();
                if (!$row || !str_starts_with((string) $row['account_type'], 'liability')) {
                    throw new ValidationException(['account_id' => ['Akun pajak harus akun kewajiban (liability).']]);
                }
                return $accountId;
            }
            $rows = (new Query())->from('accounts_accounts')->where(['like', 'account_type', 'liability'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
            foreach ($rows as $row) {
                $name = strtolower((string) ($row['name'] ?? ''));
                if (($row['code'] ?? '') === '252000' || str_contains($name, 'tax payable') || str_contains($name, 'pajak')) {
                    return (int) $row['id'];
                }
            }
            if ($rows !== []) return (int) $rows[0]['id'];
            throw new ValidationException(['account_id' => ['Akun kewajiban pajak belum tersedia.']]);
        }

        // penarikan_owner
        if ($accountId !== null) {
            $row = (new Query())->from('accounts_accounts')->select(['id', 'account_type'])->where(['id' => $accountId])->one();
            if (!$row || !str_starts_with((string) $row['account_type'], 'equity')) {
                throw new ValidationException(['account_id' => ['Akun penarikan owner harus akun ekuitas.']]);
            }
            return $accountId;
        }
        $rows = (new Query())->from('accounts_accounts')->where(['like', 'account_type', 'equity'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
        foreach ($rows as $row) {
            $name = strtolower((string) ($row['name'] ?? ''));
            if (($row['code'] ?? '') === '302000' || str_contains($name, 'dividend') || str_contains($name, 'prive')) {
                return (int) $row['id'];
            }
        }
        if ($rows !== []) return (int) $rows[0]['id'];
        throw new ValidationException(['account_id' => ['Akun ekuitas belum tersedia di Bagan Akun.']]);
    }

    private function ensureLoanAccount(): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['code' => '121200'])->select('id')->scalar();
        if ($id) return (int) $id;
        $id = (new Query())->from('accounts_accounts')->where(['like', 'name', '%piutang karyawan%'])->select('id')->scalar();
        if ($id) return (int) $id;

        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $db->createCommand()->insert('accounts_accounts', [
            'code' => '121200',
            'name' => 'Piutang Karyawan',
            'account_type' => 'asset_current',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $db->getLastInsertID();
    }

    /** Akun HPP / biaya langsung untuk pengeluaran yang ditautkan ke satu penjualan. */
    private function resolveDirectCostAccount(): int
    {
        $rows = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'expense_direct_cost'])
            ->select(['id', 'name'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($rows as $row) {
            if (preg_match('/langsung|direct/i', (string) ($row['name'] ?? ''))) {
                return (int) $row['id'];
            }
        }
        if ($rows !== []) {
            return (int) $rows[0]['id'];
        }
        $rows = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'expense'])
            ->select(['id', 'name'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($rows as $row) {
            if (preg_match('/hpp|cogs|langsung/i', (string) ($row['name'] ?? ''))) {
                return (int) $row['id'];
            }
        }

        throw new ValidationException(['account_id' => ['Akun HPP / biaya langsung belum tersedia di Bagan Akun.']]);
    }

    /** Akun lawan saat penarikan owner belum dibayar (finance: 2140 Hutang Pemilik). */
    private function resolveOwnerPayableAccount(): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['code' => '214000'])->select('id')->scalar();
        if ($id) return (int) $id;
        foreach (['%hutang pemilik%', '%hutang kepada pemilik%', '%owner payable%'] as $pattern) {
            $id = (new Query())
                ->from('accounts_accounts')
                ->where(['like', 'account_type', 'liability'])
                ->andWhere(['like', 'name', $pattern])
                ->select('id')
                ->orderBy(['id' => SORT_ASC])
                ->scalar();
            if ($id) return (int) $id;
        }

        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $db->createCommand()->insert('accounts_accounts', [
            'code' => '214000',
            'name' => 'Hutang Pemilik',
            'account_type' => 'liability_payable',
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $db->getLastInsertID();
    }

    private function ensureExpenseCategory(string $category, array $meta, int $companyId, ?int $creatorId): int
    {
        $id = (new Query())->from('expenses_categories')->where(['deleted_at' => null, 'code' => $meta['code']])->select('id')->scalar();
        if ($id) return (int) $id;
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $db->createCommand()->insert('expenses_categories', [
            'name' => $meta['label'],
            'code' => $meta['code'],
            'company_id' => $companyId,
            'creator_id' => $creatorId,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $db->getLastInsertID();
    }

    private function resolvePayableAccount($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            $id = (int) $raw;
            if (!(new Query())->from('accounts_accounts')->where(['id' => $id])->exists()) {
                throw new ValidationException(['payable_account_id' => ['Akun hutang tidak ditemukan.']]);
            }
            return $id;
        }
        $id = (new Query())->from('accounts_accounts')->where(['account_type' => 'liability_payable'])->select('id')->orderBy(['id' => SORT_ASC])->scalar();
        if (!$id) {
            throw new ValidationException([], 'Akun hutang (liability_payable) belum tersedia.');
        }

        return (int) $id;
    }

    private function resolveCashLines(array $input, string $cashMode, float $paid): array
    {
        if ($paid <= 0) {
            return [];
        }
        $lines = [];
        if ($cashMode === 'multi') {
            $rows = is_array($input['cash_lines'] ?? null) ? $input['cash_lines'] : [];
            foreach ($rows as $row) {
                if (!is_array($row)) continue;
                $accountId = isset($row['account_id']) ? (int) $row['account_id'] : 0;
                $amount = $this->number($row['amount'] ?? 0, 'cash_amount');
                if ($accountId <= 0 && $amount <= 0) continue;
                if ($accountId <= 0) {
                    throw new ValidationException(['cash_lines' => ['Rekening kas/bank belum dipilih.']]);
                }
                if ($amount <= 0) continue;
                $this->assertCashAccount($accountId);
                $lines[] = ['account_id' => $accountId, 'amount' => round($amount, 4)];
            }
            if ($lines === []) {
                throw new ValidationException(['cash_lines' => ['Tabel multi rekening belum diisi.']]);
            }
            $sum = 0.0;
            foreach ($lines as $line) $sum += $line['amount'];
            if (abs($sum - $paid) > 0.01) {
                throw new ValidationException(['cash_lines' => ['Total multi rekening harus sama dengan uang keluar.']]);
            }
        } else {
            $accountId = isset($input['cash_account_id']) ? (int) $input['cash_account_id'] : 0;
            if ($accountId <= 0) {
                throw new ValidationException(['cash_account_id' => ['Rekening kas/bank wajib dipilih bila ada uang keluar.']]);
            }
            $this->assertCashAccount($accountId);
            $lines[] = ['account_id' => $accountId, 'amount' => round($paid, 4)];
        }

        return $lines;
    }

    private function assertCashAccount(int $accountId): void
    {
        $row = (new Query())->from('accounts_accounts')->select(['id', 'account_type'])->where(['id' => $accountId])->one();
        if (!$row) {
            throw new ValidationException(['cash_account_id' => ['Akun kas/bank tidak ditemukan.']]);
        }
        if ((string) $row['account_type'] !== 'asset_cash') {
            throw new ValidationException(['cash_account_id' => ['Akun yang dipilih bukan akun kas/bank.']]);
        }
    }

    private function resolveVendor(string $vendorName, bool $saveVendor, int $companyId, ?int $creatorId): ?int
    {
        if ($vendorName === '') {
            return null;
        }
        $id = (new Query())->from('partners_partners')->where(['deleted_at' => null, 'name' => $vendorName])->select('id')->orderBy(['id' => SORT_ASC])->scalar();
        if ($id) return (int) $id;
        if (!$saveVendor) return null;

        $partner = new Partner();
        $partner->setAttributes([
            'name' => $vendorName,
            'account_type' => 'individual',
            'company_id' => $companyId,
            'supplier_rank' => 1,
            'is_active' => 1,
            'creator_id' => $creatorId,
        ], false);
        if (!$partner->save(false)) {
            throw new ValidationException($partner->getErrors());
        }

        return (int) $partner->id;
    }

    private function createExpenseMove(array $d): array
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');

        $type = $d['payable'] > 0.0001 ? 'purchase' : 'general';
        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['type' => $type])
            ->andWhere(['or', ['company_id' => $d['company_id']], ['company_id' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if (!$journal) {
            $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        }
        if (!$journal) {
            throw new ValidationException([], 'Jurnal untuk pengeluaran belum tersedia.');
        }
        $journalId = (int) $journal['id'];
        $name = AccountPoster::nextMoveName($journalId, (string) ($journal['code'] ?? 'MOVE'), $d['date'], $d['company_id']);

        $lines = [[
            'account_id' => (int) $d['account_id'],
            'debit' => $d['dpp'],
            'credit' => 0.0,
            'name' => $d['description'],
            'display_type' => 'product',
            'amount_residual' => 0.0,
        ]];
        if ($d['ppn_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['vat_account_id'],
                'debit' => $d['ppn_amount'],
                'credit' => 0.0,
                'name' => 'PPN Masukan ' . $d['reference'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
            ];
        }
        foreach ($d['cash_lines'] as $cash) {
            $lines[] = [
                'account_id' => (int) $cash['account_id'],
                'debit' => 0.0,
                'credit' => (float) $cash['amount'],
                'name' => 'Pembayaran ' . $d['reference'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
            ];
        }
        if ($d['payable'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['payable_account_id'],
                'debit' => 0.0,
                'credit' => $d['payable'],
                'name' => 'Hutang ' . $d['reference'],
                'display_type' => 'payment_term',
                'amount_residual' => $d['payable'],
            ];
        }
        if ($d['pph23_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['pph23_account_id'],
                'debit' => 0.0,
                'credit' => $d['pph23_amount'],
                'name' => 'PPh 23 dipotong ' . $d['reference'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
            ];
        }

        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += $line['debit'];
            $credit += $line['credit'];
        }
        if (abs($debit - $credit) > 0.0001) {
            throw new ValidationException([], 'Jurnal pengeluaran tidak seimbang.');
        }

        $isBill = $d['payable'] > 0.0001;
        $db->createCommand()->insert('accounts_account_moves', [
            'journal_id' => $journalId,
            'company_id' => $d['company_id'],
            'currency_id' => $d['currency_id'],
            'partner_id' => $d['partner_id'],
            'creator_id' => $d['creator_id'],
            'name' => $name,
            'reference' => $d['reference'],
            'invoice_origin' => $d['reference'],
            'state' => 'posted',
            'move_type' => $isBill ? 'in_invoice' : 'entry',
            'payment_state' => $isBill ? 'not_paid' : 'paid',
            'date' => $d['date'],
            'invoice_date' => $d['date'],
            'invoice_date_due' => $d['due_date'],
            'amount_untaxed' => $d['dpp'],
            'amount_tax' => $d['ppn_amount'],
            'amount_total' => $d['total'],
            'amount_residual' => $isBill ? $d['payable'] : 0,
            'amount_untaxed_signed' => $d['dpp'],
            'amount_tax_signed' => $d['ppn_amount'],
            'amount_total_signed' => $d['total'],
            'amount_residual_signed' => $isBill ? $d['payable'] : 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $moveId = (int) $db->getLastInsertID();

        foreach ($lines as $line) {
            $balance = round($line['debit'] - $line['credit'], 4);
            $amount = max($line['debit'], $line['credit']);
            $db->createCommand()->insert('accounts_account_move_lines', [
                'move_id' => $moveId,
                'journal_id' => $journalId,
                'company_id' => $d['company_id'],
                'company_currency_id' => $d['currency_id'],
                'currency_id' => $d['currency_id'],
                'account_id' => $line['account_id'],
                'partner_id' => $d['partner_id'],
                'creator_id' => $d['creator_id'],
                'name' => $line['name'],
                'reference' => $d['reference'],
                'parent_state' => 'posted',
                'display_type' => $line['display_type'],
                'date' => $d['date'],
                'quantity' => 1,
                'price_unit' => $amount,
                'price_subtotal' => $amount,
                'price_total' => $amount,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'balance' => $balance,
                'amount_currency' => $balance,
                'amount_residual' => $line['amount_residual'],
                'reconciled' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }

        return ['move_id' => $moveId, 'name' => $name];
    }

    private function resolveCompanyId($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) return (int) $raw;
        $ids = Yii::$app->access?->activeCompanyIds() ?? [];
        if ($ids !== []) return (int) $ids[0];
        $id = (new Query())->from('companies')->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $id ? (int) $id : 1;
    }

    private function resolveCurrencyId(int $companyId, $raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) return (int) $raw;
        $id = (new Query())->from('companies')->select('currency_id')->where(['id' => $companyId])->scalar();

        return $id ? (int) $id : (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 1);
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') return null;
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function number($value, string $field): float
    {
        if ($value === null || $value === '') return 0.0;
        if (!is_numeric($value)) throw new ValidationException([$field => ['Nilai harus berupa angka.']]);
        $float = (float) $value;
        if (!is_finite($float)) throw new ValidationException([$field => ['Nilai harus berupa angka.']]);

        return $float;
    }

    private function toBool($value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }
}
