<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use app\components\AccountPoster;
use app\components\DirectExpenseService;
use app\components\ResourceController;
use app\components\ValidationException;
use app\components\FundService;
use app\models\Expense;

/**
 * Pengeluaran dengan perencanaan (amount) dan realisasi (actual_amount).
 *
 * Alur dana:
 *  - approve : cadangkan dana accounting sebesar PERENCANAAN. Bila kurang,
 *              sisa menjadi permintaan dana kas (butuh approval terpisah).
 *  - pay     : isi realisasi (default = perencanaan). Selisih perencanaan −
 *              realisasi dikembalikan ke dana accounting.
 *  - reject / cancel / draft : kembalikan dana yang sudah dicadangkan.
 */
class ExpenseController extends ResourceController
{
    private const FUND_STATES = [Expense::STATE_APPROVED, Expense::STATE_PAID];

    protected function verbs(): array
    {
        return array_merge(parent::verbs(), [
            'submit' => ['POST'],
            'approve' => ['POST'],
            'reject' => ['POST'],
            'pay' => ['POST'],
            'cancel' => ['POST'],
            'draft' => ['POST'],
            'direct' => ['POST'],
        ]);
    }

    /** Input Pengeluaran langsung: buat Expense state paid + jurnal posted. */
    public function actionDirect()
    {
        $cfg = $this->cfg();
        $this->authorize('create', $cfg);

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $result = (new DirectExpenseService())->create($body);
        $model = $this->findModel($cfg, $result['id']);

        Yii::$app->response->setStatusCode(201);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Pengeluaran berhasil disimpan.',
        ];
    }

    public function actionView($id)
    {
        $cfg = $this->cfg();
        $this->resolveParentIfNested($cfg);
        $this->authorize('view', $cfg);
        $this->resolveExpand($cfg);
        $model = $this->findModel($cfg, $id);

        $journalLines = [];
        $move = null;
        $moveId = $model->hasAttribute('move_id') ? (int) ($model->getAttribute('move_id') ?? 0) : 0;
        if ($moveId <= 0) {
            $moveId = (int) ((new Query())->from('accounts_account_moves')->where(['reference' => 'EXP/' . $model->id])->select('id')->scalar() ?: 0);
        }
        if ($moveId > 0) {
            $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
            $journalLines = (new Query())
                ->from(['l' => 'accounts_account_move_lines'])
                ->leftJoin('accounts_accounts a', 'a.id = l.account_id')
                ->where(['l.move_id' => $moveId])
                ->select([
                    'l.id', 'l.account_id', 'account_code' => 'a.code', 'account_name' => 'a.name',
                    'l.name', 'l.debit', 'l.credit', 'l.display_type',
                ])
                ->orderBy(['l.id' => SORT_ASC])
                ->all();
        }

        return [
            'data' => $this->serialize($model, $cfg),
            'journal_lines' => $journalLines,
            'move' => $move,
        ];
    }

    public function actionSubmit($id)
    {
        return $this->transition($id, [Expense::STATE_DRAFT, Expense::STATE_REJECTED], Expense::STATE_SUBMITTED, 'Pengeluaran diajukan.');
    }

    public function actionApprove($id)
    {
        return $this->transition($id, [Expense::STATE_SUBMITTED], Expense::STATE_APPROVED, 'Pengeluaran disetujui.', function (Expense $m) {
            $this->ensureFundColumns($m);
            $m->approved_at = gmdate('Y-m-d H:i:s');
            $m->approved_by = Yii::$app->access?->currentUserId();

            // Cadangkan dana sebesar perencanaan (bukan realisasi).
            $commit = (new FundService())->commitForExpense((float) $m->amount, [
                'date' => $m->date ?: gmdate('Y-m-d'),
                'description' => 'Pengeluaran ' . ($m->reference ?: ('#' . $m->id)) . ' — ' . $m->name,
                'title' => 'Kekurangan dana pengeluaran ' . ($m->reference ?: ('#' . $m->id)),
                'reason' => 'Saldo dana accounting tidak cukup untuk pengeluaran yang disetujui.',
                'source_type' => 'expense',
                'source_id' => (int) $m->id,
            ]);
            $m->fund_committed_amount = $commit['from_accounting'];
            $m->fund_request_id = $commit['request_id'];
        });
    }

    public function actionReject($id)
    {
        return $this->transition($id, [Expense::STATE_SUBMITTED, Expense::STATE_APPROVED], Expense::STATE_REJECTED, 'Pengeluaran ditolak.', function (Expense $m) {
            $this->releaseFunds($m);
            $m->approved_at = null;
            $m->approved_by = null;
        });
    }

    /**
     * Tandai dibayar sekaligus mengisi realisasi.
     *
     * Body opsional: { "actual_amount": 123456, "date": "YYYY-MM-DD" }.
     * Bila actual_amount tidak dikirim, realisasi dianggap sama dengan
     * perencanaan (tidak ada sisa yang dikembalikan).
     */
    public function actionPay($id)
    {
        $cfg = $this->cfg();
        $this->resolveExpand($cfg);
        $this->authorize('update', $cfg);

        /** @var Expense $model */
        $model = $this->findModel($cfg, $id);
        if ((string) $model->state !== Expense::STATE_APPROVED) {
            throw new BadRequestHttpException("Transisi tidak valid dari status '{$model->state}'.");
        }

        $body = $this->jsonBody();
        $this->ensureFundColumns($model);
        $committed = (float) $model->fund_committed_amount;
        $planned = (float) $model->amount;
        $requestId = $model->fund_request_id !== null ? (int) $model->fund_request_id : null;
        $actual = array_key_exists('actual_amount', $body) && $body['actual_amount'] !== '' && $body['actual_amount'] !== null
            ? (float) $body['actual_amount']
            : $planned;

        if ($actual < 0) {
            throw new ValidationException(['actual_amount' => ['Realisasi tidak boleh negatif.']]);
        }

        // Resolusi akun sebelum status diubah: bila akun belum lengkap, jangan
        // tandai pengeluaran lunas tanpa jurnal.
        $expenseAccountId = $this->expenseAccountId($model);
        $paymentJournal = $this->paymentJournal($model);
        $cashAccountId = $paymentJournal !== null ? $this->cashAccountId($paymentJournal) : null;
        if ($actual > 0) {
            if ($expenseAccountId === null) {
                throw new ValidationException(['account_id' => ['Akun beban pengeluaran belum diisi dan akun beban default tidak ditemukan.']]);
            }
            if ($paymentJournal === null || $cashAccountId === null) {
                throw new ValidationException([], 'Jurnal bank/kas dengan akun kas default belum tersedia untuk posting pengeluaran.');
            }
        }

        $settle = (new FundService())->settleExpense($committed, $actual, $requestId, [
            'date' => $model->date ?: gmdate('Y-m-d'),
            'description' => 'Realisasi pengeluaran ' . ($model->reference ?: ('#' . $model->id)),
            'source_type' => 'expense',
            'source_id' => (int) $model->id,
            'title' => 'Kelebihan realisasi ' . ($model->reference ?: ('#' . $model->id)),
        ]);

        $model->actual_amount = $actual;
        $model->returned_amount = $settle['returned'];
        $model->fund_request_id = $settle['request_id'];
        // Accounting menanggung min(committed, actual) + tambahan (bila ada).
        $model->fund_committed_amount = round(min($committed, $actual) + $settle['extra_from_accounting'], 4);
        $model->state = Expense::STATE_PAID;
        $model->paid_at = gmdate('Y-m-d H:i:s');
        $model->settled_at = gmdate('Y-m-d H:i:s');

        $transaction = Yii::$app->db->beginTransaction();
        try {
            if (!$model->save()) {
                throw new ValidationException($model->getErrors());
            }
            if ($actual > 0) {
                $this->postExpenseJournal($model, $expenseAccountId, $paymentJournal, $cashAccountId, $actual, $body);
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'data' => $this->serialize($model, $cfg, true),
            'message' => $settle['returned'] > 0
                ? 'Pengeluaran dibayar. Sisa ' . number_format($settle['returned'], 2, ',', '.') . ' dikembalikan ke dana accounting.'
                : 'Pengeluaran ditandai dibayar.',
        ];
    }

    public function actionCancel($id)
    {
        return $this->transition($id, [Expense::STATE_DRAFT, Expense::STATE_SUBMITTED, Expense::STATE_APPROVED, Expense::STATE_REJECTED], Expense::STATE_CANCELLED, 'Pengeluaran dibatalkan.', function (Expense $m) {
            $this->releaseFunds($m, 'Pengeluaran dibatalkan — dana dikembalikan');
        });
    }

    public function actionDraft($id)
    {
        return $this->transition($id, [Expense::STATE_CANCELLED, Expense::STATE_REJECTED], Expense::STATE_DRAFT, 'Pengeluaran dikembalikan ke draft.', function (Expense $m) {
            $m->approved_at = null;
            $m->approved_by = null;
            $m->paid_at = null;
        });
    }

    /** Kembalikan dana yang masih dicadangkan (hanya sekali). */
    private function releaseFunds(Expense $m, string $description = 'Pengeluaran dibatalkan — dana dikembalikan'): void
    {
        $this->ensureFundColumns($m);
        $committed = (float) $m->fund_committed_amount;
        if ($committed > 0 && !in_array((string) $m->state, [Expense::STATE_PAID], true)) {
            (new FundService())->releaseExpense($committed, [
                'date' => $m->date ?: gmdate('Y-m-d'),
                'description' => $description . ' (' . ($m->reference ?: ('#' . $m->id)) . ')',
                'source_type' => 'expense',
                'source_id' => (int) $m->id,
            ]);
        }
        // Permintaan dana kas terkait tidak diperlukan lagi.
        if ($m->fund_request_id !== null) {
            (new FundService())->cancelRequest((int) $m->fund_request_id, 'Dibatalkan karena pengeluaran ' . ($m->reference ?: ('#' . $m->id)) . ' dibatalkan/ditolak.');
            $m->fund_request_id = null;
        }
        $m->fund_committed_amount = 0;
        $m->returned_amount = 0;
    }

    /**
     * Pastikan kolom perencanaan/realisasi ada sebelum menulis ke model.
     *
     * Bila migrasi `migrate-expense-planning.sql` belum dijalankan di server,
     * `$m->fund_committed_amount` akan melempar UnknownPropertyException →
     * API menjawab 500 tanpa pesan. Di sini kita balas 422 dengan instruksi
     * yang bisa langsung ditindaklanjuti, alih-alih error mentah.
     */
    private function ensureFundColumns(Expense $m): void
    {
        foreach (['actual_amount', 'fund_committed_amount', 'returned_amount', 'fund_request_id', 'settled_at'] as $column) {
            if (!$m->hasAttribute($column)) {
                throw new ValidationException([], 'Migrasi belum dijalankan: kolom pengeluaran (perencanaan/realisasi) belum ada di server. Jalankan: bash scripts/sync-update.sh --no-build lalu rebuild API (docker compose up -d --build).');
            }
        }
    }

    private function transition(int|string $id, array $from, string $to, string $message, ?callable $beforeSave = null): array
    {
        $cfg = $this->cfg();
        $this->resolveExpand($cfg);
        $this->authorize('update', $cfg);

        /** @var Expense $model */
        $model = $this->findModel($cfg, $id);
        $current = (string) $model->state;
        if (!in_array($current, $from, true)) {
            throw new BadRequestHttpException("Transisi tidak valid dari status '{$current}'.");
        }

        $model->state = $to;
        if ($beforeSave) {
            $beforeSave($model);
        }
        if (!$model->save()) {
            throw new ValidationException($model->getErrors());
        }

        return [
            'data' => $this->serialize($model, $cfg, true),
            'message' => $message,
        ];
    }

    /** Akun beban: akun pengeluaran → akun kategori → akun beban default. */
    private function expenseAccountId(Expense $m): ?int
    {
        if (!empty($m->account_id)) {
            return (int) $m->account_id;
        }
        if (!empty($m->category_id)) {
            $accountId = (new Query())->from('expenses_categories')->select('account_id')->where(['id' => (int) $m->category_id])->scalar();
            if ($accountId !== false && $accountId !== null) {
                return (int) $accountId;
            }
        }
        $accountId = (new Query())->from('accounts_accounts')->where(['account_type' => 'expense'])->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $accountId === false || $accountId === null ? null : (int) $accountId;
    }

    /** Jurnal pembayaran: jurnal pengeluaran (bila punya akun kas) → jurnal bank/kas. */
    private function paymentJournal(Expense $m): ?array
    {
        if (!empty($m->journal_id)) {
            $journal = (new Query())->from('accounts_journals')->where(['id' => (int) $m->journal_id])->one();
            if ($journal && !empty($journal['default_account_id'])) {
                return $journal;
            }
        }

        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['in', 'type', ['bank', 'cash']])
            ->andWhere(['not', ['default_account_id' => null]])
            ->andWhere(['or', ['company_id' => $m->company_id], ['company_id' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($journal) {
            return $journal;
        }

        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['in', 'type', ['bank', 'cash']])
            ->orderBy(['id' => SORT_ASC])
            ->one();

        return $journal ?: null;
    }

    private function cashAccountId(array $journal): ?int
    {
        if (!empty($journal['default_account_id'])) {
            $exists = (new Query())->from('accounts_accounts')->where(['id' => (int) $journal['default_account_id']])->exists();
            if ($exists) {
                return (int) $journal['default_account_id'];
            }
        }
        $accountId = (new Query())->from('accounts_accounts')->where(['account_type' => 'asset_cash'])->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $accountId === false || $accountId === null ? null : (int) $accountId;
    }

    /** Posting Dr Beban / Cr Kas-Bank; idempoten per pengeluaran lewat referensi EXP/<id>. */
    private function postExpenseJournal(Expense $model, int $expenseAccountId, array $journal, int $cashAccountId, float $amount, array $body): void
    {
        $reference = 'EXP/' . $model->id;
        $exists = (new Query())
            ->from('accounts_account_moves')
            ->where(['reference' => $reference])
            ->andWhere(['!=', 'state', 'cancel'])
            ->exists();
        if ($exists) {
            return;
        }

        $date = $this->normalizeDate($body['date'] ?? null) ?? ($model->date ?: date('Y-m-d'));
        $label = $model->reference ?: ('#' . $model->id);

        (new AccountPoster())->createEntry([
            'journal_id' => (int) $journal['id'],
            'company_id' => $model->company_id !== null ? (int) $model->company_id : null,
            'currency_id' => $model->currency_id !== null ? (int) $model->currency_id : null,
            'date' => $date,
            'reference' => $reference,
            'move_type' => 'entry',
        ], [
            [
                'account_id' => $expenseAccountId,
                'debit' => $amount,
                'name' => 'Pengeluaran ' . $label . ' — ' . $model->name,
            ],
            [
                'account_id' => $cashAccountId,
                'credit' => $amount,
                'name' => 'Pembayaran ' . $label,
            ],
        ]);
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

    /** @return array<string,mixed> */
    private function jsonBody(): array
    {
        $raw = Yii::$app->request->getRawBody();
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : (array) Yii::$app->request->post();
    }
}
