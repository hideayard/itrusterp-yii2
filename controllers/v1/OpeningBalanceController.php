<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\CurrencyRateService;
use app\components\ValidationException;

/**
 * Setup Saldo Awal (opening balance) — wizard seperti aplikasi finance.
 *
 * Satu jurnal pembuka (`accounts_account_moves` move_type=entry, reference
 * "Saldo awal") berisi:
 *  - saldo akun aset (debit) & liabilitas (kredit)
 *  - aset tetap (harga perolehan debit, akumulasi penyusutan kredit) + baris
 *    `assets_assets` yang ditautkan lewat `opening_move_id`
 *  - rincian hutang/piutang (baris jurnal dengan `name` pihak & `date_maturity`,
 *    reference "Saldo awal detail")
 *  - auto-balance ke akun ekuitas (Modal Pemilik) agar debit = kredit.
 *
 * GET    /admin/api/v1/accounting/opening-balance  → data saldo awal tersimpan
 * POST   /admin/api/v1/accounting/opening-balance  → buat / koreksi jurnal yang sama
 * DELETE /admin/api/v1/accounting/opening-balance  → hapus jurnal saldo awal
 */
class OpeningBalanceController extends ApiController
{
    private const REFERENCE = 'Saldo awal';
    private const DETAIL_REFERENCE = 'Saldo awal detail';
    private const MOVE_NAME = 'Saldo Awal Akun (setup pembukuan)';

    public function actionShow()
    {
        $this->assertViewAccess();
        $move = $this->findOpeningMove();
        $meta = $this->accountMeta();
        $accounts = $this->accountsById();

        $data = [
            'exists' => false,
            'journal' => null,
            'accounts' => [],
            'fixed_assets' => [],
            'payables' => [],
            'receivables' => [],
            'current_balances' => $this->currentBalances($accounts),
            'modal_account' => $meta['modal'],
            'fixed_asset_account' => $meta['fixed_asset'],
            'accumulated_account' => $meta['accumulated'],
        ];

        if ($move === null) {
            return ['data' => $data];
        }

        $data['exists'] = true;
        $data['journal'] = [
            'id' => (int) $move['id'],
            'name' => $move['name'],
            'reference' => $move['reference'],
            'date' => $move['date'],
            'total' => (float) $move['amount_total'],
        ];

        $linesQuery = (new Query())
            ->from('accounts_account_move_lines')
            ->where(['move_id' => (int) $move['id']])
            ->orderBy(['id' => SORT_ASC]);
        if ($this->hasColumn('accounts_account_move_lines', 'deleted_at')) {
            $linesQuery->andWhere(['deleted_at' => null]);
        }

        $totals = [];
        foreach ($linesQuery->all() as $line) {
            $accountId = (int) $line['account_id'];
            $account = $accounts[$accountId] ?? null;
            if ($account === null) {
                continue;
            }
            $type = (string) $account['account_type'];
            if ($type === 'asset_fixed' || str_starts_with($type, 'equity')) {
                continue;
            }

            $isDetail = ((string) ($line['reference'] ?? '') === self::DETAIL_REFERENCE);
            if ($isDetail) {
                if (str_starts_with($type, 'liability')) {
                    $data['payables'][] = [
                        'name' => (string) ($line['name'] ?? ''),
                        'amount' => (float) $line['credit'],
                        'due_date' => $line['date_maturity'] ?? null,
                        'account_id' => $accountId,
                    ];
                } else {
                    $data['receivables'][] = [
                        'name' => (string) ($line['name'] ?? ''),
                        'amount' => (float) $line['debit'],
                        'due_date' => $line['date_maturity'] ?? null,
                        'account_id' => $accountId,
                    ];
                }
            }

            if (!isset($totals[$accountId])) {
                $totals[$accountId] = ['debit' => 0.0, 'credit' => 0.0];
            }
            $totals[$accountId]['debit'] += (float) $line['debit'];
            $totals[$accountId]['credit'] += (float) $line['credit'];
        }

        foreach ($totals as $accountId => $sum) {
            $account = $accounts[$accountId] ?? null;
            if ($account === null) {
                continue;
            }
            $type = (string) $account['account_type'];
            if (str_starts_with($type, 'liability')) {
                $amount = $sum['credit'];
                $side = 'credit';
            } else {
                $amount = $sum['debit'];
                $side = 'debit';
            }
            if (round($amount, 2) > 0) {
                $data['accounts'][] = [
                    'account_id' => $accountId,
                    'amount' => round($amount, 2),
                    'side' => $side,
                ];
            }
        }

        if ($this->hasColumn('assets_assets', 'opening_move_id')) {
            $assetsQuery = (new Query())
                ->from('assets_assets')
                ->where(['opening_move_id' => (int) $move['id']])
                ->orderBy(['id' => SORT_ASC]);
            if ($this->hasColumn('assets_assets', 'deleted_at')) {
                $assetsQuery->andWhere(['deleted_at' => null]);
            }
            foreach ($assetsQuery->all() as $asset) {
                $data['fixed_assets'][] = [
                    'id' => (int) $asset['id'],
                    'name' => (string) $asset['name'],
                    'category_id' => $asset['category_id'] !== null ? (int) $asset['category_id'] : null,
                    'acquisition_cost' => (float) $asset['acquisition_cost'],
                    'acquisition_date' => $asset['acquisition_date'],
                    'useful_life_months' => array_key_exists('useful_life_months', $asset) && $asset['useful_life_months'] !== null
                        ? (int) $asset['useful_life_months']
                        : null,
                    'accumulated_depreciation' => (float) $asset['accumulated_depreciation'],
                ];
            }
        }

        return ['data' => $data];
    }

    public function actionCreate()
    {
        $this->assertWriteAccess();
        $body = $this->jsonBody();

        $date = $this->resolveDate((string) ($body['date'] ?? ''), true);
        $accounts = $this->accountsById();
        $meta = $this->accountMeta();

        $assetsInput = $this->collectBalances($body['assets'] ?? [], 'asset', $accounts);
        $liabilitiesInput = $this->collectBalances($body['liabilities'] ?? [], 'liability', $accounts);

        $payables = $this->collectDetails(
            $body['payables'] ?? [],
            'payable',
            $accounts,
            $meta['default_payable_id'],
            $date,
        );
        $receivables = $this->collectDetails(
            $body['receivables'] ?? [],
            'receivable',
            $accounts,
            $meta['default_receivable_id'],
            $date,
        );

        $detailTotals = [];
        foreach (array_merge($payables, $receivables) as $row) {
            $id = (int) $row['account_id'];
            $detailTotals[$id] = ($detailTotals[$id] ?? 0.0) + (float) $row['amount'];
        }

        // Cocokkan nominal akun dengan jumlah rincian (aturan sama seperti finance).
        $inputsByAccount = $assetsInput + $liabilitiesInput;
        foreach ($detailTotals as $accountId => $detailSum) {
            $input = (float) ($inputsByAccount[$accountId] ?? 0);
            if ($input > 0 && abs($input - $detailSum) > 0.009) {
                $account = $accounts[$accountId] ?? null;
                $label = $account ? ($account['code'] . ' ' . $account['name']) : ("#{$accountId}");
                throw new ValidationException([], sprintf(
                    'Akun %s: nominal %s vs jumlah rincian %s. Samakan angkanya, atau kosongkan nominal akun.',
                    $label,
                    number_format($input, 2, ',', '.'),
                    number_format($detailSum, 2, ',', '.'),
                ));
            }
        }

        $fixedRows = $this->collectFixedAssets($body['fixed_assets'] ?? [], $date);
        if ($fixedRows !== [] && !$this->hasColumn('assets_assets', 'opening_move_id')) {
            throw new ValidationException([], 'Jalankan migrasi migrate-opening-assets.sql dulu untuk menyimpan aset tetap dari saldo awal.');
        }

        $lines = [];

        foreach ($assetsInput as $accountId => $amount) {
            if (isset($detailTotals[$accountId])) {
                continue;
            }
            if ($amount > 0) {
                $lines[] = [
                    'account_id' => $accountId,
                    'name' => null,
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => $amount,
                    'credit' => 0.0,
                ];
            }
        }
        foreach ($liabilitiesInput as $accountId => $amount) {
            if (isset($detailTotals[$accountId])) {
                continue;
            }
            if ($amount > 0) {
                $lines[] = [
                    'account_id' => $accountId,
                    'name' => null,
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => 0.0,
                    'credit' => $amount,
                ];
            }
        }

        foreach ($receivables as $row) {
            $lines[] = [
                'account_id' => (int) $row['account_id'],
                'name' => $row['name'],
                'reference' => self::DETAIL_REFERENCE,
                'date_maturity' => $row['due_date'],
                'debit' => (float) $row['amount'],
                'credit' => 0.0,
            ];
        }
        foreach ($payables as $row) {
            $lines[] = [
                'account_id' => (int) $row['account_id'],
                'name' => $row['name'],
                'reference' => self::DETAIL_REFERENCE,
                'date_maturity' => $row['due_date'],
                'debit' => 0.0,
                'credit' => (float) $row['amount'],
            ];
        }

        if ($fixedRows !== []) {
            if ($meta['fixed_asset'] === null) {
                throw new ValidationException([], 'Belum ada akun aset tetap (account_type = asset_fixed) untuk menampung aset tetap.');
            }
            $fixedAccountId = (int) $meta['fixed_asset']['id'];
            $accumAccountId = $meta['accumulated'] !== null ? (int) $meta['accumulated']['id'] : $fixedAccountId;
            $totalCost = 0.0;
            $totalAccum = 0.0;
            foreach ($fixedRows as $row) {
                $totalCost += (float) $row['acquisition_cost'];
                $totalAccum += (float) $row['accumulated_depreciation'];
            }
            if ($totalCost > 0) {
                $lines[] = [
                    'account_id' => $fixedAccountId,
                    'name' => 'Aset tetap',
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => round($totalCost, 2),
                    'credit' => 0.0,
                ];
            }
            if ($totalAccum > 0) {
                $lines[] = [
                    'account_id' => $accumAccountId,
                    'name' => 'Akumulasi penyusutan',
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => 0.0,
                    'credit' => round($totalAccum, 2),
                ];
            }
        }

        $totalDebit = 0.0;
        $totalCredit = 0.0;
        foreach ($lines as $line) {
            $totalDebit += (float) $line['debit'];
            $totalCredit += (float) $line['credit'];
        }
        if ($totalDebit <= 0 && $totalCredit <= 0) {
            throw new ValidationException([], 'Isi minimal satu saldo akun, aset tetap, atau rincian hutang/piutang.');
        }

        $modalAccount = $meta['modal'];
        if ($modalAccount === null) {
            throw new ValidationException([], 'Belum ada akun ekuitas (Modal Pemilik) untuk auto-balance saldo awal.');
        }

        $modalAmount = round($totalDebit - $totalCredit, 2);
        if (abs($modalAmount) > 0.009) {
            if ($modalAmount > 0) {
                $lines[] = [
                    'account_id' => (int) $modalAccount['id'],
                    'name' => 'Modal Pemilik',
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => 0.0,
                    'credit' => $modalAmount,
                ];
                $totalCredit = round($totalCredit + $modalAmount, 2);
            } else {
                $lines[] = [
                    'account_id' => (int) $modalAccount['id'],
                    'name' => 'Modal Pemilik',
                    'reference' => self::REFERENCE,
                    'date_maturity' => null,
                    'debit' => abs($modalAmount),
                    'credit' => 0.0,
                ];
                $totalDebit = round($totalDebit + abs($modalAmount), 2);
            }
        }

        $journalId = $this->resolveJournalId();
        if ($journalId === null) {
            throw new ValidationException([], 'Belum ada jurnal umum (type=general) untuk menampung saldo awal.');
        }

        $db = Yii::$app->db;
        $currencyId = $meta['base_currency_id'];
        $companyId = $this->currentCompanyId();
        $userId = Yii::$app->access?->currentUserId();
        $now = gmdate('Y-m-d H:i:s');
        $existing = $this->findOpeningMove();

        $transaction = $db->beginTransaction();
        try {
            if ($existing !== null) {
                $moveId = (int) $existing['id'];
                $this->updateRow('accounts_account_moves', [
                    'journal_id' => $journalId,
                    'name' => self::MOVE_NAME,
                    'reference' => self::REFERENCE,
                    'state' => 'posted',
                    'move_type' => 'entry',
                    'date' => $date,
                    'invoice_date' => $date,
                    'company_id' => $companyId,
                    'currency_id' => $currencyId,
                    'amount_untaxed' => round($totalDebit, 2),
                    'amount_total' => round($totalDebit, 2),
                    'updated_at' => $now,
                ], ['id' => $moveId]);

                $db->createCommand()->delete('accounts_account_move_lines', ['move_id' => $moveId])->execute();
            } else {
                $moveId = $this->insertRow('accounts_account_moves', [
                    'journal_id' => $journalId,
                    'name' => self::MOVE_NAME,
                    'reference' => self::REFERENCE,
                    'state' => 'posted',
                    'move_type' => 'entry',
                    'date' => $date,
                    'invoice_date' => $date,
                    'company_id' => $companyId,
                    'currency_id' => $currencyId,
                    'creator_id' => $userId,
                    'amount_untaxed' => round($totalDebit, 2),
                    'amount_total' => round($totalDebit, 2),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            foreach ($lines as $line) {
                $balance = round((float) $line['debit'] - (float) $line['credit'], 2);
                $this->insertRow('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'journal_id' => $journalId,
                    'company_id' => $companyId,
                    'company_currency_id' => $currencyId,
                    'account_id' => (int) $line['account_id'],
                    'currency_id' => $currencyId,
                    'name' => $line['name'],
                    'reference' => $line['reference'],
                    'display_type' => 'product',
                    'date' => $date,
                    'date_maturity' => $line['date_maturity'],
                    'debit' => round((float) $line['debit'], 2),
                    'credit' => round((float) $line['credit'], 2),
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'amount_residual' => $balance,
                    'amount_residual_currency' => $balance,
                    'parent_state' => 'posted',
                    'creator_id' => $userId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($this->hasColumn('assets_assets', 'opening_move_id')) {
                $db->createCommand()->delete('assets_assets', ['opening_move_id' => $moveId])->execute();
                foreach ($fixedRows as $row) {
                    $this->insertRow('assets_assets', [
                        'name' => $row['name'],
                        'category_id' => $row['category_id'],
                        'company_id' => $companyId,
                        'currency_id' => $currencyId,
                        'state' => 'in_use',
                        'acquisition_date' => $row['acquisition_date'],
                        'acquisition_cost' => $row['acquisition_cost'],
                        'salvage_value' => 0,
                        'accumulated_depreciation' => $row['accumulated_depreciation'],
                        'useful_life_months' => $row['useful_life_months'],
                        'opening_move_id' => $moveId,
                        'creator_id' => $userId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        Yii::$app->response->setStatusCode(201);

        return [
            'data' => [
                'id' => $moveId,
                'date' => $date,
                'reference' => self::REFERENCE,
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'lines' => count($lines),
                'fixed_assets' => count($fixedRows),
            ],
            'message' => $existing !== null
                ? 'Koreksi saldo awal disimpan — jurnal pembuka yang sama diperbarui.'
                : 'Saldo awal tersimpan dan jurnal pembuka sudah diposting.',
        ];
    }

    public function actionDelete()
    {
        $this->assertWriteAccess();
        $move = $this->findOpeningMove();
        if ($move === null) {
            throw new ValidationException([], 'Belum ada jurnal saldo awal yang tersimpan.');
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $moveId = (int) $move['id'];
            if ($this->hasColumn('assets_assets', 'opening_move_id')) {
                $db->createCommand()->delete('assets_assets', ['opening_move_id' => $moveId])->execute();
            }
            $db->createCommand()->delete('accounts_account_move_lines', ['move_id' => $moveId])->execute();
            $db->createCommand()->delete('accounts_account_moves', ['id' => $moveId])->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return ['message' => 'Jurnal saldo awal dihapus.'];
    }

    private function assertViewAccess(): void
    {
        $access = Yii::$app->access;
        if (
            !$access->can('view_any_account_account')
            && !$access->can('view_account_account')
            && !$access->can('view_any_account_invoice')
            && !$access->can('create_account_invoice')
            && !$access->can('update_account_invoice')
        ) {
            throw new \yii\web\ForbiddenHttpException('This action is unauthorized.');
        }
    }

    private function assertWriteAccess(): void
    {
        $access = Yii::$app->access;
        if (
            !$access->can('create_account_account')
            && !$access->can('update_account_account')
            && !$access->can('create_account_invoice')
            && !$access->can('update_account_invoice')
        ) {
            throw new \yii\web\ForbiddenHttpException('This action is unauthorized.');
        }
    }

    private function findOpeningMove(): ?array
    {
        $query = (new Query())
            ->from('accounts_account_moves')
            ->where(['move_type' => 'entry', 'state' => 'posted'])
            ->andWhere(['or',
                ['like', 'reference', self::REFERENCE],
                ['like', 'name', 'Saldo Awal'],
            ])
            ->orderBy(['id' => SORT_DESC]);
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $query->andWhere(['deleted_at' => null]);
        }
        $row = $query->one();

        return $row ?: null;
    }

    /** @return array<int,array<string,mixed>> */
    private function accountsById(): array
    {
        $rows = (new Query())
            ->from('accounts_accounts')
            ->select(['id', 'code', 'name', 'account_type'])
            ->orderBy(['code' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /** @param array<int,array<string,mixed>> $accounts @return array<string,float> */
    private function currentBalances(array $accounts): array
    {
        $out = [];
        try {
            $query = (new Query())
                ->from(['l' => 'accounts_account_move_lines'])
                ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
                ->where(['m.state' => 'posted'])
                ->select([
                    'account_id' => 'l.account_id',
                    'debit' => 'COALESCE(SUM(l.debit), 0)',
                    'credit' => 'COALESCE(SUM(l.credit), 0)',
                ])
                ->groupBy(['l.account_id']);
            if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
                $query->andWhere(['m.deleted_at' => null]);
            }
            if ($this->hasColumn('accounts_account_move_lines', 'deleted_at')) {
                $query->andWhere(['l.deleted_at' => null]);
            }
            foreach ($query->all() as $row) {
                $id = (int) $row['account_id'];
                $type = (string) ($accounts[$id]['account_type'] ?? '');
                $debit = (float) $row['debit'];
                $credit = (float) $row['credit'];
                $value = (str_starts_with($type, 'liability') || str_starts_with($type, 'equity') || str_starts_with($type, 'income'))
                    ? $credit - $debit
                    : $debit - $credit;
                if (abs($value) > 0.0001) {
                    $out[(string) $id] = round($value, 2);
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $out;
    }

    private function accountMeta(): array
    {
        $accounts = array_values($this->accountsById());

        $pick = static function (callable $filter) use ($accounts): ?array {
            foreach ($accounts as $account) {
                if ($filter($account)) {
                    return [
                        'id' => (int) $account['id'],
                        'code' => $account['code'],
                        'name' => $account['name'],
                    ];
                }
            }
            return null;
        };

        $equityTypes = static fn ($a) => str_starts_with((string) $a['account_type'], 'equity');
        $modal = $pick(static fn ($a) => $equityTypes($a) && (bool) preg_match('/capital|modal/i', (string) $a['name']))
            ?? $pick($equityTypes);

        $fixed = $pick(static fn ($a) => $a['account_type'] === 'asset_fixed' && (bool) preg_match('/fixed asset|aset tetap/i', (string) $a['name']))
            ?? $pick(static fn ($a) => $a['account_type'] === 'asset_fixed');

        $accumulated = $pick(static fn ($a) => $a['account_type'] === 'asset_fixed' && (bool) preg_match('/accumulated|akumulasi|penyusutan/i', (string) $a['name']));

        $defaultPayable = $pick(static fn ($a) => $a['account_type'] === 'liability_payable')
            ?? $pick(static fn ($a) => str_starts_with((string) $a['account_type'], 'liability'));

        $defaultReceivable = $pick(static fn ($a) => $a['account_type'] === 'asset_receivable');

        return [
            'modal' => $modal,
            'fixed_asset' => $fixed,
            'accumulated' => $accumulated,
            'default_payable_id' => $defaultPayable !== null ? (int) $defaultPayable['id'] : null,
            'default_receivable_id' => $defaultReceivable !== null ? (int) $defaultReceivable['id'] : null,
            'base_currency_id' => (new CurrencyRateService())->baseCurrencyId(),
        ];
    }

    /**
     * @param mixed $raw
     * @param array<int,array<string,mixed>> $accounts
     * @return array<int,float>
     */
    private function collectBalances($raw, string $kind, array $accounts): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $accountId = (int) ($row['account_id'] ?? 0);
            $amount = $this->amount($row['amount'] ?? 0, 'Nominal baris ' . ($index + 1));
            if ($amount <= 0) {
                continue;
            }
            $account = $accounts[$accountId] ?? null;
            if ($account === null) {
                throw new ValidationException([], "Akun baris " . ($index + 1) . ' tidak ditemukan.');
            }
            $type = (string) $account['account_type'];
            if ($kind === 'asset' && !str_starts_with($type, 'asset')) {
                throw new ValidationException([], "Akun {$account['code']} bukan akun aset.");
            }
            if ($kind === 'liability' && !str_starts_with($type, 'liability')) {
                throw new ValidationException([], "Akun {$account['code']} bukan akun liabilitas.");
            }
            $out[$accountId] = round(($out[$accountId] ?? 0.0) + $amount, 2);
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @param array<int,array<string,mixed>> $accounts
     * @return array<int,array<string,mixed>>
     */
    private function collectDetails($raw, string $kind, array $accounts, ?int $defaultAccountId, string $openingDate): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = $this->amount($row['amount'] ?? 0, 'Nominal rincian ' . ($index + 1));
            if ($amount <= 0) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                throw new ValidationException([], "Nama pihak rincian baris " . ($index + 1) . ' wajib diisi.');
            }
            $accountId = (int) ($row['account_id'] ?? 0);
            if ($accountId <= 0 && $defaultAccountId !== null) {
                $accountId = $defaultAccountId;
            }
            $account = $accounts[$accountId] ?? null;
            if ($account === null) {
                throw new ValidationException([], "Akun rincian baris " . ($index + 1) . ' tidak ditemukan.');
            }
            $type = (string) $account['account_type'];
            if ($kind === 'payable' && !str_starts_with($type, 'liability')) {
                throw new ValidationException([], "Rincian hutang baris " . ($index + 1) . ' harus memakai akun liabilitas.');
            }
            if ($kind === 'receivable' && !str_starts_with($type, 'asset')) {
                throw new ValidationException([], "Rincian piutang baris " . ($index + 1) . ' harus memakai akun aset.');
            }
            $dueDate = $this->resolveDate((string) ($row['due_date'] ?? ''), false);
            $out[] = [
                'name' => $name,
                'amount' => $amount,
                'due_date' => $dueDate,
                'account_id' => $accountId,
            ];
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return array<int,array<string,mixed>>
     */
    private function collectFixedAssets($raw, string $openingDate): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $cost = $this->amount($row['acquisition_cost'] ?? 0, 'Harga perolehan aset tetap ' . ($index + 1));
            $accum = $this->amount($row['accumulated_depreciation'] ?? 0, 'Akumulasi penyusutan ' . ($index + 1));
            if ($name === '' && $cost <= 0 && $accum <= 0) {
                continue;
            }
            if ($name === '') {
                throw new ValidationException([], 'Nama aset tetap baris ' . ($index + 1) . ' wajib diisi.');
            }
            if ($accum > $cost + 0.009) {
                throw new ValidationException([], "Akumulasi penyusutan {$name} tidak boleh melebihi harga perolehan.");
            }
            $categoryId = isset($row['category_id']) && $row['category_id'] !== '' && $row['category_id'] !== null
                ? (int) $row['category_id']
                : null;
            if ($categoryId !== null) {
                $exists = (new Query())->from('assets_categories')->where(['id' => $categoryId])->exists();
                if (!$exists) {
                    $categoryId = null;
                }
            }
            $acqDate = $this->resolveDate((string) ($row['acquisition_date'] ?? ''), false) ?? $openingDate;
            $life = (int) ($row['useful_life_months'] ?? 0);
            if ($life < 0) {
                $life = 0;
            }
            $out[] = [
                'name' => $name,
                'category_id' => $categoryId,
                'acquisition_cost' => $cost,
                'acquisition_date' => $acqDate,
                'useful_life_months' => $life,
                'accumulated_depreciation' => $accum,
            ];
        }

        return $out;
    }

    private function amount($value, string $label): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (!is_numeric($value)) {
            throw new ValidationException([], "{$label} harus berupa angka.");
        }
        $number = (float) $value;
        if ($number < 0) {
            throw new ValidationException([], "{$label} tidak boleh negatif.");
        }

        return round($number, 2);
    }

    private function resolveDate(string $value, bool $allowEmptyToday): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return $allowEmptyToday ? gmdate('Y-m-d') : null;
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            throw new ValidationException(['date' => ['Tanggal harus berformat YYYY-MM-DD.']]);
        }

        return $value;
    }

    private function resolveJournalId(): ?int
    {
        $query = (new Query())
            ->from('accounts_journals')
            ->where(['type' => 'general']);
        if ($this->hasColumn('accounts_journals', 'deleted_at')) {
            $query->andWhere(['deleted_at' => null]);
        }
        $id = $query->select('id')->scalar();
        if ($id !== false && $id !== null) {
            return (int) $id;
        }

        $fallback = (new Query())->from('accounts_journals');
        if ($this->hasColumn('accounts_journals', 'deleted_at')) {
            $fallback->andWhere(['deleted_at' => null]);
        }
        $id = $fallback->select('id')->scalar();

        return ($id !== false && $id !== null) ? (int) $id : null;
    }

    private function currentCompanyId(): ?int
    {
        $ids = Yii::$app->access?->activeCompanyIds() ?? [];

        return $ids !== [] ? (int) reset($ids) : null;
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            return Yii::$app->db->getTableSchema($table, true)?->getColumn($column) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function insertRow(string $table, array $data): int
    {
        $db = Yii::$app->db;
        $schema = $db->getTableSchema($table, true);
        if ($schema === null) {
            throw new ValidationException([], "Tabel {$table} tidak ditemukan.");
        }
        foreach (array_keys($data) as $column) {
            if ($schema->getColumn($column) === null) {
                unset($data[$column]);
            }
        }
        $db->createCommand()->insert($table, $data)->execute();

        return (int) $db->getLastInsertID();
    }

    private function updateRow(string $table, array $data, array $condition): void
    {
        $db = Yii::$app->db;
        $schema = $db->getTableSchema($table, true);
        if ($schema === null) {
            throw new ValidationException([], "Tabel {$table} tidak ditemukan.");
        }
        foreach (array_keys($data) as $column) {
            if ($schema->getColumn($column) === null) {
                unset($data[$column]);
            }
        }
        $db->createCommand()->update($table, $data, $condition)->execute();
    }

    /** @return array<string,mixed> */
    private function jsonBody(): array
    {
        $raw = Yii::$app->request->getRawBody();
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : (array) Yii::$app->request->post();
    }
}
