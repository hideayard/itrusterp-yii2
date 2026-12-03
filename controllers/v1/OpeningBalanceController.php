<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\ValidationException;

/**
 * Jurnal pembuka (opening balance).
 *
 * "Saldo perusahaan" dan "saldo awal kas" tidak dibuat sebagai record terpisah —
 * keduanya dihitung dari jurnal yang sudah `posted`. Endpoint ini membuat satu
 * jurnal `entry` berisi baris saldo awal (aset / kewajiban / ekuitas) lalu
 * langsung mempostingnya, sehingga dashboard & cashflow ikut terisi.
 *
 * Aturan: total debit harus sama dengan total kredit (jurnal berpasangan).
 * Selisihnya biasanya masuk ke akun ekuitas "Saldo Awal".
 *
 * POST /admin/api/v1/accounting/opening-balance
 * {
 *   "date": "2026-01-01",
 *   "reference": "Saldo awal 2026",
 *   "lines": [
 *     { "account_id": 12, "debit": 5000000,  "credit": 0,       "name": "Kas" },
 *     { "account_id": 40, "debit": 0,        "credit": 5000000, "name": "Saldo awal" }
 *   ]
 * }
 */
class OpeningBalanceController extends ApiController
{
    public function actionCreate()
    {
        if (!Yii::$app->access->can('account_invoice_create') && !Yii::$app->access->can('account_invoice_update')) {
            throw new \yii\web\ForbiddenHttpException('This action is unauthorized.');
        }

        $body = $this->jsonBody();
        $date = $this->resolveDate((string) ($body['date'] ?? ''));
        $reference = trim((string) ($body['reference'] ?? 'Saldo awal'));
        $inputLines = $body['lines'] ?? [];

        if (!is_array($inputLines) || count($inputLines) < 2) {
            throw new ValidationException([], 'Minimal dua baris jurnal (debit dan kredit).');
        }

        $lines = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        foreach (array_values($inputLines) as $index => $line) {
            $accountId = (int) ($line['account_id'] ?? 0);
            if ($accountId <= 0) {
                throw new ValidationException(['lines' => ["Baris " . ($index + 1) . ': akun wajib dipilih.']]);
            }
            $exists = (new Query())->from('accounts_accounts')->where(['id' => $accountId])->exists();
            if (!$exists) {
                throw new ValidationException(['lines' => ["Baris " . ($index + 1) . ': akun tidak ditemukan.']]);
            }

            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);
            if ($debit < 0 || $credit < 0) {
                throw new ValidationException(['lines' => ["Baris " . ($index + 1) . ': nilai tidak boleh negatif.']]);
            }
            if ($debit == 0.0 && $credit == 0.0) {
                continue;
            }

            $totalDebit += $debit;
            $totalCredit += $credit;
            $lines[] = [
                'account_id' => $accountId,
                'name' => trim((string) ($line['name'] ?? '')) ?: null,
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        if (count($lines) < 2) {
            throw new ValidationException([], 'Jurnal harus memiliki minimal dua baris bernilai.');
        }

        $difference = round($totalDebit - $totalCredit, 2);
        if (abs($difference) > 0.009) {
            throw new ValidationException([], sprintf(
                'Jurnal tidak seimbang: debit %s vs kredit %s (selisih %s).',
                number_format($totalDebit, 2, ',', '.'),
                number_format($totalCredit, 2, ',', '.'),
                number_format($difference, 2, ',', '.'),
            ));
        }

        $journalId = $this->resolveJournalId();
        if ($journalId === null) {
            throw new ValidationException([], 'Belum ada jurnal umum (type=general) untuk menampung saldo awal.');
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            $db->createCommand()->insert('accounts_account_moves', [
                'journal_id' => $journalId,
                'name' => $reference !== '' ? $reference : 'Saldo awal',
                'reference' => $reference !== '' ? $reference : null,
                'state' => 'posted',
                'move_type' => 'entry',
                'date' => $date,
                'invoice_date' => $date,
                'company_id' => $this->currentCompanyId(),
                'creator_id' => Yii::$app->access?->currentUserId(),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();

            $moveId = (int) $db->getLastInsertID();

            foreach ($lines as $line) {
                $balance = round($line['debit'] - $line['credit'], 2);
                $db->createCommand()->insert('accounts_account_move_lines', [
                    'move_id' => $moveId,
                    'account_id' => $line['account_id'],
                    'name' => $line['name'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'balance' => $balance,
                    'amount_currency' => $balance,
                    'parent_state' => 'posted',
                    'date' => $date,
                    'company_id' => $this->currentCompanyId(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
            }

            $db->createCommand()->update('accounts_account_moves', [
                'amount_untaxed' => round($totalDebit, 2),
                'amount_total' => round($totalDebit, 2),
                'updated_at' => $now,
            ], ['id' => $moveId])->execute();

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
                'reference' => $reference,
                'total_debit' => round($totalDebit, 2),
                'total_credit' => round($totalCredit, 2),
                'lines' => count($lines),
            ],
            'message' => 'Jurnal saldo awal tersimpan dan sudah diposting.',
        ];
    }

    /** @return array<string,mixed> */
    private function jsonBody(): array
    {
        $raw = Yii::$app->request->getRawBody();
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : (array) Yii::$app->request->post();
    }

    private function resolveDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return gmdate('Y-m-d');
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            throw new ValidationException(['date' => ['Tanggal harus berformat YYYY-MM-DD.']]);
        }

        return $value;
    }

    /** Jurnal umum yang dipakai; fallback ke jurnal apa pun bila tidak ada `general`. */
    private function resolveJournalId(): ?int
    {
        $id = (new Query())
            ->from('accounts_journals')
            ->where(['type' => 'general'])
            ->andWhere(['deleted_at' => null])
            ->select('id')
            ->scalar();

        if ($id !== false && $id !== null) {
            return (int) $id;
        }

        $fallback = (new Query())
            ->from('accounts_journals')
            ->andWhere(['deleted_at' => null])
            ->select('id')
            ->scalar();

        return ($fallback !== false && $fallback !== null) ? (int) $fallback : null;
    }

    private function currentCompanyId(): ?int
    {
        $ids = Yii::$app->access?->activeCompanyIds() ?? [];

        return $ids !== [] ? (int) reset($ids) : null;
    }
}
