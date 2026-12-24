<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;

/**
 * Modul Cashflow — arus kas dari akun kas/bank (`accounts_accounts.account_type = asset_cash`).
 *
 * Query param (semua opsional, kecuali disebutkan):
 *   from         YYYY-MM-DD  awal periode  (default: awal bulan berjalan)
 *   to           YYYY-MM-DD  akhir periode  (default: hari ini)
 *   granularity  monthly|daily               pengelompokan deret waktu
 *   account_id   int                         batasi ke satu akun kas/bank
 *   direction    in|out                      batasi mutasi masuk/keluar
 *   q            string                      cari di nama jurnal / referensi / keterangan
 *   page, per_page                            pagination (endpoint entries)
 *
 * Hanya jurnal berstatus `posted` yang dihitung, dan baris yang sudah
 * di-soft-delete diabaikan.
 */
class CashflowController extends ApiController
{
    private const MAX_DAILY_POINTS = 366;

    protected function verbs(): array
    {
        return [
            'summary' => ['GET'],
            'accounts' => ['GET'],
            'entries' => ['GET'],
        ];
    }

    public function beforeAction($action)
    {
        // Read-only dan setara dashboard accounting: cukup autentikasi (Bearer token),
        // tanpa permission Spatie khusus sehingga tidak perlu seed izin baru.
        return parent::beforeAction($action);
    }

    /** Ringkasan arus kas: saldo awal/akhir, masuk, keluar, net, dan deret waktu. */
    public function actionSummary()
    {
        [$from, $to] = $this->resolveRange();
        $granularity = $this->resolveGranularity($from, $to);
        $accountId = $this->filterAccountId();

        $opening = $this->balanceUntil($from, false, $accountId);
        $closing = $this->balanceUntil($to, true, $accountId);

        $totals = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where($this->baseConditions($accountId))
            ->andWhere(['between', 'l.date', $from, $to])
            ->select([
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
                'entries' => 'COUNT(*)',
            ])
            ->one();

        $inflow = (float) ($totals['inflow'] ?? 0);
        $outflow = (float) ($totals['outflow'] ?? 0);

        // Pengeluaran operasional (payroll / expenses / PO yang sudah dibayar atau
        // terkonfirmasi) pada periode ini. Dipakai untuk "Saldo operasional":
        // saldo kas awal + arus kas bersih − operasional.
        [$operational, $operationalBySource] = $this->operationalOutflow($from, $to);
        $operationalBalance = $opening + ($inflow - $outflow) - $operational;

        return [
            'data' => [
                'range' => [
                    'from' => $from,
                    'to' => $to,
                    'granularity' => $granularity,
                    'days' => (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1,
                ],
                'opening_balance' => round($opening, 2),
                'closing_balance' => round($closing, 2),
                'inflow' => round($inflow, 2),
                'outflow' => round($outflow, 2),
                'net' => round($inflow - $outflow, 2),
                'operational_outflow' => round($operational, 2),
                'operational_by_source' => $operationalBySource,
                'operational_balance' => round($operationalBalance, 2),
                'final_balance' => round($closing, 2),
                'entries' => (int) ($totals['entries'] ?? 0),
                'series' => $this->series($from, $to, $granularity, $accountId),
                'by_account' => $this->byAccount($from, $to, $accountId),
                'by_journal' => $this->byJournal($from, $to, $accountId),
            ],
        ];
    }

    /**
     * Total pengeluaran operasional pada rentang tanggal, dalam IDR.
     *
     * Sumber & status sengaja sama dengan dashboard akuntansi agar angka antar
     * halaman konsisten: payroll `paid`, expenses `paid`, PO `purchase`/`done`.
     *
     * @return array{0:float,1:array<string,float>} [total, per sumber]
     */
    private function operationalOutflow(string $from, string $to): array
    {
        $sources = [
            'payroll' => ['payroll_payslips', 'payment_date', 'net_salary', ['state' => 'paid']],
            'expenses' => ['expenses_expenses', 'date', 'amount', ['state' => 'paid']],
            'po' => ['purchases_orders', 'ordered_at', 'total_amount', []],
        ];

        $bySource = [];
        $total = 0.0;

        foreach ($sources as $key => [$table, $dateColumn, $amountColumn, $conditions]) {
            $bySource[$key] = 0.0;
            if (!$this->hasTable($table)) {
                continue;
            }
            $query = (new Query())
                ->from($table)
                ->where($conditions)
                ->andWhere(['between', $dateColumn, $from . ' 00:00:00', $to . ' 23:59:59']);
            if ($this->hasColumn($table, 'deleted_at')) {
                $query->andWhere(['deleted_at' => null]);
            }
            if ($key === 'po') {
                $query->andWhere(['in', 'state', ['purchase', 'done']]);
            }
            $amount = (float) $query->sum($amountColumn);
            $bySource[$key] = round($amount, 2);
            $total += $amount;
        }

        return [round($total, 2), $bySource];
    }

    /** Cek tabel ada (dipakai agar modul opsional tidak memecahkan halaman). */
    private function hasTable(string $table): bool
    {
        try {
            return Yii::$app->db->getTableSchema($table, true) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Daftar akun kas/bank + saldo berjalan sampai `to`. */
    public function actionAccounts()
    {
        [, $to] = $this->resolveRange();

        $accounts = (new Query())
            ->from(['a' => 'accounts_accounts'])
            ->where(['a.account_type' => 'asset_cash'])
            ->orderBy(['a.code' => SORT_ASC, 'a.name' => SORT_ASC])
            ->select(['a.id', 'a.code', 'a.name', 'a.currency_id'])
            ->all();

        $balancesQuery = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['<=', 'l.date', $to]);

        if ($this->hasColumn('accounts_account_move_lines', 'deleted_at')) {
            $balancesQuery->andWhere(['l.deleted_at' => null]);
        }
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $balancesQuery->andWhere(['m.deleted_at' => null]);
        }

        $balances = $balancesQuery
            ->select([
                'account_id' => 'l.account_id',
                'balance' => 'COALESCE(SUM(l.debit - l.credit), 0)',
            ])
            ->groupBy(['l.account_id'])
            ->all();

        $map = [];
        foreach ($balances as $row) {
            $map[(int) $row['account_id']] = (float) $row['balance'];
        }

        $data = [];
        foreach ($accounts as $account) {
            $data[] = [
                'id' => (int) $account['id'],
                'code' => $account['code'],
                'name' => $account['name'],
                'currency_id' => $account['currency_id'] !== null ? (int) $account['currency_id'] : null,
                'balance' => round($map[(int) $account['id']] ?? 0.0, 2),
            ];
        }

        return ['data' => $data];
    }

    /** Mutasi kas (baris jurnal kas/bank) untuk periode terpilih. */
    public function actionEntries()
    {
        [$from, $to] = $this->resolveRange();
        $accountId = $this->filterAccountId();
        $direction = strtolower((string) Yii::$app->request->get('direction', ''));
        $search = trim((string) Yii::$app->request->get('q', ''));

        $page = max(1, (int) Yii::$app->request->get('page', 1));
        $perPage = (int) Yii::$app->request->get('per_page', 25);
        $perPage = $perPage > 0 ? min(200, $perPage) : 25;

        $query = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->leftJoin('accounts_journals j', 'j.id = l.journal_id')
            ->leftJoin('partners_partners p', 'p.id = l.partner_id')
            ->where($this->baseConditions($accountId))
            ->andWhere(['between', 'l.date', $from, $to]);

        if ($direction === 'in') {
            $query->andWhere(['>', 'l.debit', 0]);
        } elseif ($direction === 'out') {
            $query->andWhere(['>', 'l.credit', 0]);
        }

        if ($search !== '') {
            $query->andWhere([
                'or',
                ['like', 'm.name', $search],
                ['like', 'l.name', $search],
                ['like', 'l.reference', $search],
                ['like', 'p.name', $search],
            ]);
        }

        $total = (int) $query->count();

        $rows = $query
            ->orderBy(['l.date' => SORT_DESC, 'l.id' => SORT_DESC])
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->select([
                'l.id', 'l.date', 'l.name', 'l.reference', 'l.debit', 'l.credit',
                'l.move_id', 'l.account_id', 'l.journal_id', 'l.partner_id',
                'account_name' => 'a.name',
                'account_code' => 'a.code',
                'move_name' => 'm.name',
                'move_type' => 'm.move_type',
                'journal_name' => 'j.name',
                'partner_name' => 'p.name',
            ])
            ->all();

        $data = array_map(static fn ($row) => [
            'id' => (int) $row['id'],
            'date' => $row['date'] !== null ? \app\components\BaseModel::toIso($row['date']) : null,
            'name' => $row['name'],
            'reference' => $row['reference'],
            'move_id' => (int) $row['move_id'],
            'move_name' => $row['move_name'],
            'move_type' => $row['move_type'],
            'account_id' => (int) $row['account_id'],
            'account_name' => $row['account_name'],
            'account_code' => $row['account_code'],
            'journal_id' => $row['journal_id'] !== null ? (int) $row['journal_id'] : null,
            'journal_name' => $row['journal_name'],
            'partner_id' => $row['partner_id'] !== null ? (int) $row['partner_id'] : null,
            'partner_name' => $row['partner_name'],
            'inflow' => round((float) $row['debit'], 2),
            'outflow' => round((float) $row['credit'], 2),
            'net' => round((float) $row['debit'] - (float) $row['credit'], 2),
        ], $rows);

        return $this->paginatedEnvelope($data, $page, $perPage, $total);
    }

    /** Envelope pagination yang sama bentuknya dengan ResourceController. */
    private function paginatedEnvelope(array $data, int $page, int $perPage, int $total): array
    {
        $lastPage = max(1, (int) ceil($total / $perPage));
        $request = Yii::$app->request;
        $base = strtok($request->getAbsoluteUrl(), '?');
        $queryParams = $request->getQueryParams();
        unset($queryParams['page'], $queryParams['resource']);

        $make = function (int $p) use ($base, $queryParams): string {
            $params = $queryParams;
            $params['page'] = $p;
            return $base . '?' . http_build_query($params);
        };

        return [
            'data' => $data,
            'links' => [
                'first' => $make(1),
                'last' => $make($lastPage),
                'prev' => $page > 1 ? $make($page - 1) : null,
                'next' => $page < $lastPage ? $make($page + 1) : null,
            ],
            'meta' => [
                'current_page' => $page,
                'from' => $total === 0 ? null : ($page - 1) * $perPage + 1,
                'last_page' => $lastPage,
                'path' => $base,
                'per_page' => $perPage,
                'to' => $total === 0 ? null : min($total, $page * $perPage),
                'total' => $total,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */

    /**
     * Kondisi dasar semua query cashflow.
     *
     * Filter `l.deleted_at` hanya ditambahkan bila kolomnya memang ada: kolom itu
     * tidak dibuat oleh semua jalur instalasi, dan query yang menyentuhnya di
     * instalasi tanpa kolom akan gagal "Unknown column 'deleted_at'".
     */
    private function baseConditions(?int $accountId): array
    {
        $conditions = ['m.state' => 'posted', 'a.account_type' => 'asset_cash'];

        if ($this->hasColumn('accounts_account_move_lines', 'deleted_at')) {
            $conditions['l.deleted_at'] = null;
        }
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $conditions['m.deleted_at'] = null;
        }
        if ($accountId !== null) {
            $conditions['l.account_id'] = $accountId;
        }
        return $conditions;
    }

    /** Apakah tabel punya kolom tertentu (di-cache per request). */
    private function hasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $cache)) {
            try {
                $cache[$key] = Yii::$app->db->getTableSchema($table, true)?->getColumn($column) !== null;
            } catch (\Throwable $e) {
                $cache[$key] = false;
            }
        }
        return $cache[$key];
    }

    /** Saldo kas/bank sampai tanggal tertentu (inklusif bila `$inclusive`). */
    private function balanceUntil(string $date, bool $inclusive, ?int $accountId): float
    {
        $query = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where($this->baseConditions($accountId));

        if ($inclusive) {
            $query->andWhere(['<=', 'l.date', $date]);
        } else {
            $query->andWhere(['<', 'l.date', $date]);
        }

        return (float) ($query->select(['net' => 'COALESCE(SUM(l.debit - l.credit), 0)'])->scalar() ?: 0);
    }

    private function series(string $from, string $to, string $granularity, ?int $accountId): array
    {
        $bucketExpr = $granularity === 'daily'
            ? "DATE_FORMAT(l.date, '%Y-%m-%d')"
            : "DATE_FORMAT(l.date, '%Y-%m')";

        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where($this->baseConditions($accountId))
            ->andWhere(['between', 'l.date', $from, $to])
            ->select([
                'bucket' => $bucketExpr,
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['bucket'])
            ->all();

        $inflow = [];
        $outflow = [];
        foreach ($rows as $row) {
            $inflow[(string) $row['bucket']] = (float) $row['inflow'];
            $outflow[(string) $row['bucket']] = (float) $row['outflow'];
        }

        $out = [];
        foreach ($this->buckets($from, $to, $granularity) as $bucket) {
            $in = round($inflow[$bucket] ?? 0.0, 2);
            $ex = round($outflow[$bucket] ?? 0.0, 2);
            $out[] = ['bucket' => $bucket, 'inflow' => $in, 'outflow' => $ex, 'net' => round($in - $ex, 2)];
        }

        return $out;
    }

    private function byAccount(string $from, string $to, ?int $accountId): array
    {
        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where($this->baseConditions($accountId))
            ->andWhere(['between', 'l.date', $from, $to])
            ->select([
                'id' => 'a.id', 'code' => 'a.code', 'name' => 'a.name',
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['a.id', 'a.code', 'a.name'])
            ->orderBy(['a.code' => SORT_ASC])
            ->all();

        return array_map(static fn ($row) => [
            'id' => (int) $row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'inflow' => round((float) $row['inflow'], 2),
            'outflow' => round((float) $row['outflow'], 2),
            'net' => round((float) $row['inflow'] - (float) $row['outflow'], 2),
        ], $rows);
    }

    private function byJournal(string $from, string $to, ?int $accountId): array
    {
        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->leftJoin('accounts_journals j', 'j.id = l.journal_id')
            ->where($this->baseConditions($accountId))
            ->andWhere(['between', 'l.date', $from, $to])
            ->select([
                'id' => 'j.id', 'name' => 'j.name', 'type' => 'j.type',
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['j.id', 'j.name', 'j.type'])
            ->orderBy(['j.name' => SORT_ASC])
            ->all();

        return array_map(static fn ($row) => [
            'id' => $row['id'] !== null ? (int) $row['id'] : null,
            'name' => $row['name'],
            'type' => $row['type'],
            'inflow' => round((float) $row['inflow'], 2),
            'outflow' => round((float) $row['outflow'], 2),
            'net' => round((float) $row['inflow'] - (float) $row['outflow'], 2),
        ], $rows);
    }

    /** @return array{0:string,1:string} */
    private function resolveRange(): array
    {
        $request = Yii::$app->request;
        $today = new \DateTimeImmutable('today');

        $to = $this->parseDate((string) $request->get('to', '')) ?? $today;
        $from = $this->parseDate((string) $request->get('from', '')) ?? $to->modify('first day of this month');

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from->format('Y-m-d'), $to->format('Y-m-d')];
    }

    private function resolveGranularity(string $from, string $to): string
    {
        $granularity = strtolower((string) Yii::$app->request->get('granularity', 'daily'));
        if (!in_array($granularity, ['monthly', 'daily'], true)) {
            $granularity = 'daily';
        }

        $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;
        if ($granularity === 'daily' && $days > self::MAX_DAILY_POINTS) {
            return 'monthly';
        }

        return $granularity;
    }

    private function filterAccountId(): ?int
    {
        $value = Yii::$app->request->get('account_id');
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }
        return (int) $value;
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return ($date && $date->format('Y-m-d') === $value) ? $date : null;
    }

    /** @return string[] */
    private function buckets(string $from, string $to, string $granularity): array
    {
        $cursor = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);

        if ($granularity === 'daily') {
            $step = '+1 day';
            $format = 'Y-m-d';
        } else {
            $cursor = $cursor->modify('first day of this month');
            $end = $end->modify('first day of this month');
            $step = '+1 month';
            $format = 'Y-m';
        }

        $out = [];
        $guard = 0;
        while ($cursor <= $end && $guard < 1000) {
            $out[] = $cursor->format($format);
            $cursor = $cursor->modify($step);
            $guard++;
        }

        return $out;
    }
}
