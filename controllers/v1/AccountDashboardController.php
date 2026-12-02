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
 *
 * Semua angka mengikuti rentang tanggal (kolom `accounts_account_moves.date`),
 * sehingga memilih periode tertentu benar-benar memfilter seluruh kartu.
 */
class AccountDashboardController extends ApiController
{
    /** Batas titik pada mode harian agar grafik tetap terbaca. */
    private const MAX_DAILY_POINTS = 366;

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

        return [
            'data' => [
                'range' => [
                    'from' => $from,
                    'to' => $to,
                    'granularity' => $granularity,
                    'days' => $days,
                ],
                'cashflow' => $this->cashflow($from, $to, $granularity),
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
                'recent_documents' => $this->recentDocuments($from, $to),
            ],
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
     */
    private function cashflow(string $from, string $to, string $granularity): array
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

        $out = [];
        foreach ($this->buckets($from, $to, $granularity) as $bucket) {
            $out[] = [
                'bucket' => $bucket,
                'month' => $bucket,
                'inflow' => $inflow[$bucket] ?? 0.0,
                'outflow' => $outflow[$bucket] ?? 0.0,
            ];
        }

        return $out;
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
            ->from('accounts_account_moves')
            ->where(['in', 'move_type', ['out_invoice', 'in_invoice']])
            ->andWhere(['between', 'date', $from, $to])
            ->orderBy(['id' => SORT_DESC])
            ->limit(8)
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
