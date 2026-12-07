<?php

namespace app\components;

use Yii;
use yii\db\Query;
use app\models\FundAccount;
use app\models\FundRequest;
use app\models\FundTransaction;

/**
 * Aturan pemakaian & pengisian dana.
 *
 *  - Pemakaian (spend): dana accounting dipakai lebih dulu sampai habis.
 *    Bila tidak cukup, sisa kebutuhan dibuatkan permintaan dana kas
 *    (FundRequest) yang harus disetujui.
 *  - Pemasukan (income): dana kas diisi lebih dulu sampai `target_balance`
 *    terpenuhi; sisanya baru masuk ke dana accounting.
 *
 * Semua perubahan saldo dibungkus transaksi DB dan baris kantong dana dikunci
 * (SELECT ... FOR UPDATE) agar dua permintaan bersamaan tidak memakai saldo
 * yang sama.
 *
 * shortcut: saldo dana belum diposting ke jurnal GL (accounts_account_moves).
 *           Upgrade: panggil AccountPoster/insert move_line pada tiap mutasi.
 */
class FundService
{
    /** Ambil (atau buat) kantong dana berdasarkan kode. */
    public function account(string $code, bool $lock = false): array
    {
        $this->ensureAccounts();

        $row = (new Query())->from('funds_accounts')->where(['code' => $code])->one();
        if (!$row) {
            throw new ValidationException([], "Kantong dana '{$code}' tidak ditemukan.");
        }

        if ($lock) {
            Yii::$app->db->createCommand(
                'SELECT id FROM funds_accounts WHERE id = :id FOR UPDATE',
                [':id' => (int) $row['id']]
            )->queryScalar();
            $row = (new Query())->from('funds_accounts')->where(['id' => (int) $row['id']])->one();
        }

        return $row;
    }

    /** Ringkasan untuk halaman Dana. */
    public function summary(int $limit = 15): array
    {
        $accounting = $this->account(FundAccount::CODE_ACCOUNTING);
        $kas = $this->account(FundAccount::CODE_KAS);

        $recent = (new Query())
            ->from(['t' => 'funds_transactions'])
            ->leftJoin('funds_accounts a', 'a.id = t.fund_account_id')
            ->where(['t.deleted_at' => null])
            ->orderBy(['t.date' => SORT_DESC, 't.id' => SORT_DESC])
            ->limit($limit)
            ->select([
                't.id', 't.reference', 't.direction', 't.category', 't.amount',
                't.balance_after', 't.date', 't.description', 't.request_id',
                'account_code' => 'a.code', 'account_name' => 'a.name',
            ])
            ->all();

        $pending = (new Query())
            ->from('funds_requests')
            ->where(['deleted_at' => null, 'state' => FundRequest::STATE_SUBMITTED])
            ->count();

        $transactions = array_map(static fn ($r) => [
            'id' => (int) $r['id'],
            'reference' => $r['reference'],
            'direction' => $r['direction'],
            'category' => $r['category'],
            'amount' => round((float) $r['amount'], 2),
            'balance_after' => round((float) $r['balance_after'], 2),
            'date' => $r['date'],
            'description' => $r['description'],
            'request_id' => $r['request_id'] !== null ? (int) $r['request_id'] : null,
            'account_code' => $r['account_code'],
            'account_name' => $r['account_name'],
        ], $recent);

        return [
            'accounting' => $this->present($accounting),
            'kas' => $this->present($kas),
            'pending_requests' => (int) $pending,
            'recent_transactions' => $transactions,
        ];
    }

    /**
     * Catat pemasukan: isi dana kas lebih dulu sampai target, sisanya accounting.
     *
     * @return array{amount:float,to_kas:float,to_accounting:float,kas_balance:float,accounting_balance:float}
     */
    public function income(float $amount, array $opts = []): array
    {
        if ($amount <= 0) {
            throw new ValidationException(['amount' => ['Jumlah pemasukan harus lebih dari nol.']]);
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $kas = $this->account(FundAccount::CODE_KAS, true);
            $accounting = $this->account(FundAccount::CODE_ACCOUNTING, true);

            $deficit = max(0.0, round((float) $kas['target_balance'] - (float) $kas['balance'], 4));
            $toKas = round(min($amount, $deficit), 4);
            $toAccounting = round($amount - $toKas, 4);

            $date = $opts['date'] ?? gmdate('Y-m-d');
            $description = $opts['description'] ?? 'Pemasukan';

            if ($toKas > 0) {
                $this->log($kas, FundTransaction::DIRECTION_IN, FundTransaction::CATEGORY_INCOME, $toKas, $date, $description, $opts);
            }
            if ($toAccounting > 0) {
                $this->log($accounting, FundTransaction::DIRECTION_IN, FundTransaction::CATEGORY_INCOME, $toAccounting, $date, $description, $opts);
            }

            $transaction->commit();

            return [
                'amount' => round($amount, 2),
                'to_kas' => round($toKas, 2),
                'to_accounting' => round($toAccounting, 2),
                'kas_balance' => round((float) $kas['balance'] + $toKas, 2),
                'accounting_balance' => round((float) $accounting['balance'] + $toAccounting, 2),
            ];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Catat pemakaian dana dari accounting. Bila saldo accounting tidak cukup,
     * sisa kebutuhan diajukan sebagai permintaan dana kas (state submitted).
     *
     * @return array{from_accounting:float,requested_kas:float,request_id:?int,accounting_balance:float}
     */
    public function spend(float $amount, array $opts = []): array
    {
        if ($amount <= 0) {
            throw new ValidationException(['amount' => ['Jumlah pemakaian harus lebih dari nol.']]);
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $accounting = $this->account(FundAccount::CODE_ACCOUNTING, true);
            $kas = $this->account(FundAccount::CODE_KAS);

            $available = max(0.0, (float) $accounting['balance']);
            $fromAccounting = round(min($amount, $available), 4);
            $remainder = round($amount - $fromAccounting, 4);

            $date = $opts['date'] ?? gmdate('Y-m-d');
            $description = $opts['description'] ?? 'Pemakaian dana';

            if ($fromAccounting > 0) {
                $this->log($accounting, FundTransaction::DIRECTION_OUT, FundTransaction::CATEGORY_EXPENSE, $fromAccounting, $date, $description, $opts);
            }

            $requestId = null;
            if ($remainder > 0) {
                $request = new FundRequest();
                $request->title = trim((string) ($opts['title'] ?? '')) ?: $description;
                $request->reason = $opts['reason'] ?? 'Saldo dana accounting tidak cukup.';
                $request->amount = $remainder;
                $request->fund_account_id = (int) $kas['id'];
                $request->state = FundRequest::STATE_SUBMITTED;
                $request->date = $date;
                $request->company_id = $accounting['company_id'] ?? null;
                if (!$request->save()) {
                    throw new ValidationException($request->getErrors());
                }
                $requestId = (int) $request->id;
            }

            $transaction->commit();

            return [
                'from_accounting' => round($fromAccounting, 2),
                'requested_kas' => round($remainder, 2),
                'request_id' => $requestId,
                'accounting_balance' => round((float) $accounting['balance'] - $fromAccounting, 2),
            ];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Cadangkan dana untuk sebuah pengeluaran yang disetujui.
     *
     * Memakai dana accounting lebih dulu; bila tidak cukup, sisa kebutuhan
     * dibuatkan FundRequest (dana kas, state submitted). Jumlah yang berhasil
     * dipakai dari accounting dikembalikan agar dicatat pada expense.
     *
     * @return array{from_accounting:float,requested_kas:float,request_id:?int}
     */
    public function commitForExpense(float $amount, array $opts = []): array
    {
        if ($amount <= 0) {
            return ['from_accounting' => 0.0, 'requested_kas' => 0.0, 'request_id' => null];
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $accounting = $this->account(FundAccount::CODE_ACCOUNTING, true);
            $kas = $this->account(FundAccount::CODE_KAS);

            $available = max(0.0, (float) $accounting['balance']);
            $fromAccounting = round(min($amount, $available), 4);
            $remainder = round($amount - $fromAccounting, 4);

            $date = $opts['date'] ?? gmdate('Y-m-d');
            $description = $opts['description'] ?? 'Pengeluaran';

            if ($fromAccounting > 0) {
                $this->log($accounting, FundTransaction::DIRECTION_OUT, FundTransaction::CATEGORY_EXPENSE, $fromAccounting, $date, $description, $opts);
            }

            $requestId = null;
            if ($remainder > 0) {
                $request = new FundRequest();
                $request->title = trim((string) ($opts['title'] ?? '')) ?: $description;
                $request->reason = $opts['reason'] ?? 'Saldo dana accounting tidak cukup untuk pengeluaran.';
                $request->amount = $remainder;
                $request->fund_account_id = (int) $kas['id'];
                $request->state = FundRequest::STATE_SUBMITTED;
                $request->date = $date;
                $request->company_id = $accounting['company_id'] ?? null;
                if (!$request->save()) {
                    throw new ValidationException($request->getErrors());
                }
                $requestId = (int) $request->id;
            }

            $transaction->commit();

            return [
                'from_accounting' => round($fromAccounting, 2),
                'requested_kas' => round($remainder, 2),
                'request_id' => $requestId,
            ];
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /** Kembalikan dana yang tadi dicadangkan (mis. pengeluaran dibatalkan). */
    public function releaseExpense(float $amount, array $opts = []): void
    {
        if ($amount <= 0) {
            return;
        }

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $accounting = $this->account(FundAccount::CODE_ACCOUNTING, true);
            $this->log(
                $accounting,
                FundTransaction::DIRECTION_IN,
                FundTransaction::CATEGORY_ADJUSTMENT,
                $amount,
                $opts['date'] ?? gmdate('Y-m-d'),
                $opts['description'] ?? 'Pengembalian dana (pengeluaran dibatalkan)',
                $opts
            );
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Selesaikan realisasi pengeluaran yang sudah dibayar.
     *
     * `committed`  = dana accounting yang sudah dibayar saat disetujui.
     * `actual`     = biaya sebenarnya.
     * `requestId`  = permintaan dana kas yang dibuat saat disetujui (bila ada).
     *
     * Aturan accounting-first:
     *  - accounting harus menanggung min(committed, actual). Jadi:
     *      actual < committed → selisih dikembalikan ke dana accounting.
     *      actual > committed → tidak ada delta accounting (kelebihan ditutup
     *                           dana kas / pengajuan baru).
     *  - kebutuhan dana kas = max(0, actual − committed). Permintaan dana kas
     *    yang ada disesuaikan (dibatalkan bila menjadi nol). Bila belum ada
     *    permintaan dan masih kurang, dibuat pengajuan baru.
     *
     * @return array{returned:float,extra_from_accounting:float,request_id:?int}
     */
    public function settleExpense(float $committed, float $actual, ?int $requestId, array $opts = []): array
    {
        $date = $opts['date'] ?? gmdate('Y-m-d');
        $returned = 0.0;

        // Accounting menanggung min(committed, actual).
        if ($actual < $committed) {
            $returned = round($committed - $actual, 4);
            $this->releaseExpense($returned, [
                'date' => $date,
                'description' => $opts['description'] ?? 'Sisa perencanaan dikembalikan ke dana accounting',
                'source_type' => $opts['source_type'] ?? null,
                'source_id' => $opts['source_id'] ?? null,
            ]);
        }

        // Kebutuhan dari dana kas = kelebihan realisasi atas porsi accounting.
        $needKas = round(max(0.0, $actual - $committed), 4);
        $finalRequestId = $requestId;
        $extraFromAccounting = 0.0;

        if ($requestId !== null) {
            // Sesuaikan permintaan yang ada; nol berarti tidak diperlukan lagi.
            $this->resizeRequest($requestId, $needKas);
            if ($needKas <= 0) {
                $finalRequestId = null;
            }
        } elseif ($needKas > 0) {
            // Belum ada permintaan: coba accounting dulu, sisanya jadi pengajuan.
            $extra = $this->commitForExpense($needKas, [
                'date' => $date,
                'description' => $opts['description'] ?? 'Realisasi melebihi perencanaan',
                'title' => $opts['title'] ?? 'Kelebihan realisasi pengeluaran',
                'reason' => $opts['reason'] ?? 'Realisasi pengeluaran melebihi perencanaan.',
                'source_type' => $opts['source_type'] ?? null,
                'source_id' => $opts['source_id'] ?? null,
            ]);
            $extraFromAccounting = $extra['from_accounting'];
            $finalRequestId = $extra['request_id'];
        }

        return [
            'returned' => round($returned, 2),
            'extra_from_accounting' => round($extraFromAccounting, 2),
            'request_id' => $finalRequestId,
        ];
    }

    /** Ubah jumlah permintaan dana kas; batalkan bila menjadi nol. */
    private function resizeRequest(int $requestId, float $amount): void
    {
        /** @var FundRequest|null $request */
        $request = FundRequest::findUnscoped()->where(['id' => $requestId])->one();
        if ($request === null || in_array((string) $request->state, [FundRequest::STATE_PAID, FundRequest::STATE_CANCELLED], true)) {
            return;
        }

        if ($amount <= 0) {
            $request->state = FundRequest::STATE_CANCELLED;
            $request->notes = trim((string) $request->notes . ' — dibatalkan: realisasi tidak memerlukan dana kas.');
            $request->save(false);
            return;
        }

        $request->amount = round($amount, 4);
        $request->notes = trim((string) $request->notes . ' — disesuaikan dengan realisasi.');
        $request->save(false);
    }

    /** Batalkan permintaan dana kas bila belum dicairkan. */
    public function cancelRequest(int $requestId, string $reason = ''): void
    {
        /** @var FundRequest|null $request */
        $request = FundRequest::findUnscoped()->where(['id' => $requestId])->one();
        if ($request === null || in_array((string) $request->state, [FundRequest::STATE_PAID, FundRequest::STATE_CANCELLED], true)) {
            return;
        }

        $request->state = FundRequest::STATE_CANCELLED;
        if ($reason !== '') {
            $request->notes = trim((string) $request->notes . ' — ' . $reason);
        }
        $request->save(false);
    }

    /** Tandai permintaan dana kas dibayar: kurangi saldo kas + catat mutasi. */
    public function payRequest(FundRequest $request): void
    {
        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $kas = $this->account(FundAccount::CODE_KAS, true);
            $amount = round((float) $request->amount, 4);

            if ($amount <= 0) {
                throw new ValidationException(['amount' => ['Jumlah permintaan tidak valid.']]);
            }
            if ((float) $kas['balance'] + 0.00001 < $amount) {
                throw new ValidationException([], 'Saldo dana kas tidak cukup untuk membayar permintaan ini.');
            }

            $this->log(
                $kas,
                FundTransaction::DIRECTION_OUT,
                FundTransaction::CATEGORY_KAS_REQUEST,
                $amount,
                gmdate('Y-m-d'),
                'Pencairan ' . ($request->reference ?? ('#' . $request->id)),
                ['request_id' => (int) $request->id, 'title' => $request->title]
            );

            $request->state = FundRequest::STATE_PAID;
            $request->paid_at = gmdate('Y-m-d H:i:s');
            if (!$request->save()) {
                throw new ValidationException($request->getErrors());
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    /* ------------------------------------------------------------------ */

    /** Tulis satu baris mutasi sekaligus menyesuaikan saldo kantong. */
    private function log(array $account, string $direction, string $category, float $amount, string $date, string $description, array $opts = []): void
    {
        $balance = (float) $account['balance'];
        $balanceAfter = $direction === FundTransaction::DIRECTION_IN
            ? $balance + $amount
            : $balance - $amount;

        Yii::$app->db->createCommand()->update('funds_accounts', [
            'balance' => round($balanceAfter, 4),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ], ['id' => (int) $account['id']])->execute();

        $tx = new FundTransaction();
        $tx->fund_account_id = (int) $account['id'];
        $tx->direction = $direction;
        $tx->category = $category;
        $tx->amount = round($amount, 4);
        $tx->balance_after = round($balanceAfter, 4);
        $tx->date = $date;
        $tx->description = mb_substr($description, 0, 255);
        $tx->company_id = $account['company_id'] ?? null;
        if (isset($opts['request_id'])) {
            $tx->request_id = (int) $opts['request_id'];
        }
        if (isset($opts['source_type'])) {
            $tx->source_type = (string) $opts['source_type'];
        }
        if (isset($opts['source_id'])) {
            $tx->source_id = (int) $opts['source_id'];
        }
        if (!$tx->save()) {
            throw new ValidationException($tx->getErrors());
        }
    }

    /** Pastikan dua kantong dana ada (migrasi tidak wajib dijalankan dulu). */
    private function ensureAccounts(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $exists = (new Query())->from('funds_accounts')->count();
        if ($exists > 0) {
            return;
        }

        $now = gmdate('Y-m-d H:i:s');
        Yii::$app->db->createCommand()->batchInsert('funds_accounts',
            ['code', 'name', 'balance', 'target_balance', 'is_active', 'created_at', 'updated_at'],
            [
                [FundAccount::CODE_ACCOUNTING, 'Dana Accounting', 0, 0, 1, $now, $now],
                [FundAccount::CODE_KAS, 'Dana Kas', 0, 1000000, 1, $now, $now],
            ]
        )->execute();
    }

    private function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'balance' => round((float) $row['balance'], 2),
            'target_balance' => round((float) $row['target_balance'], 2),
            'deficit' => round(max(0, (float) $row['target_balance'] - (float) $row['balance']), 2),
        ];
    }
}
