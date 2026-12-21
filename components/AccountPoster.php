<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Posting jurnal sederhana (port perilaku `Account` facade: computeAccountMove + post).
 *
 * Alur:
 *  - hanya entry `draft` yang bisa diposting (dan `posted` yang bisa di-reset ke draft);
 *  - baris yang belum punya akun diresolusi (produk → journal → fallback per tipe akun);
 *  - baris yang debit/credit-nya masih 0 diisi sesuai tipe akun & arah move;
 *  - selisih (pajak, pembulatan) ditutup dengan satu baris lawan ke akun piutang/utang;
 *  - nomor dokumen diisi dari tabel `sequences` bila masih kosong;
 *  - `amount_untaxed/tax/total` dihitung ulang dari baris, `state` → `posted`.
 *
 * Belum diport: rekonsiliasi pembayaran, lock date, dan posting otomatis COGS/stok.
 */
class AccountPoster
{
    /** Akun default per tipe (dipakai bila produk/journal tidak menentukan). */
    private const TYPE_FALLBACK = [
        'income' => ['income', 'income_other'],
        'expense' => ['expense', 'expense_direct_cost', 'expense'],
        'receivable' => ['asset_receivable', 'asset_current'],
        'payable' => ['liability_payable', 'liability_current'],
    ];

    public function post(int $moveId): array
    {
        $db = Yii::$app->db;
        $move = $this->move($moveId);

        if ((string) $move['state'] !== 'draft') {
            throw new ValidationException([], 'Only draft entries can be posted.');
        }

        if ($this->validDate((string) ($move['date'] ?? '')) === null) {
            throw new ValidationException(['date' => ['The entry date is invalid.']]);
        }

        $lines = $this->lines($moveId);
        if ($lines === []) {
            throw new ValidationException([], 'This entry has no lines to post.');
        }

        foreach ($lines as $line) {
            foreach (['debit', 'credit', 'price_unit', 'price_subtotal', 'price_total', 'quantity', 'discount'] as $column) {
                $value = $line[$column] ?? 0;
                if (!is_numeric($value) || !is_finite((float) $value)) {
                    throw new ValidationException([], "Line amount '{$column}' must be a finite number.");
                }
                if ((float) $value < 0) {
                    throw new ValidationException([], "Line amount '{$column}' must not be negative.");
                }
            }
        }

        $isOutgoing = in_array($move['move_type'], ['out_invoice', 'out_refund'], true);
        $isRefund = in_array($move['move_type'], ['out_refund', 'in_refund'], true);
        $counterAccount = $this->counterAccount($move, $isOutgoing);

        $transaction = $db->beginTransaction();
        try {
            foreach ($lines as $line) {
                $accountId = $line['account_id'] !== null
                    ? (int) $line['account_id']
                    : $this->lineAccount($move, $line, $isOutgoing);

                if ($accountId === null || !$this->accountExists($accountId)) {
                    throw new ValidationException([], 'Every journal line must reference an existing account.');
                }

                $amount = $this->lineAmount($line);
                $side = $this->sideFor($move, $accountId, $isOutgoing, $isRefund);

                $update = ['account_id' => $accountId, 'parent_state' => 'posted'];

                if ((float) $line['debit'] == 0.0 && (float) $line['credit'] == 0.0) {
                    $update['debit'] = $side === 'debit' ? $amount : 0;
                    $update['credit'] = $side === 'credit' ? $amount : 0;
                    $update['balance'] = $side === 'debit' ? $amount : -$amount;
                    $update['amount_currency'] = $update['balance'];
                }

                $db->createCommand()->update('accounts_account_move_lines', $update, ['id' => (int) $line['id']])->execute();
            }

            $totals = $this->totals($moveId);
            $difference = round($totals['debit'] - $totals['credit'], 4);

            if (abs($difference) > 0.0001) {
                if ($counterAccount === null) {
                    throw new ValidationException([], 'No receivable/payable account is available to balance this entry.');
                }

                $now = date('Y-m-d H:i:s');

                // Pakai ulang baris lawan yang sudah ada (mis. setelah reset-to-draft),
                // supaya posting berulang tidak menumpuk baris piutang/utang.
                $existing = (new Query())->from('accounts_account_move_lines')
                    ->where(['move_id' => $moveId, 'display_type' => 'payment_term'])
                    ->select('id')
                    ->orderBy(['id' => SORT_ASC])
                    ->scalar();

                $counterData = [
                    'journal_id' => $move['journal_id'],
                    'company_id' => $move['company_id'],
                    'company_currency_id' => $move['currency_id'],
                    'currency_id' => $move['currency_id'],
                    'partner_id' => $move['partner_id'],
                    'account_id' => $counterAccount,
                    'name' => $move['invoice_origin'] ?? 'Balancing entry',
                    'parent_state' => 'posted',
                    'display_type' => 'payment_term',
                    'date' => $move['date'],
                    'debit' => $difference < 0 ? abs($difference) : 0,
                    'credit' => $difference > 0 ? $difference : 0,
                    'balance' => $difference < 0 ? abs($difference) : -$difference,
                    'amount_currency' => $difference < 0 ? abs($difference) : -$difference,
                    'price_unit' => abs($difference),
                    'price_subtotal' => abs($difference),
                    'price_total' => abs($difference),
                    'quantity' => 1,
                    'updated_at' => $now,
                ];

                if ($existing) {
                    $db->createCommand()->update('accounts_account_move_lines', $counterData, ['id' => (int) $existing])->execute();
                } else {
                    $counterData['move_id'] = $moveId;
                    $counterData['creator_id'] = Yii::$app->access?->currentUserId();
                    $counterData['created_at'] = $now;
                    $db->createCommand()->insert('accounts_account_move_lines', $counterData)->execute();
                }
            }

            $totals = $this->totals($moveId);
            if (abs($totals['debit'] - $totals['credit']) > 0.0001) {
                throw new ValidationException([], 'Journal entry is not balanced: total debit must equal total credit.');
            }
            if ($totals['debit'] <= 0) {
                throw new ValidationException([], 'Journal entry has no debit/credit amount.');
            }

            $name = (string) ($move['name'] ?? '');
            if ($name === '') {
                $name = self::nextMoveName((int) $move['journal_id'], $this->journalCode($move['journal_id']), (string) ($move['date'] ?? ''), $move['company_id'] !== null ? (int) $move['company_id'] : null);
            }

            $db->createCommand()->update('accounts_account_moves', [
                'state' => 'posted',
                'name' => $name,
                'amount_untaxed' => $totals['untaxed'],
                'amount_tax' => $totals['tax'],
                'amount_total' => $totals['total'],
                'amount_residual' => $totals['total'],
                'amount_untaxed_signed' => $totals['untaxed'],
                'amount_tax_signed' => $totals['tax'],
                'amount_total_signed' => $totals['total'],
                'updated_at' => date('Y-m-d H:i:s'),
            ], ['id' => $moveId])->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'id' => $moveId,
            'name' => $name,
            'state' => 'posted',
            'debit' => $totals['debit'],
            'credit' => $totals['credit'],
            'amount_untaxed' => $totals['untaxed'],
            'amount_tax' => $totals['tax'],
            'amount_total' => $totals['total'],
            'lines' => count($this->lines($moveId)),
        ];
    }

    public function resetToDraft(int $moveId): array
    {
        $db = Yii::$app->db;
        $move = $this->move($moveId);

        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Only posted entries can be reset to draft.');
        }

        if (in_array((string) ($move['payment_state'] ?? ''), ['paid', 'partial', 'in_payment'], true)
            || round((float) $move['amount_residual'], 4) < round((float) $move['amount_total'], 4) - 0.0001) {
            throw new ValidationException([], 'Documents that already have payments cannot be reset to draft.');
        }

        $db->createCommand()->update('accounts_account_move_lines', ['parent_state' => 'draft'], ['move_id' => $moveId])->execute();
        $db->createCommand()->update('accounts_account_moves', [
            'state' => 'draft',
            'updated_at' => date('Y-m-d H:i:s'),
        ], ['id' => $moveId])->execute();

        return ['id' => $moveId, 'state' => 'draft'];
    }

    /**
     * Buat entri jurnal berpasangan yang langsung posted.
     *
     * Dipakai modul yang sebelumnya belum masuk buku besar (pengeluaran,
     * penyusutan aset, write-off piutang/hutang). Semua baris wajib punya akun
     * valid, nominal finite/non-negatif, dan total debit = total kredit.
     *
     * @param array{journal_id?:int,company_id?:int,currency_id?:int,partner_id?:int,date?:string,reference?:string,move_type?:string,name?:string} $opts
     * @param array<int,array{account_id:int,debit?:float,credit?:float,name?:string,partner_id?:int,display_type?:string}> $lines
     * @return array{move_id:int,name:string,debit:float,credit:float,line_ids:array<int,int>}
     */
    public function createEntry(array $opts, array $lines): array
    {
        $db = Yii::$app->db;
        $date = $this->validDate((string) ($opts['date'] ?? '')) ?? date('Y-m-d');

        $journalId = isset($opts['journal_id']) ? (int) $opts['journal_id'] : 0;
        $journal = $journalId > 0
            ? (new Query())->from('accounts_journals')->where(['id' => $journalId])->one()
            : (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        if (!$journal) {
            throw new ValidationException([], 'No journal is available for this entry.');
        }
        $journalId = (int) $journal['id'];

        $companyId = isset($opts['company_id']) && $opts['company_id'] !== null
            ? (int) $opts['company_id']
            : ($journal['company_id'] !== null ? (int) $journal['company_id'] : null);
        $currencyId = isset($opts['currency_id']) && $opts['currency_id'] !== null
            ? (int) $opts['currency_id']
            : ($journal['currency_id'] !== null ? (int) $journal['currency_id'] : (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 0));
        if ($currencyId <= 0) {
            throw new ValidationException([], 'No currency is available for this journal entry.');
        }

        if ($lines === []) {
            throw new ValidationException([], 'Journal entry must have at least two lines.');
        }

        $debitTotal = 0.0;
        $creditTotal = 0.0;
        $normalized = [];
        foreach ($lines as $line) {
            $accountId = isset($line['account_id']) ? (int) $line['account_id'] : 0;
            if ($accountId <= 0 || !$this->accountExists($accountId)) {
                throw new ValidationException([], 'Every journal line must reference an existing account.');
            }
            $debit = (float) ($line['debit'] ?? 0);
            $credit = (float) ($line['credit'] ?? 0);
            foreach ([$debit, $credit] as $value) {
                if (!is_finite($value) || $value < 0) {
                    throw new ValidationException([], 'Journal line amounts must be finite and non-negative.');
                }
            }
            if ($debit <= 0 && $credit <= 0) {
                throw new ValidationException([], 'Every journal line must have a debit or credit amount.');
            }
            if ($debit > 0 && $credit > 0) {
                throw new ValidationException([], 'A journal line cannot have both debit and credit.');
            }
            $debitTotal += $debit;
            $creditTotal += $credit;
            $normalized[] = [
                'account_id' => $accountId,
                'debit' => round($debit, 4),
                'credit' => round($credit, 4),
                'name' => isset($line['name']) && $line['name'] !== '' ? (string) $line['name'] : (string) ($opts['reference'] ?? 'Journal entry'),
                'partner_id' => isset($line['partner_id']) && $line['partner_id'] !== null ? (int) $line['partner_id'] : ($opts['partner_id'] ?? null),
                'display_type' => isset($line['display_type']) && $line['display_type'] !== '' ? (string) $line['display_type'] : 'product',
            ];
        }

        if (abs($debitTotal - $creditTotal) > 0.0001) {
            throw new ValidationException([], 'Journal entry is not balanced: total debit must equal total credit.');
        }

        $name = isset($opts['name']) && trim((string) $opts['name']) !== ''
            ? (string) $opts['name']
            : self::nextMoveName($journalId, (string) ($journal['code'] ?? ''), $date, $companyId);

        $now = date('Y-m-d H:i:s');
        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $journalId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => $opts['partner_id'] ?? null,
                'creator_id' => Yii::$app->access?->currentUserId(),
                'name' => $name,
                'reference' => $opts['reference'] ?? null,
                'state' => 'posted',
                'move_type' => $opts['move_type'] ?? 'entry',
                'payment_state' => 'not_paid',
                'date' => $date,
                'amount_untaxed' => 0,
                'amount_tax' => 0,
                'amount_total' => round($debitTotal, 4),
                'amount_residual' => 0,
                'amount_total_signed' => round($debitTotal, 4),
                'amount_total_in_currency_signed' => round($debitTotal, 4),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $moveId = (int) $db->getLastInsertID();

            $lineIds = [];
            foreach ($normalized as $line) {
                $balance = round($line['debit'] - $line['credit'], 4);
                $amount = max($line['debit'], $line['credit']);
                $db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'journal_id' => $journalId,
                    'company_id' => $companyId,
                    'company_currency_id' => $currencyId,
                    'currency_id' => $currencyId,
                    'account_id' => $line['account_id'],
                    'partner_id' => $line['partner_id'],
                    'creator_id' => Yii::$app->access?->currentUserId(),
                    'name' => $line['name'],
                    'parent_state' => 'posted',
                    'display_type' => $line['display_type'],
                    'date' => $date,
                    'quantity' => 1,
                    'price_unit' => $amount,
                    'price_subtotal' => $amount,
                    'price_total' => $amount,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'amount_residual' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
                $lineIds[] = (int) $db->getLastInsertID();
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'move_id' => $moveId,
            'name' => $name,
            'debit' => round($debitTotal, 4),
            'credit' => round($creditTotal, 4),
            'line_ids' => $lineIds,
        ];
    }

    /**
     * Balik jurnal posted: entri baru dengan debit/kredit tertukar dan
     * `reversed_entry_id` menunjuk entri asal. Entri asal tetap posted
     * (jejak audit); pembatalan piutang/hutang memakai tipe refund.
     */
    public function reverse(int $moveId, array $opts = []): array
    {
        $db = Yii::$app->db;
        $move = $this->move($moveId);

        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Only posted entries can be reversed.');
        }

        $existing = (new Query())
            ->from('accounts_account_moves')
            ->where(['reversed_entry_id' => $moveId])
            ->andWhere(['!=', 'state', 'cancel'])
            ->select('id')
            ->scalar();
        if ($existing !== false && $existing !== null) {
            throw new ValidationException([], 'This entry has already been reversed.');
        }

        $lines = $this->lines($moveId);
        if ($lines === []) {
            throw new ValidationException([], 'This entry has no lines to reverse.');
        }

        $date = $this->validDate((string) ($opts['date'] ?? '')) ?? date('Y-m-d');
        $journalId = $move['journal_id'] !== null ? (int) $move['journal_id'] : 0;
        $journal = $journalId > 0
            ? (new Query())->from('accounts_journals')->where(['id' => $journalId])->one()
            : null;
        if (!$journal) {
            $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        }
        if (!$journal) {
            throw new ValidationException([], 'No journal is available for the reversal.');
        }
        $journalId = (int) $journal['id'];
        $companyId = $move['company_id'] !== null ? (int) $move['company_id'] : ($journal['company_id'] !== null ? (int) $journal['company_id'] : null);
        $currencyId = $move['currency_id'] !== null
            ? (int) $move['currency_id']
            : ($journal['currency_id'] !== null ? (int) $journal['currency_id'] : (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 0));
        if ($currencyId <= 0) {
            throw new ValidationException([], 'No currency is available for the reversal.');
        }

        $moveType = match ((string) $move['move_type']) {
            'out_invoice' => 'out_refund',
            'in_invoice' => 'in_refund',
            'out_refund' => 'out_invoice',
            'in_refund' => 'in_invoice',
            default => 'entry',
        };
        $name = self::nextMoveName($journalId, 'R' . (string) ($journal['code'] ?? 'MOVE'), $date, $companyId);
        $reference = 'Reversal of ' . (string) ($move['name'] ?? ('#' . $moveId));
        $now = date('Y-m-d H:i:s');

        $transaction = $db->beginTransaction();
        try {
            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $journalId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => $move['partner_id'],
                'reversed_entry_id' => $moveId,
                'creator_id' => Yii::$app->access?->currentUserId(),
                'name' => $name,
                'reference' => $reference,
                'state' => 'posted',
                'move_type' => $moveType,
                'payment_state' => 'not_paid',
                'date' => $date,
                'invoice_date' => $move['invoice_date'] ?? $date,
                'amount_untaxed' => $move['amount_untaxed'],
                'amount_tax' => $move['amount_tax'],
                'amount_total' => $move['amount_total'],
                'amount_residual' => 0,
                'amount_untaxed_signed' => $move['amount_untaxed_signed'],
                'amount_tax_signed' => $move['amount_tax_signed'],
                'amount_total_signed' => $move['amount_total_signed'],
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $reversalId = (int) $db->getLastInsertID();

            $debitTotal = 0.0;
            $creditTotal = 0.0;
            foreach ($lines as $line) {
                $debit = round((float) $line['credit'], 4);
                $credit = round((float) $line['debit'], 4);
                $debitTotal += $debit;
                $creditTotal += $credit;
                $balance = round($debit - $credit, 4);
                $amountCurrency = -1 * (float) ($line['amount_currency'] ?? $line['balance'] ?? 0);
                if (abs($amountCurrency) < 0.00001) {
                    $amountCurrency = $balance;
                }
                $db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $reversalId,
                    'journal_id' => $journalId,
                    'company_id' => $companyId,
                    'company_currency_id' => $currencyId,
                    'currency_id' => $line['currency_id'] !== null ? (int) $line['currency_id'] : $currencyId,
                    'account_id' => $line['account_id'],
                    'partner_id' => $line['partner_id'],
                    'product_id' => $line['product_id'],
                    'uom_id' => $line['uom_id'],
                    'creator_id' => Yii::$app->access?->currentUserId(),
                    'name' => 'Reversal: ' . (string) ($line['name'] ?? $move['name'] ?? ''),
                    'reference' => $reference,
                    'parent_state' => 'posted',
                    'display_type' => $line['display_type'] ?? 'product',
                    'date' => $date,
                    'quantity' => $line['quantity'],
                    'price_unit' => $line['price_unit'],
                    'discount' => $line['discount'],
                    'price_subtotal' => $line['price_subtotal'],
                    'price_total' => $line['price_total'],
                    'debit' => $debit,
                    'credit' => $credit,
                    'balance' => $balance,
                    'amount_currency' => round($amountCurrency, 4),
                    'amount_residual' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
            }

            if (abs($debitTotal - $creditTotal) > 0.0001) {
                throw new ValidationException([], 'Reversal entry is not balanced.');
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'move_id' => $reversalId,
            'name' => $name,
            'reversed_entry_id' => $moveId,
            'debit' => round($debitTotal, 4),
            'credit' => round($creditTotal, 4),
        ];
    }

    /** Nomor dokumen per jurnal, per perusahaan, per tahun (reset tiap tahun). */
    public static function nextMoveName(int $journalId, ?string $code, ?string $date = null, ?int $companyId = null): string
    {
        $date = self::validDateStatic((string) ($date ?? '')) ?? date('Y-m-d');
        $year = substr($date, 0, 4);
        $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $code) ?: 'MOVE');
        $sequenceCode = 'account.move.' . ($companyId ?? 0) . '.' . $journalId . '.' . $year . '.' . $prefix;
        $pattern = '#^' . preg_quote($prefix . '/' . $year, '#') . '/(\d+)$#';

        return SequenceService::next($sequenceCode, null, [
            'name' => 'Journal ' . $prefix . ' ' . $year,
            'prefix' => $prefix . '/%(year)/',
            'padding' => 5,
            'initial_from' => [
                'table' => 'accounts_account_moves',
                'column' => 'name',
                'pattern' => $pattern,
            ],
        ], $date);
    }

    private static function validDateStatic(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function validDate(string $value): ?string
    {
        return self::validDateStatic($value);
    }

    private function accountExists(int $accountId): bool
    {
        return (new Query())->from('accounts_accounts')->where(['id' => $accountId])->exists();
    }

    private function journalCode($journalId): string
    {
        $code = $journalId !== null
            ? (new Query())->from('accounts_journals')->select('code')->where(['id' => (int) $journalId])->scalar()
            : null;

        return $code !== false && $code !== null && $code !== '' ? (string) $code : 'MOVE';
    }

    private function move(int $moveId): array
    {
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            throw new \yii\web\NotFoundHttpException('Resource not found.');
        }

        return $move;
    }

    private function lines(int $moveId): array
    {
        return (new Query())->from('accounts_account_move_lines')->where(['move_id' => $moveId])->orderBy(['id' => SORT_ASC])->all();
    }

    private function lineAmount(array $line): float
    {
        $subtotal = (float) $line['price_subtotal'];
        if ($subtotal != 0.0) {
            return round(abs($subtotal) + abs((float) $line['price_total'] - (float) $line['price_subtotal']), 4);
        }

        $qty = (float) $line['quantity'];
        $unit = (float) $line['price_unit'] * (1 - ((float) $line['discount'] / 100));

        return round(abs($qty * $unit), 4);
    }

    private function sideFor(array $move, int $accountId, bool $isOutgoing, bool $isRefund): string
    {
        $type = (string) (new Query())->from('accounts_accounts')->select('account_type')->where(['id' => $accountId])->scalar();

        if (in_array($type, self::TYPE_FALLBACK['receivable'], true)) {
            return $isOutgoing ? ($isRefund ? 'credit' : 'debit') : 'credit';
        }
        if (in_array($type, self::TYPE_FALLBACK['payable'], true)) {
            return $isOutgoing ? 'debit' : ($isRefund ? 'debit' : 'credit');
        }
        if (in_array($type, self::TYPE_FALLBACK['income'], true)) {
            return $isOutgoing ? ($isRefund ? 'debit' : 'credit') : 'credit';
        }
        if (in_array($type, self::TYPE_FALLBACK['expense'], true)) {
            return $isOutgoing ? 'debit' : ($isRefund ? 'credit' : 'debit');
        }

        // Akun lain (kas/bank/aset): sisi ditentukan arah dokumen.
        return $isOutgoing ? ($isRefund ? 'credit' : 'debit') : ($isRefund ? 'debit' : 'credit');
    }

    /** Akun baris: produk (income/expense) → akun default jurnal → fallback per tipe akun. */
    private function lineAccount(array $move, array $line, bool $isOutgoing): ?int
    {
        if ($line['product_id'] !== null) {
            $column = $isOutgoing ? 'property_account_income_id' : 'property_account_expense_id';
            $accountId = (new Query())->from('products_products')->select($column)->where(['id' => (int) $line['product_id']])->scalar();
            if ($accountId) {
                return (int) $accountId;
            }
        }

        if ($move['journal_id'] !== null) {
            $accountId = (new Query())->from('accounts_journals')->select('default_account_id')->where(['id' => (int) $move['journal_id']])->scalar();
            if ($accountId) {
                return (int) $accountId;
            }
        }

        $types = $isOutgoing ? array_merge(self::TYPE_FALLBACK['income'], self::TYPE_FALLBACK['receivable']) : array_merge(self::TYPE_FALLBACK['expense'], self::TYPE_FALLBACK['payable']);
        $accountId = (new Query())->from('accounts_accounts')->where(['in', 'account_type', $types])->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $accountId ? (int) $accountId : null;
    }

    /** Akun lawan (piutang untuk penjualan, utang untuk pembelian). */
    private function counterAccount(array $move, bool $isOutgoing): ?int
    {
        $types = $isOutgoing ? self::TYPE_FALLBACK['receivable'] : self::TYPE_FALLBACK['payable'];
        $accountId = (new Query())->from('accounts_accounts')->where(['in', 'account_type', $types])->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $accountId ? (int) $accountId : null;
    }

    private function totals(int $moveId): array
    {
        $debit = 0.0;
        $credit = 0.0;
        $untaxed = 0.0;
        $tax = 0.0;
        $total = 0.0;

        foreach ($this->lines($moveId) as $line) {
            $debit += (float) $line['debit'];
            $credit += (float) $line['credit'];

            // Baris lawan (piutang/utang) tidak dihitung ke untaxed/tax/total.
            if ((string) $line['display_type'] === 'payment_term') {
                continue;
            }

            $untaxed += (float) $line['price_subtotal'];
            $tax += (float) $line['price_total'] - (float) $line['price_subtotal'];
            $total += (float) $line['price_total'];
        }

        return [
            'debit' => round($debit, 4),
            'credit' => round($credit, 4),
            'untaxed' => round($untaxed, 4),
            'tax' => round($tax, 4),
            'total' => round($total, 4),
        ];
    }
}
