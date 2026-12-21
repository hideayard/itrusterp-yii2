<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Registrasi pembayaran untuk invoice penjualan (customer) dan tagihan
 * pembelian (vendor).
 *
 * Yang dilakukan saat sebuah pembayaran dicatat (mode "posted" langsung):
 *
 *  1. Membuat jurnal pembayaran (accounts_account_moves, move_type =
 *     entry/payment) berisi dua baris:
 *        Penjualan (inbound):  Debit  Bank/Kas   |  Credit Piutang
 *        Pembelian (outbound): Debit  Utang      |  Credit Bank/Kas
 *  2. Merekonsiliasi baris pembayaran dengan baris piutang/utang pada
 *     invoice/tagihan (accounts_partial_reconciles), sehingga
 *     `amount_residual` turun dan `payment_state` menjadi partial/paid.
 *  3. Menyegarkan status pembayaran invoice, tagihan, dan order terkait
 *     (sales_orders/purchases_orders.payment_status).
 *
 * Pembatasan yang disengaja (sama seperti modul lain di port ini):
 *  - Hanya invoice/tagihan berstatus `posted` yang bisa dibayar.
 *  - Tidak ada kurs valas: nominal dianggap sama dengan mata uang invoice.
 *  - Tidak ada akun outstanding transit: uang langsung masuk/keluar dari
 *    akun kas/bank jurnal pembayaran.
 */
class PaymentRegistrar
{
    /** @return array detail pembayaran yang dicatat */
    public function register(string $direction, int $moveId, float $amount, array $opts = []): array
    {
        $direction = $direction === 'outbound' ? 'outbound' : 'inbound';
        $isInbound = $direction === 'inbound';

        if ($amount <= 0) {
            throw new ValidationException(['amount' => ['The amount must be greater than zero.']]);
        }

        $db = Yii::$app->db;
        $move = $this->move($moveId);

        $expectedTypes = $isInbound ? ['out_invoice'] : ['in_invoice'];
        if (!in_array((string) $move['move_type'], $expectedTypes, true)) {
            throw new ValidationException([], $isInbound
                ? 'Only customer invoices can receive an inbound payment.'
                : 'Only vendor bills can receive an outbound payment.');
        }
        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Only posted documents can be paid. Post the document first.');
        }

        $residual = round((float) $move['amount_residual'], 4);
        if ($residual <= 0.00001) {
            throw new ValidationException([], 'This document is already fully paid.');
        }
        if (round($amount, 4) > $residual + 0.00001) {
            throw new ValidationException(['amount' => ['The amount exceeds the outstanding balance (' . $residual . ').']]);
        }

        $partnerId = $move['partner_id'] !== null ? (int) $move['partner_id'] : null;
        $currencyId = $move['currency_id'] !== null ? (int) $move['currency_id'] : null;
        if ($currencyId === null) {
            throw new ValidationException([], 'The document has no currency.');
        }

        $journal = $this->paymentJournal($move);
        $liquidityAccountId = $opts['account_id'] ?? $this->liquidityAccount($journal);
        if ($liquidityAccountId === null) {
            throw new ValidationException([], 'No cash/bank account is available for the payment journal.');
        }
        $liquidityAccountId = (int) $liquidityAccountId;

        $counterAccountId = $this->counterAccount($move, $isInbound);
        if ($counterAccountId === null) {
            throw new ValidationException([], $isInbound
                ? 'No receivable account is available to reconcile this invoice.'
                : 'No payable account is available to reconcile this bill.');
        }

        $paymentMethod = $this->paymentMethod($isInbound);
        $methodLine = $this->paymentMethodLine($journal['id'], $isInbound);
        $outstandingAccountId = $this->outstandingAccount($journal, $isInbound);

        $date = $this->normalizeDate($opts['date'] ?? null) ?? date('Y-m-d');
        $paymentName = AccountPoster::nextMoveName(
            (int) $journal['id'],
            (string) ($journal['code'] ?? 'PAY'),
            $date,
            $move['company_id'] !== null ? (int) $move['company_id'] : null,
        );
        $newResidual = round($residual - round($amount, 4), 4);
        if ($newResidual < 0) {
            $newResidual = 0;
        }
        $fullyPaid = $newResidual <= 0.00001;
        $paymentState = $fullyPaid ? 'paid' : 'partial';
        $now = date('Y-m-d H:i:s');

        $transaction = $db->beginTransaction();
        try {
            // --- 1. Jurnal pembayaran -------------------------------------
            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => (int) $journal['id'],
                'company_id' => $move['company_id'] !== null ? (int) $move['company_id'] : null,
                'partner_id' => $partnerId,
                'currency_id' => $currencyId,
                'creator_id' => Yii::$app->access?->currentUserId(),
                'name' => $paymentName,
                'reference' => $opts['reference'] ?? null,
                'state' => 'posted',
                'move_type' => 'entry',
                'payment_reference' => $opts['reference'] ?? null,
                'date' => $date,
                'amount_untaxed' => 0,
                'amount_tax' => 0,
                'amount_total' => round($amount, 4),
                'amount_residual' => 0,
                'amount_total_signed' => round($amount, 4),
                'amount_total_in_currency_signed' => round($amount, 4),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $paymentMoveId = (int) $db->getLastInsertID();

            $baseLine = [
                'move_id' => $paymentMoveId,
                'journal_id' => (int) $journal['id'],
                'company_id' => $move['company_id'] !== null ? (int) $move['company_id'] : null,
                'company_currency_id' => $currencyId,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'creator_id' => Yii::$app->access?->currentUserId(),
                'parent_state' => 'posted',
                'date' => $date,
                'quantity' => 1,
                'price_unit' => round($amount, 4),
                'price_subtotal' => round($amount, 4),
                'price_total' => round($amount, 4),
                'display_type' => 'payment_term',
                'created_at' => $now,
                'updated_at' => $now,
            ];

            // Baris kas/bank: masuk (debit) untuk penjualan, keluar (credit) untuk pembelian.
            $db->createCommand()->insert('accounts_account_move_lines', array_merge($baseLine, [
                'name' => $opts['label'] ?? ($isInbound ? 'Pembayaran masuk' : 'Pembayaran keluar'),
                'account_id' => $liquidityAccountId,
                'debit' => $isInbound ? round($amount, 4) : 0,
                'credit' => $isInbound ? 0 : round($amount, 4),
                'balance' => $isInbound ? round($amount, 4) : -round($amount, 4),
                'amount_currency' => $isInbound ? round($amount, 4) : -round($amount, 4),
            ]))->execute();
            $liquidityLineId = (int) $db->getLastInsertID();

            // Baris lawan: piutang (credit) untuk penjualan, utang (debit) untuk pembelian.
            $db->createCommand()->insert('accounts_account_move_lines', array_merge($baseLine, [
                'name' => $move['name'] ?? 'Payment',
                'account_id' => $counterAccountId,
                'debit' => $isInbound ? 0 : round($amount, 4),
                'credit' => $isInbound ? round($amount, 4) : 0,
                'balance' => $isInbound ? -round($amount, 4) : round($amount, 4),
                'amount_currency' => $isInbound ? -round($amount, 4) : round($amount, 4),
            ]))->execute();
            $counterLineId = (int) $db->getLastInsertID();

            // --- 2. Catat payment ------------------------------------------
            $db->createCommand()->insert('accounts_account_payments', [
                'journal_id' => (int) $journal['id'],
                'company_id' => $move['company_id'],
                'payment_method_id' => $paymentMethod['id'] ?? null,
                'payment_method_line_id' => $methodLine['id'] ?? null,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'outstanding_account_id' => $outstandingAccountId,
                'destination_account_id' => $counterAccountId,
                'creator_id' => Yii::$app->access?->currentUserId(),
                'name' => $paymentName,
                'state' => 'posted',
                'payment_type' => $isInbound ? 'inbound' : 'outbound',
                'partner_type' => $isInbound ? 'customer' : 'supplier',
                'memo' => $opts['memo'] ?? null,
                'payment_reference' => $opts['reference'] ?? null,
                'date' => $date,
                'amount' => round($amount, 4),
                'amount_company_currency_signed' => $isInbound ? round($amount, 4) : -round($amount, 4),
                'is_reconciled' => 1,
                'is_matched' => 1,
                'is_sent' => 0,
                'move_id' => $paymentMoveId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
            $paymentId = (int) $db->getLastInsertID();

            // --- 3. Rekonsiliasi dengan baris piutang/utang invoice --------
            $invoiceTermLineId = $this->invoiceTermLineId($moveId);
            if ($invoiceTermLineId === null) {
                throw new ValidationException([], 'The document has no receivable/payable line to reconcile.');
            }

            // Inbound: invoice term line = DEBIT, payment counter line = CREDIT.
            // Outbound: invoice term line = CREDIT, payment counter line = DEBIT.
            $debitLineId = $isInbound ? $invoiceTermLineId : $counterLineId;
            $creditLineId = $isInbound ? $counterLineId : $invoiceTermLineId;

            $db->createCommand()->insert('accounts_partial_reconciles', [
                'debit_move_id' => $debitLineId,
                'credit_move_id' => $creditLineId,
                'company_id' => $move['company_id'],
                'creator_id' => Yii::$app->access?->currentUserId(),
                'amount' => round($amount, 4),
                'debit_amount_currency' => round($amount, 4),
                'credit_amount_currency' => round($amount, 4),
                'max_date' => $date,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();

            // Sisa piutang/utang pada baris term turun sesuai yang dibayar.
            // Baris baru dianggap reconciled setelah lunas — pembayaran sebagian
            // berikutnya masih harus merekonsiliasi baris yang sama.
            $db->createCommand()->update('accounts_account_move_lines',
                ['amount_residual' => $newResidual, 'reconciled' => $fullyPaid ? 1 : 0],
                ['id' => $invoiceTermLineId])->execute();

            // --- 4. Perbarui status invoice/tagihan ------------------------
            $db->createCommand()->update('accounts_account_moves', [
                'amount_residual' => $newResidual,
                'amount_residual_signed' => $newResidual,
                'payment_state' => $paymentState,
                'updated_at' => $now,
            ], ['id' => $moveId])->execute();

            $db->createCommand()->insert('accounts_accounts_move_payment', [
                'invoice_id' => $moveId,
                'payment_id' => $paymentId,
            ])->execute();

            // --- 5. Sinkronkan status bayar pada order terkait -------------
            $this->syncOrderPaymentStatus($move, $paymentState);

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'payment_id' => $paymentId,
            'move_id' => $paymentMoveId,
            'invoice_id' => $moveId,
            'amount' => round($amount, 4),
            'payment_state' => $paymentState,
            'amount_residual' => $newResidual,
        ];
    }

    /**
     * Hapuskan (write-off) sisa piutang penjualan atau sisa utang pembelian.
     *
     * Piutang tak tertagih: Dr Beban write-off / Cr Piutang.
     * Utang yang dihapuskan: Dr Utang / Cr Pendapatan lain-lain.
     * Entri jurnal dibuat lewat AccountPoster::createEntry lalu direkonsiliasi
     * ke baris piutang/utang dokumen sehingga saldo kontrol ikut bersih.
     */
    public function writeOff(string $direction, int $moveId, array $opts = []): array
    {
        $direction = $direction === 'outbound' ? 'outbound' : 'inbound';
        $isInbound = $direction === 'inbound';
        $db = Yii::$app->db;
        $move = $this->move($moveId);

        $expectedTypes = $isInbound ? ['out_invoice'] : ['in_invoice'];
        if (!in_array((string) $move['move_type'], $expectedTypes, true)) {
            throw new ValidationException([], $isInbound
                ? 'Only customer invoices can be written off as bad debt.'
                : 'Only vendor bills can be written off.');
        }
        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Only posted documents can be written off.');
        }
        $residual = round((float) $move['amount_residual'], 4);
        if ($residual <= 0.00001) {
            throw new ValidationException([], 'This document has no outstanding balance.');
        }

        $counterAccountId = $this->counterAccount($move, $isInbound);
        if ($counterAccountId === null) {
            throw new ValidationException([], $isInbound ? 'No receivable account is available.' : 'No payable account is available.');
        }
        $termLineId = $this->invoiceTermLineId($moveId);
        if ($termLineId === null) {
            throw new ValidationException([], 'The document has no receivable/payable line to reconcile.');
        }

        $writeOffAccountId = isset($opts['account_id']) && $opts['account_id'] !== null && $opts['account_id'] !== ''
            ? (int) $opts['account_id']
            : $this->writeOffAccount($isInbound);
        if ($writeOffAccountId === null) {
            throw new ValidationException([], 'No write-off account is available. Configure an expense/income account first.');
        }

        $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one()
            ?? $this->paymentJournal($move);
        $currencyId = $move['currency_id'] !== null ? (int) $move['currency_id'] : (int) ($journal['currency_id'] ?? 0);
        if ($currencyId <= 0) {
            throw new ValidationException([], 'The document has no currency.');
        }
        $date = $this->normalizeDate($opts['date'] ?? null) ?? date('Y-m-d');
        $partnerId = $move['partner_id'] !== null ? (int) $move['partner_id'] : null;
        $label = 'Write-off ' . (string) ($move['name'] ?? ('#' . $moveId));

        $lines = $isInbound
            ? [
                ['account_id' => $writeOffAccountId, 'debit' => $residual, 'name' => $label, 'partner_id' => $partnerId],
                ['account_id' => $counterAccountId, 'credit' => $residual, 'name' => $move['name'] ?? $label, 'partner_id' => $partnerId, 'display_type' => 'payment_term'],
            ]
            : [
                ['account_id' => $counterAccountId, 'debit' => $residual, 'name' => $move['name'] ?? $label, 'partner_id' => $partnerId, 'display_type' => 'payment_term'],
                ['account_id' => $writeOffAccountId, 'credit' => $residual, 'name' => $label, 'partner_id' => $partnerId],
            ];

        $now = date('Y-m-d H:i:s');
        $transaction = $db->beginTransaction();
        try {
            $entry = (new AccountPoster())->createEntry([
                'journal_id' => (int) $journal['id'],
                'company_id' => $move['company_id'] !== null ? (int) $move['company_id'] : null,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'date' => $date,
                'reference' => $label,
                'move_type' => 'entry',
            ], $lines);

            $entryDebitLineId = $entry['line_ids'][0];
            $entryCreditLineId = $entry['line_ids'][1];
            $debitLineId = $isInbound ? $termLineId : $entryDebitLineId;
            $creditLineId = $isInbound ? $entryCreditLineId : $termLineId;

            $db->createCommand()->insert('accounts_partial_reconciles', [
                'debit_move_id' => $debitLineId,
                'credit_move_id' => $creditLineId,
                'company_id' => $move['company_id'],
                'creator_id' => Yii::$app->access?->currentUserId(),
                'amount' => $residual,
                'debit_amount_currency' => $residual,
                'credit_amount_currency' => $residual,
                'max_date' => $date,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();

            $db->createCommand()->update('accounts_account_move_lines', [
                'amount_residual' => 0,
                'reconciled' => 1,
            ], ['id' => $termLineId])->execute();

            $db->createCommand()->update('accounts_account_moves', [
                'amount_residual' => 0,
                'amount_residual_signed' => 0,
                'payment_state' => 'paid',
                'updated_at' => $now,
            ], ['id' => $moveId])->execute();

            $this->syncOrderPaymentStatus($move, 'paid');
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'move_id' => $entry['move_id'],
            'name' => $entry['name'],
            'invoice_id' => $moveId,
            'amount' => $residual,
            'payment_state' => 'paid',
            'amount_residual' => 0,
        ];
    }

    /** Akun lawan write-off: beban (piutang) atau pendapatan lain (utang). */
    private function writeOffAccount(bool $isInbound): ?int
    {
        $types = $isInbound ? ['expense', 'expense_direct_cost'] : ['income_other', 'income'];
        $keywords = $isInbound
            ? ['%write%off%', '%bad debt%', '%piutang tak%', '%tidak tertagih%']
            : ['%write%off%', '%lain-lain%', '%other income%'];

        foreach ($keywords as $keyword) {
            $id = (new Query())
                ->from('accounts_accounts')
                ->where(['in', 'account_type', $types])
                ->andWhere(['like', 'name', $keyword])
                ->select('id')
                ->orderBy(['id' => SORT_ASC])
                ->scalar();
            if ($id !== false && $id !== null) {
                return (int) $id;
            }
        }

        $id = (new Query())
            ->from('accounts_accounts')
            ->where(['in', 'account_type', $types])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();

        return $id === false || $id === null ? null : (int) $id;
    }

    private function normalizeDate($value): ?string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /** Kirim hasil pembayaran ke order sumber (bila invoice dibuat dari order). */
    private function syncOrderPaymentStatus(array $move, string $paymentState): void
    {
        $orderStatus = match ($paymentState) {
            'paid' => 'paid',
            'partial' => 'partial',
            default => 'not_paid',
        };

        $origin = (string) ($move['move_type'] === 'out_invoice' ? 'sales_order_invoices' : 'purchases_order_account_moves');

        $orderId = (new Query())->from($origin)->where(['move_id' => (int) $move['id']])->select('order_id')->scalar();
        if ($orderId === null || $orderId === false) {
            return;
        }

        // Jangan turunkan status bila order sudah 'paid' (mis. pembayaran bertahap lain).
        $table = $move['move_type'] === 'out_invoice' ? 'sales_orders' : 'purchases_orders';
        Yii::$app->db->createCommand()->update($table, [
            'payment_status' => $orderStatus,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $orderId])->execute();
    }

    private function move(int $moveId): array
    {
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            throw new \yii\web\NotFoundHttpException('Resource not found.');
        }

        return $move;
    }

    private function invoiceTermLineId(int $moveId): ?int
    {
        $id = (new Query())
            ->from('accounts_account_move_lines')
            ->where(['move_id' => $moveId, 'display_type' => 'payment_term'])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** Jurnal pembayaran: pakai jurnal dokumen bila tipenya bank/kas, jika tidak cari jurnal bank/kas. */
    private function paymentJournal(array $move): array
    {
        $journal = null;
        if ($move['journal_id'] !== null) {
            $journal = (new Query())->from('accounts_journals')->where(['id' => (int) $move['journal_id']])->one();
        }

        if ($journal !== null && in_array((string) $journal['type'], ['bank', 'cash'], true)) {
            return $journal;
        }

        $isInbound = (string) $move['move_type'] === 'out_invoice';
        $preferred = $isInbound ? ['bank', 'cash'] : ['bank', 'cash'];

        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['in', 'type', $preferred])
            ->andWhere(['or', ['company_id' => $move['company_id']], ['company_id' => null]])
            ->orderBy(['type' => SORT_ASC, 'id' => SORT_ASC])
            ->one();

        if ($journal === null) {
            throw new ValidationException([], 'No bank/cash journal is configured for payments.');
        }

        return $journal;
    }

    /** Akun likuiditas jurnal (default_account_id untuk bank/kas). */
    private function liquidityAccount(array $journal): ?int
    {
        if (!empty($journal['default_account_id'])) {
            return (int) $journal['default_account_id'];
        }

        $accountId = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'asset_cash'])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();

        return $accountId === false || $accountId === null ? null : (int) $accountId;
    }

    /** Akun outstanding (transit) bila ada; null = langsung ke akun likuiditas. */
    private function outstandingAccount(array $journal, bool $isInbound): ?int
    {
        $column = $isInbound ? 'suspense_account_id' : 'suspense_account_id';
        $id = $journal[$column] ?? null;

        return $id !== null && $id !== '' ? (int) $id : null;
    }

    private function counterAccount(array $move, bool $isInbound): ?int
    {
        $types = $isInbound ? ['asset_receivable'] : ['liability_payable'];

        // Prefer akun yang ditandai reconcile (akun kontrol piutang/utang).
        $id = (new Query())
            ->from('accounts_accounts')
            ->where(['in', 'account_type', $types])
            ->andWhere(['reconcile' => 1])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();

        if ($id === false || $id === null) {
            $id = (new Query())
                ->from('accounts_accounts')
                ->where(['in', 'account_type', $types])
                ->select('id')
                ->orderBy(['id' => SORT_ASC])
                ->scalar();
        }

        return $id === false || $id === null ? null : (int) $id;
    }

    private function paymentMethod(bool $isInbound): ?array
    {
        $type = $isInbound ? 'inbound' : 'outbound';
        $method = (new Query())
            ->from('accounts_payment_methods')
            ->where(['payment_type' => $type])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        return $method ?: null;
    }

    private function paymentMethodLine(int $journalId, bool $isInbound): ?array
    {
        $type = $isInbound ? 'inbound' : 'outbound';

        $line = (new Query())
            ->from(['pml' => 'accounts_payment_method_lines'])
            ->innerJoin('accounts_payment_methods pm', 'pm.id = pml.payment_method_id')
            ->where(['pml.journal_id' => $journalId, 'pm.payment_type' => $type])
            ->one();

        return $line ?: null;
    }

}
