<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\CurrencyRateService;

/**
 * Ringkasan untuk dashboard Accounting (dipakai halaman /accounting/dashboard).
 *
 * Satu endpoint mengembalikan beberapa agregat sekaligus agar halaman tidak
 * menembak banyak request: arus kas bulanan (uang masuk/keluar dari akun kas/bank),
 * total pendapatan/beban, sisa piutang/utang, dan dokumen terbaru.
 */
class AccountDashboardController extends ApiController
{
    public function actionSummary()
    {
        $db = Yii::$app->db;
        $months = $this->lastMonths(12);

        // --- Arus kas: debit (masuk) vs credit (keluar) pada akun kas/bank ----
        $rows = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['a.account_type' => 'asset_cash', 'm.state' => 'posted'])
            ->select([
                'month' => "DATE_FORMAT(m.date, '%Y-%m')",
                'inflow' => 'COALESCE(SUM(l.debit), 0)',
                'outflow' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy('month')
            ->all();

        $inflowByMonth = [];
        $outflowByMonth = [];
        foreach ($rows as $r) {
            $inflowByMonth[(string) $r['month']] = (float) $r['inflow'];
            $outflowByMonth[(string) $r['month']] = (float) $r['outflow'];
        }

        $cashflow = [];
        foreach ($months as $m) {
            $cashflow[] = [
                'month' => $m,
                'inflow' => $inflowByMonth[$m] ?? 0,
                'outflow' => $outflowByMonth[$m] ?? 0,
            ];
        }

        // --- Pendapatan & beban (dari baris jurnal yang sudah diposting) -------
        $pnl = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['in', 'a.account_type', ['income', 'expense']])
            ->select([
                'a.account_type',
                'net' => 'COALESCE(SUM(l.credit - l.debit), 0)',
            ])
            ->groupBy('a.account_type')
            ->all();

        $income = 0.0;
        $expense = 0.0;
        foreach ($pnl as $r) {
            if ((string) $r['account_type'] === 'income') {
                $income += (float) $r['net'];
            } else {
                $expense += (float) $r['net'];
            }
        }
        // Beban tampil sebagai nilai positif (debit melebihi credit).
        $expense = abs($expense);

        // --- Sisa piutang & utang (dokumen posted yang belum lunas) ------------
        $receivable = (float) (new Query())
            ->from('accounts_account_moves')
            ->where(['move_type' => 'out_invoice', 'state' => 'posted'])
            ->andWhere(['not', ['payment_state' => 'paid']])
            ->sum('amount_residual') ?? 0;

        $payable = (float) (new Query())
            ->from('accounts_account_moves')
            ->where(['move_type' => 'in_invoice', 'state' => 'posted'])
            ->andWhere(['not', ['payment_state' => 'paid']])
            ->sum('amount_residual') ?? 0;

        // --- Dokumen terbaru (invoice & bill) ----------------------------------
        $recent = (new Query())
            ->from('accounts_account_moves')
            ->where(['in', 'move_type', ['out_invoice', 'in_invoice']])
            ->orderBy(['id' => SORT_DESC])
            ->limit(8)
            ->all();

        $documents = array_map(static fn ($row) => [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'move_type' => $row['move_type'],
            'state' => $row['state'],
            'payment_state' => $row['payment_state'],
            'date' => $row['date'] !== null ? \app\components\BaseModel::toIso($row['date']) : null,
            'amount_total' => (float) $row['amount_total'],
            'amount_residual' => (float) $row['amount_residual'],
        ], $recent);

        // --- Nominal IDR untuk dokumen (basis laporan) ------------------------
        $rates = new CurrencyRateService();
        $baseIdr = $rates->baseCurrencyId();
        $toIdr = static fn (array $row) => $rates->toIdr(
            (float) $row['amount_total'],
            $row['currency_id'] !== null ? (int) $row['currency_id'] : $baseIdr,
        );

        $incomingIdr = 0.0;
        $outgoingIdr = 0.0;
        foreach ((new Query())
            ->from('accounts_account_moves')
            ->where(['state' => 'posted'])
            ->andWhere(['in', 'move_type', ['out_invoice', 'in_invoice']])
            ->all() as $row) {
            $idr = $toIdr($row);
            if ((string) $row['move_type'] === 'out_invoice') {
                $incomingIdr += $idr;
            } else {
                $outgoingIdr += $idr;
            }
        }

        return [
            'data' => [
                'cashflow' => $cashflow,
                'income' => round($income, 2),
                'expense' => round($expense, 2),
                'income_idr' => $rates->toIdr((float) $income, $baseIdr),
                'expense_idr' => $rates->toIdr((float) $expense, $baseIdr),
                'receivable' => round($receivable, 2),
                'payable' => round($payable, 2),
                'receivable_idr' => $rates->toIdr((float) $receivable, $baseIdr),
                'payable_idr' => $rates->toIdr((float) $payable, $baseIdr),
                'incoming_idr' => round($incomingIdr, 2),
                'outgoing_idr' => round($outgoingIdr, 2),
                'recent_documents' => $documents,
            ],
        ];
    }

    /** @return string[] 12 bulan terakhir dalam format YYYY-MM (ASC). */
    private function lastMonths(int $count): array
    {
        $out = [];
        $now = new \DateTimeImmutable('first day of this month');
        for ($i = $count - 1; $i >= 0; $i--) {
            $out[] = $now->modify('-' . $i . ' months')->format('Y-m');
        }

        return $out;
    }
}
