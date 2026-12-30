<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Transfer dana antar akun kas/bank (tiruan /transfer-rekening finansial).
 *
 * Jurnal:
 *  - Dr akun tujuan            = nominal
 *  - Cr akun asal              = nominal + biaya admin
 *  - Dr akun beban biaya admin = biaya admin (bila > 0)
 * Transfer murni bukan pendapatan/beban; net kas antar rekening = 0 (tanpa biaya).
 */
class CashTransferService
{
    public function create(array $input): array
    {
        $date = $this->normalizeDate((string) ($input['date'] ?? '')) ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ValidationException(['date' => ['Tanggal transfer tidak boleh di masa depan.']]);
        }

        $companyId = $this->resolveCompanyId($input['company_id'] ?? null);
        $currencyId = $this->resolveCurrencyId($companyId, $input['currency_id'] ?? null);
        $creatorId = Yii::$app->access?->currentUserId();
        $now = date('Y-m-d H:i:s');

        $fromId = isset($input['from_account_id']) ? (int) $input['from_account_id'] : 0;
        $toId = isset($input['to_account_id']) ? (int) $input['to_account_id'] : 0;
        if ($fromId <= 0 || $toId <= 0) {
            throw new ValidationException(['from_account_id' => ['Rekening asal dan tujuan wajib dipilih.']]);
        }
        if ($fromId === $toId) {
            throw new ValidationException(['to_account_id' => ['Rekening tujuan harus berbeda dari rekening asal.']]);
        }
        $from = $this->cashAccount($fromId, 'from_account_id');
        $to = $this->cashAccount($toId, 'to_account_id');

        $amount = $this->number($input['amount'] ?? 0, 'amount');
        if ($amount <= 0) {
            throw new ValidationException(['amount' => ['Nominal transfer harus lebih dari nol.']]);
        }
        $amount = round($amount, 4);
        $adminFee = $this->number($input['admin_fee'] ?? 0, 'admin_fee');
        if ($adminFee < 0) {
            throw new ValidationException(['admin_fee' => ['Biaya admin tidak boleh negatif.']]);
        }
        $adminFee = round($adminFee, 4);

        $adminAccountId = null;
        if ($adminFee > 0.0001) {
            $adminAccountId = $this->resolveAdminFeeAccount($input['admin_account_id'] ?? null);
        }

        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            $description = 'Transfer rekening: ' . $from['name'] . ' ke ' . $to['name'];
        }

        $journal = $this->resolveJournal($companyId);
        $journalId = (int) $journal['id'];
        $moveName = AccountPoster::nextMoveName($journalId, (string) ($journal['code'] ?? 'MOVE'), $date, $companyId);
        $reference = SequenceService::next('account.transfer.' . $companyId, null, [
            'name' => 'Transfer Rekening',
            'prefix' => 'TRF/%(year)/',
            'padding' => 5,
            'initial_from' => [
                'table' => 'account_transfers',
                'column' => 'reference',
                'pattern' => '#^TRF/\d{4}/(\d+)$#',
            ],
        ], $date);

        $totalOut = round($amount + $adminFee, 4);
        $lines = [
            [
                'account_id' => $toId,
                'debit' => $amount,
                'credit' => 0.0,
                'name' => $description,
                'display_type' => 'product',
                'amount_residual' => 0.0,
                'reconciled' => 0,
            ],
        ];
        if ($adminFee > 0.0001) {
            $lines[] = [
                'account_id' => $adminAccountId,
                'debit' => $adminFee,
                'credit' => 0.0,
                'name' => 'Biaya admin transfer ' . $reference,
                'display_type' => 'product',
                'amount_residual' => 0.0,
                'reconciled' => 0,
            ];
        }
        $lines[] = [
            'account_id' => $fromId,
            'debit' => 0.0,
            'credit' => $totalOut,
            'name' => $description,
            'display_type' => 'product',
            'amount_residual' => 0.0,
            'reconciled' => 0,
        ];
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += $line['debit'];
            $credit += $line['credit'];
        }
        if (abs($debit - $credit) > 0.0001) {
            throw new ValidationException([], 'Jurnal transfer tidak seimbang.');
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('account_transfers', [
                'reference' => $reference,
                'date' => $date,
                'from_account_id' => $fromId,
                'to_account_id' => $toId,
                'amount' => $amount,
                'admin_fee' => $adminFee,
                'admin_account_id' => $adminAccountId,
                'description' => $description,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $transferId = (int) $db->getLastInsertID();

            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $journalId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => null,
                'creator_id' => $creatorId,
                'name' => $moveName,
                'reference' => $reference,
                'invoice_origin' => $reference,
                'state' => 'posted',
                'move_type' => 'entry',
                'payment_state' => 'paid',
                'date' => $date,
                'invoice_date' => null,
                'invoice_date_due' => null,
                'amount_untaxed' => 0,
                'amount_tax' => 0,
                'amount_total' => $totalOut,
                'amount_residual' => 0,
                'amount_untaxed_signed' => 0,
                'amount_tax_signed' => 0,
                'amount_total_signed' => $totalOut,
                'amount_residual_signed' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $moveId = (int) $db->getLastInsertID();

            foreach ($lines as $line) {
                $balance = round($line['debit'] - $line['credit'], 4);
                $lineAmount = max($line['debit'], $line['credit']);
                $db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'journal_id' => $journalId,
                    'company_id' => $companyId,
                    'company_currency_id' => $currencyId,
                    'currency_id' => $currencyId,
                    'account_id' => $line['account_id'],
                    'partner_id' => null,
                    'creator_id' => $creatorId,
                    'name' => $line['name'],
                    'reference' => $reference,
                    'parent_state' => 'posted',
                    'display_type' => $line['display_type'],
                    'date' => $date,
                    'quantity' => 1,
                    'price_unit' => $lineAmount,
                    'price_subtotal' => $lineAmount,
                    'price_total' => $lineAmount,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'amount_residual' => $line['amount_residual'],
                    'reconciled' => $line['reconciled'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
            }

            $db->createCommand()->update('account_transfers', [
                'move_id' => $moveId,
                'updated_at' => $now,
            ], ['id' => $transferId])->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'id' => $transferId,
            'reference' => $reference,
            'move_id' => $moveId,
            'move_name' => $moveName,
            'amount' => $amount,
            'admin_fee' => $adminFee,
            'total_out' => $totalOut,
        ];
    }

    private function cashAccount(int $accountId, string $field): array
    {
        $row = (new Query())
            ->from('accounts_accounts')
            ->where(['id' => $accountId])
            ->select(['id', 'name', 'account_type'])
            ->one();
        if (!$row) {
            throw new ValidationException([$field => ['Akun kas/bank tidak ditemukan.']]);
        }
        if ((string) $row['account_type'] !== 'asset_cash') {
            throw new ValidationException([$field => ['Akun yang dipilih bukan akun kas/bank.']]);
        }

        return $row;
    }

    private function resolveAdminFeeAccount($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            $row = (new Query())->from('accounts_accounts')->where(['id' => (int) $raw])->select(['id', 'account_type'])->one();
            if (!$row || !str_starts_with((string) $row['account_type'], 'expense')) {
                throw new ValidationException(['admin_account_id' => ['Akun biaya admin harus akun beban (expense).']]);
            }
            return (int) $row['id'];
        }
        $rows = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'expense'])
            ->select(['id', 'code', 'name'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($rows as $row) {
            if (($row['code'] ?? '') === '600000') return (int) $row['id'];
        }
        foreach ($rows as $row) {
            if (preg_match('/administrasi|admin|bank/i', (string) ($row['name'] ?? ''))) {
                return (int) $row['id'];
            }
        }
        if ($rows !== []) {
            return (int) $rows[0]['id'];
        }

        throw new ValidationException(['admin_account_id' => ['Akun beban biaya admin belum tersedia di Bagan Akun.']]);
    }

    private function resolveJournal(int $companyId): array
    {
        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['type' => 'general'])
            ->andWhere(['or', ['company_id' => $companyId], ['company_id' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if (!$journal) {
            $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        }
        if (!$journal) {
            throw new ValidationException([], 'Jurnal umum (type general) belum tersedia untuk transfer rekening.');
        }

        return $journal;
    }

    private function resolveCompanyId($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            return (int) $raw;
        }
        $ids = Yii::$app->access?->activeCompanyIds() ?? [];
        if ($ids !== []) {
            return (int) $ids[0];
        }
        $id = (new Query())->from('companies')->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $id ? (int) $id : 1;
    }

    private function resolveCurrencyId(int $companyId, $raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            return (int) $raw;
        }
        $id = (new Query())->from('companies')->select('currency_id')->where(['id' => $companyId])->scalar();

        return $id ? (int) $id : (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 1);
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function number($value, string $field): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (!is_numeric($value)) {
            throw new ValidationException([$field => ['Nilai harus berupa angka.']]);
        }
        $float = (float) $value;
        if (!is_finite($float)) {
            throw new ValidationException([$field => ['Nilai harus berupa angka.']]);
        }

        return $float;
    }
}
