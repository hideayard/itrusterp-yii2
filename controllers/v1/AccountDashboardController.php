<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\CurrencyRateService;

/**
 * Ringkasan untuk dashboard Accounting (dipakai halaman /accounting/dashboard).
 *
 * Query param (semua opsional):
 *   from         YYYY-MM-DD  awal periode (default: tgl 1, 11 bulan lalu)
 *   to           YYYY-MM-DD  akhir periode (default: hari ini)
 *   granularity  monthly|daily  pengelompokan deret waktu (default: monthly)
 *   sources      payroll,expenses,po  sumber pengeluaran operasional yang dihitung
 *                (default: ketiganya)
 *
 * Semua angka mengikuti rentang tanggal (kolom `accounts_account_moves.date`),
 * sehingga memilih periode tertentu benar-benar memfilter seluruh kartu.
 *
 * Selain angka akuntansi (yang berasal dari jurnal posted), dashboard juga
 * merangkum pengeluaran operasional dari modul Payroll, Expenses, dan Purchase
 * Order. Angka ini ditampilkan terpisah agar tidak dihitung dua kali dengan
 * beban yang sudah diposting ke jurnal.
 */
class AccountDashboardController extends ApiController
{
    /** Batas titik pada mode harian agar grafik tetap terbaca. */
    private const MAX_DAILY_POINTS = 366;

    /** Sumber pengeluaran operasional yang dikenal dashboard. */
    private const SOURCES = ['payroll', 'expenses', 'po'];

    public function actionSummary()
    {
        $request = Yii::$app->request;

        [$from, $to] = $this->resolveRange(
            (string) $request->get('from', ''),
            (string) $request->get('to', ''),
        );

        $granularity = strtolower((string) $request->get('granularity', 'monthly'));
        if (!in_array($granularity, ['monthly', 'daily'], true)) {
            $granularity = 'monthly';
        }

        $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;

        // Rentang panjang + harian → terlalu padat, turunkan ke bulanan.
        if ($granularity === 'daily' && $days > self::MAX_DAILY_POINTS) {
            $granularity = 'monthly';
        }

        $income = $this->postedAccountNet($from, $to, ['income']);
        $expense = abs($this->postedAccountNet($from, $to, ['expense']));

        $rates = new CurrencyRateService();
        $baseIdr = $rates->baseCurrencyId();

        [$incomingIdr, $outgoingIdr] = $this->documentTotalsIdr($from, $to, $rates, $baseIdr);
        $receivable = $this->outstanding('out_invoice', $from, $to);
        $payable = $this->outstanding('in_invoice', $from, $to);

        $sources = $this->resolveSources($request->get('sources', null));
        $operational = $this->operationalOutflow($from, $to, $granularity, $sources, $rates, $baseIdr);

        // Saldo perusahaan = total aset − total kewajiban (posisi s/d akhir periode).
        $companyBalance = $this->balanceSheet($to);

        return [
            'data' => [
                'range' => [
                    'from' => $from,
                    'to' => $to,
                    'granularity' => $granularity,
                    'days' => $days,
                ],
                'cashflow' => $this->cashflow($from, $to, $granularity, $operational['series']),
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'income_idr' => $rates->toIdr($income, $baseIdr),
                'expense_idr' => $rates->toIdr($expense, $baseIdr),
                'receivable' => round($receivable, 2),
                'payable' => round($payable, 2),
                'receivable_idr' => $rates->toIdr($receivable, $baseIdr),
                'payable_idr' => $rates->toIdr($payable, $baseIdr),
                'incoming_idr' => round($incomingIdr, 2),
                'outgoing_idr' => round($outgoingIdr, 2),
                'sources' => $sources,
                'operational' => $operational,
                'company_balance' => $companyBalance,
                'recent_documents' => $this->recentDocuments($from, $to),
            ],
        ];
    }

    /**
     * Sumber pengeluaran yang diaktifkan.
     *
     * Menerima bentuk apa pun yang dikirim UI:
     *   sources=payroll,expenses   (string koma)
     *   sources[]=payroll&sources[]=expenses  (array — dipakai checkbox form)
     *
     * Absen/`null` = semua sumber aktif (default). String kosong, array kosong,
     * atau `none` = TIDAK ada sumber aktif — ini yang membuat pengguna bisa
     * benar-benar mematikan semua sumber (sebelumnya mustahil: kosong = semua).
     *
     * @param mixed $raw
     * @return array<string,bool>
     */
    private function resolveSources($raw): array
    {
        if ($raw === null) {
            $picked = self::SOURCES;
        } else {
            $values = is_array($raw) ? $raw : explode(',', (string) $raw);
            $picked = [];
            foreach ($values as $value) {
                $value = strtolower(trim((string) $value));
                if ($value !== '') {
                    $picked[] = $value;
                }
            }
            $picked = array_values(array_intersect(self::SOURCES, $picked));
        }

        $out = [];
        foreach (self::SOURCES as $source) {
            $out[$source] = in_array($source, $picked, true);
        }

        return $out;
    }

    /**
     * Pengeluaran operasional dari Payroll, Expenses, dan PO pada rentang tanggal.
     *
     * - payroll : slip gaji berstatus `paid` (tanggal bayar)
     * - expenses: pengeluaran berstatus `paid` (tanggal pengeluaran)
     * - po      : purchase order yang sudah dikonfirmasi (`purchase`/`done`)
     *
     * Semua nominal dikonversi ke IDR.
     */
    private function operationalOutflow(
        string $from,
        string $to,
        string $granularity,
        array $sources,
        CurrencyRateService $rates,
        int $baseIdr,
    ): array {
        $bucketExpr = $granularity === 'daily'
            ? "DATE_FORMAT(%s, '%%Y-%%m-%%d')"
            : "DATE_FORMAT(%s, '%%Y-%%m')";

        $perSource = [];
        $seriesAcc = [];

        foreach (self::SOURCES as $source) {
            $perSource[$source] = ['count' => 0, 'total_idr' => 0.0];
            if (empty($sources[$source])) {
                continue;
            }

            [$table, $dateColumn, $amountColumn, $conditions] = match ($source) {
                'payroll' => ['payroll_payslips', 'payment_date', 'net_salary', ['state' => 'paid']],
                'expenses' => ['expenses_expenses', 'date', 'amount', ['state' => 'paid']],
                'po' => ['purchases_orders', 'ordered_at', 'total_amount', []],
            };

            $query = (new Query())
                ->from($table)
                ->where($conditions)
                ->andWhere(['deleted_at' => null])
                ->andWhere(['between', $dateColumn, $from . ' 00:00:00', $to . ' 23:59:59']);

            if ($source === 'po') {
                $query->andWhere(['in', 'state', ['purchase', 'done']]);
            }

            $rows = $query->select([
                'bucket' => sprintf($bucketExpr, $dateColumn),
                'currency_id' => 'currency_id',
                'amount' => "COALESCE(SUM({$amountColumn}), 0)",
                'cnt' => 'COUNT(*)',
            ])->groupBy(['bucket', 'currency_id'])->all();

            foreach ($rows as $row) {
                $currencyId = $row['currency_id'] !== null ? (int) $row['currency_id'] : $baseIdr;
                $idr = $rates->toIdr((float) $row['amount'], $currencyId);

                $perSource[$source]['count'] += (int) $row['cnt'];
                $perSource[$source]['total_idr'] += $idr;

                $bucket = (string) $row['bucket'];
                $seriesAcc[$bucket][$source] = ($seriesAcc[$bucket][$source] ?? 0.0) + $idr;
            }
        }

        $series = [];
        foreach ($this->buckets($from, $to, $granularity) as $bucket) {
            $row = ['bucket' => $bucket];
            foreach (self::SOURCES as $source) {
                $row[$source] = round($seriesAcc[$bucket][$source] ?? 0.0, 2);
            }
            $row['total'] = round($row['payroll'] + $row['expenses'] + $row['po'], 2);
            $series[] = $row;
        }

        $total = 0.0;
        foreach ($perSource as $item) {
            $item['total_idr'] = round($item['total_idr'], 2);
            $total += $item['total_idr'];
        }

        return [
            'total_idr' => round($total, 2),
            'by_source' => $perSource,
            'series' => $series,
        ];
    }

    /** Normalisasi rentang: default 12 bulan terakhir s/d hari ini. */
    private function resolveRange(string $from, string $to): array
    {
        $today = new \DateTimeImmutable('today');

        $toDt = $this->parseDate($to) ?? $today;
        $fromDt = $this->parseDate($from) ?? $toDt->modify('first day of -11 months');

        if ($fromDt > $toDt) {
            [$fromDt, $toDt] = [$toDt, $fromDt];
        }

        return [$fromDt->format('Y-m-d'), $toDt->format('Y-m-d')];
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);

        return ($dt && $dt->format('Y-m-d') === $value) ? $dt : null;
    }

    /**
     * Arus kas dari akun kas/bank yang sudah diposting.
     * Deret selalu lengkap — periode tanpa transaksi diisi 0.
     *
     * `operational_outflow` = total pengeluaran operasional (payroll + expenses +
     * PO sesuai sumber yang dipilih) pada bucket yang sama. Ditampilkan terpisah
     * dari `outflow` (jurnal kas) supaya tidak tercampur / terhitung dua kali;
     * UI memakai keduanya di grafik "Uang masuk vs keluar".
     */
    private function cashflow(string $from, string $to, string $granularity, array $operationalSeries = []): array
    {
        $bucketExpr = $granularity === 'daily'
            ? "DATE_FORMAT(m.date, '%Y-%m-%d')"
            : "DATE_FORMAT(m.date, '%Y-%m')";

        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['a.account_type' => 'asset_cash', 'm.state' => 'posted'])
            ->andWhere(['between', 'm.date', $from, $to])
            ->select([
                'bucket' => $bucketExpr,
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy('bucket')
            ->all();

        $inflow = [];
        $outflow = [];
        foreach ($rows as $r) {
            $inflow[(string) $r['bucket']] = (float) $r['inflow'];
            $outflow[(string) $r['bucket']] = (float) $r['outflow'];
        }

        $operational = [];
        foreach ($operationalSeries as $row) {
            $operational[(string) $row['bucket']] = (float) ($row['total'] ?? 0);
        }

        $out = [];
        foreach ($this->buckets($from, $to, $granularity) as $bucket) {
            $out[] = [
                'bucket' => $bucket,
                'month' => $bucket,
                'inflow' => $inflow[$bucket] ?? 0.0,
                'outflow' => $outflow[$bucket] ?? 0.0,
                'operational_outflow' => $operational[$bucket] ?? 0.0,
            ];
        }

        return $out;
    }

    /**
     * Posisi neraca s/d tanggal `to` (jurnal posted).
     *
     * Aset dan kewajiban memakai tanda berbeda: saldo aset = debit − credit,
     * kewajiban = credit − debit. Saldo perusahaan = aset − kewajiban.
     *
     * @return array<string,mixed>
     */
    private function balanceSheet(string $to): array
    {
        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['<=', 'm.date', $to])
            ->andWhere(['like', 'a.account_type', 'asset%'])
            ->select([
                'account_type' => 'a.account_type',
                'debit' => 'COALESCE(SUM(l.debit), 0)',
                'credit' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['a.account_type'])
            ->all();

        // Kewajiban & ekuitas dipisah karena query `asset%` hanya mengambil aset.
        $other = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['<=', 'm.date', $to])
            ->andWhere(['or', ['like', 'a.account_type', 'liability%'], ['like', 'a.account_type', 'equity%']])
            ->select([
                'account_type' => 'a.account_type',
                'debit' => 'COALESCE(SUM(l.debit), 0)',
                'credit' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['a.account_type'])
            ->all();

        $byType = [];
        $assets = 0.0;
        foreach ($rows as $row) {
            $net = (float) $row['debit'] - (float) $row['credit'];
            $byType[(string) $row['account_type']] = round($net, 2);
            $assets += $net;
        }

        $liabilities = 0.0;
        $equity = 0.0;
        foreach ($other as $row) {
            $net = (float) $row['credit'] - (float) $row['debit'];
            $type = (string) $row['account_type'];
            $byType[$type] = round($net, 2);
            if (str_starts_with($type, 'liability')) {
                $liabilities += $net;
            } else {
                $equity += $net;
            }
        }

        $cash = 0.0;
        foreach (['asset_cash', 'asset_current'] as $type) {
            $cash += $byType[$type] ?? 0.0;
        }

        return [
            'as_of' => $to,
            'assets' => round($assets, 2),
            'liabilities' => round($liabilities, 2),
            'equity' => round($equity, 2),
            'net_worth' => round($assets - $liabilities, 2),
            'cash' => round($cash, 2),
            'by_type' => $byType,
        ];
    }

    /** @return string[] bucket berurutan (YYYY-MM atau YYYY-MM-DD). */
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

    /** Neto akun (credit - debit) tipe tertentu pada rentang tanggal. */
    private function postedAccountNet(string $from, string $to, array $types): float
    {
        $value = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['in', 'a.account_type', $types])
            ->andWhere(['between', 'm.date', $from, $to])
            ->select(['net' => 'COALESCE(SUM(l.credit - l.debit), 0)'])
            ->scalar();

        return (float) ($value ?: 0);
    }

    /** Sisa piutang/utang dokumen posted yang belum lunas pada rentang tanggal. */
    private function outstanding(string $moveType, string $from, string $to): float
    {
        $value = (new Query())
            ->from('accounts_account_moves')
            ->where(['move_type' => $moveType, 'state' => 'posted'])
            ->andWhere(['not', ['payment_state' => 'paid']])
            ->andWhere(['between', 'date', $from, $to])
            ->sum('amount_residual');

        return (float) ($value ?: 0);
    }

    private function recentDocuments(string $from, string $to): array
    {
        $rows = (new Query())
            ->from(['m' => 'accounts_account_moves'])
            ->leftJoin('partners_partners p', 'p.id = m.partner_id')
            ->where(['in', 'm.move_type', ['out_invoice', 'in_invoice']])
            ->andWhere(['between', 'm.date', $from, $to])
            ->orderBy(['m.id' => SORT_DESC])
            ->limit(8)
            ->select([
                'm.id', 'm.name', 'm.move_type', 'm.state', 'm.payment_state', 'm.date',
                'm.amount_total', 'm.amount_residual',
                'partner_id' => 'm.partner_id',
                'partner_name' => 'p.name',
            ])
            ->all();

        return array_map(static fn ($row) => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'move_type' => $row['move_type'],
            'state' => $row['state'],
            'payment_state' => $row['payment_state'],
            'date' => $row['date'] !== null ? \app\components\BaseModel::toIso($row['date']) : null,
            'amount_total' => (float) $row['amount_total'],
            'amount_residual' => (float) $row['amount_residual'],
            'partner_id' => $row['partner_id'] !== null ? (int) $row['partner_id'] : null,
            'partner_name' => $row['partner_name'],
        ], $rows);
    }

    /** @return array{0:float,1:float} [masuk, keluar] dalam IDR. */
    private function documentTotalsIdr(string $from, string $to, CurrencyRateService $rates, int $baseIdr): array
    {
        $rows = (new Query())
            ->from('accounts_account_moves')
            ->where(['state' => 'posted'])
            ->andWhere(['in', 'move_type', ['out_invoice', 'in_invoice']])
            ->andWhere(['between', 'date', $from, $to])
            ->select(['move_type', 'amount_total', 'currency_id'])
            ->all();

        $incoming = 0.0;
        $outgoing = 0.0;
        foreach ($rows as $row) {
            $idr = $rates->toIdr(
                (float) $row['amount_total'],
                $row['currency_id'] !== null ? (int) $row['currency_id'] : $baseIdr,
            );
            if ((string) $row['move_type'] === 'out_invoice') {
                $incoming += $idr;
            } else {
                $outgoing += $idr;
            }
        }

        return [$incoming, $outgoing];
    }
}
