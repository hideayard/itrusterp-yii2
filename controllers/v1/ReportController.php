<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\ValidationException;

/**
 * Laporan keuangan dari buku besar (jurnal posted):
 * Laba Rugi, Neraca, Perubahan Ekuitas, Rasio, dan diagnostik jurnal.
 *
 * Query param: from, to (YYYY-MM-DD). Default: awal tahun berjalan s/d hari ini.
 */
class ReportController extends ApiController
{
    protected function verbs(): array
    {
        return [
            'summary' => ['GET'],
        ];
    }

    public function beforeAction($action)
    {
        return parent::beforeAction($action);
    }

    public function actionSummary()
    {
        $request = Yii::$app->request;
        $from = $this->parseDate((string) $request->get('from', '')) ?? date('Y-01-01');
        $to = $this->parseDate((string) $request->get('to', '')) ?? date('Y-m-d');
        if ($from > $to) {
            throw new ValidationException(['from' => ['Tanggal awal tidak boleh melebihi tanggal akhir.']]);
        }

        [$revenueTotal, $revenueAccounts] = $this->balances($from, $to, ['income', 'income_other'], true);
        [$cogsTotal, $cogsAccounts] = $this->balances($from, $to, ['expense_direct_cost'], false);
        [$opexTotal, $opexAccounts] = $this->expenseBalances($from, $to);

        $grossProfit = round($revenueTotal - $cogsTotal, 2);
        $operatingProfit = round($grossProfit - $opexTotal, 2);
        $netProfit = $operatingProfit;

        [$assetsTotal, $assetAccounts] = $this->balances(null, $to, null, false, 'asset%');
        [$liabilitiesTotal, $liabilityAccounts] = $this->balances(null, $to, null, true, 'liability%');
        [$equityTotal, $equityAccounts] = $this->balances(null, $to, null, true, 'equity%');

        $incomeAll = $this->balances(null, $to, ['income', 'income_other'], true)[0];
        $expenseAll = $this->balances(null, $to, null, false, 'expense%')[0];
        $currentEarnings = round($incomeAll - $expenseAll, 2);

        $totalEquityWithEarnings = round($equityTotal + $currentEarnings, 2);
        $difference = round($assetsTotal - $liabilitiesTotal - $totalEquityWithEarnings, 2);

        $dayBefore = date('Y-m-d', strtotime($from . ' -1 day'));
        $openingEquityAccount = $this->balances(null, $dayBefore, null, true, 'equity%')[0];
        $openingIncome = $this->balances(null, $dayBefore, ['income', 'income_other'], true)[0];
        $openingExpense = $this->balances(null, $dayBefore, null, false, 'expense%')[0];
        $openingEquity = round($openingEquityAccount + $openingIncome - $openingExpense, 2);
        $equityMovements = round($equityTotal - $this->balances(null, $dayBefore, null, true, 'equity%')[0], 2);
        $closingEquity = round($equityTotal + $currentEarnings, 2);

        return [
            'data' => [
                'range' => [
                    'from' => $from,
                    'to' => $to,
                ],
                'profit_loss' => [
                    'revenue_total' => round($revenueTotal, 2),
                    'revenue_accounts' => $revenueAccounts,
                    'cogs_total' => round($cogsTotal, 2),
                    'cogs_accounts' => $cogsAccounts,
                    'gross_profit' => $grossProfit,
                    'opex_total' => round($opexTotal, 2),
                    'opex_accounts' => $opexAccounts,
                    'operating_profit' => $operatingProfit,
                    'net_profit' => $netProfit,
                ],
                'balance_sheet' => [
                    'as_of' => $to,
                    'total_assets' => round($assetsTotal, 2),
                    'assets' => $assetAccounts,
                    'total_liabilities' => round($liabilitiesTotal, 2),
                    'liabilities' => $liabilityAccounts,
                    'total_equity_accounts' => round($equityTotal, 2),
                    'equity_accounts' => $equityAccounts,
                    'current_earnings' => $currentEarnings,
                    'total_equity' => $totalEquityWithEarnings,
                    'difference' => $difference,
                    'is_balanced' => abs($difference) < 0.01,
                ],
                'equity_statement' => [
                    'opening_equity' => $openingEquity,
                    'net_profit' => $netProfit,
                    'equity_movements' => $equityMovements,
                    'closing_equity' => $closingEquity,
                ],
                'ratios' => $this->ratios(
                    $to,
                    $revenueTotal,
                    $netProfit,
                    $assetsTotal,
                    $liabilitiesTotal,
                    $totalEquityWithEarnings,
                ),
                'diagnostics' => $this->diagnostics(),
            ],
        ];
    }

    /**
     * Saldo akun per tipe. $typePattern dipakai untuk prefix (mis. asset%).
     *
     * @return array{0:float,1:array<int,array<string,mixed>>}
     */
    private function balances(?string $from, string $to, ?array $types, bool $creditPositive, ?string $typePattern = null): array
    {
        $query = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['<=', 'm.date', $to]);
        if ($from !== null) {
            $query->andWhere(['>=', 'm.date', $from]);
        }
        if ($types !== null) {
            $query->andWhere(['in', 'a.account_type', $types]);
        }
        if ($typePattern !== null) {
            $query->andWhere('a.account_type LIKE :typePattern', [':typePattern' => $typePattern]);
        }

        $rows = $query
            ->select([
                'account_id' => 'a.id',
                'code' => 'a.code',
                'name' => 'a.name',
                'account_type' => 'a.account_type',
                'debit' => 'COALESCE(SUM(l.debit), 0)',
                'credit' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['a.id', 'a.code', 'a.name', 'a.account_type'])
            ->orderBy(['a.code' => SORT_ASC, 'a.id' => SORT_ASC])
            ->all();

        $total = 0.0;
        $accounts = [];
        foreach ($rows as $row) {
            $debit = (float) $row['debit'];
            $credit = (float) $row['credit'];
            $amount = round($creditPositive ? $credit - $debit : $debit - $credit, 2);
            if (abs($amount) < 0.005) {
                continue;
            }
            $total += $amount;
            $accounts[] = [
                'account_id' => (int) $row['account_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'account_type' => $row['account_type'],
                'amount' => $amount,
            ];
        }

        return [round($total, 2), $accounts];
    }

    /** Beban (semua tipe expense kecuali HPP) untuk Laba Rugi periode. */
    private function expenseBalances(string $from, string $to): array
    {
        $query = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_accounts a', 'a.id = l.account_id')
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['between', 'm.date', $from, $to])
            ->andWhere('a.account_type LIKE :expensePattern', [':expensePattern' => 'expense%'])
            ->andWhere(['!=', 'a.account_type', 'expense_direct_cost']);

        $rows = $query
            ->select([
                'account_id' => 'a.id',
                'code' => 'a.code',
                'name' => 'a.name',
                'account_type' => 'a.account_type',
                'debit' => 'COALESCE(SUM(l.debit), 0)',
                'credit' => 'COALESCE(SUM(l.credit), 0)',
            ])
            ->groupBy(['a.id', 'a.code', 'a.name', 'a.account_type'])
            ->orderBy(['a.code' => SORT_ASC, 'a.id' => SORT_ASC])
            ->all();

        $total = 0.0;
        $accounts = [];
        foreach ($rows as $row) {
            $amount = round((float) $row['debit'] - (float) $row['credit'], 2);
            if (abs($amount) < 0.005) {
                continue;
            }
            $total += $amount;
            $accounts[] = [
                'account_id' => (int) $row['account_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'account_type' => $row['account_type'],
                'amount' => $amount,
            ];
        }

        return [round($total, 2), $accounts];
    }

    private function ratios(
        string $to,
        float $revenue,
        float $netProfit,
        float $assets,
        float $liabilities,
        float $equity,
    ): array {
        [$currentAssets] = $this->balances(null, $to, ['asset_current', 'asset_cash', 'asset_receivable', 'asset_prepayments'], false);
        [$currentLiabilities] = $this->balances(null, $to, ['liability_current', 'liability_payable', 'liability_credit_card'], true);
        [$cash] = $this->balances(null, $to, ['asset_cash'], false);
        [$receivables] = $this->balances(null, $to, ['asset_receivable'], false);

        $ratio = static function (float $num, float $den): ?float {
            if (abs($den) < 0.00001) {
                return null;
            }

            return round($num / $den, 2);
        };

        return [
            'current_assets' => round($currentAssets, 2),
            'current_liabilities' => round($currentLiabilities, 2),
            'current_ratio' => $ratio($currentAssets, $currentLiabilities),
            'quick_ratio' => $ratio($cash + $receivables, $currentLiabilities),
            'debt_to_equity' => $ratio($liabilities, $equity),
            'debt_ratio' => $ratio($liabilities, $assets),
            'profit_margin' => $ratio($netProfit, $revenue),
            'roa' => $ratio($netProfit, $assets),
            'roe' => $ratio($netProfit, $equity),
        ];
    }

    private function diagnostics(): array
    {
        $db = Yii::$app->db;

        $unbalanced = (new Query())
            ->from(['m' => 'accounts_account_moves'])
            ->innerJoin('accounts_account_move_lines l', 'l.move_id = m.id')
            ->where(['m.state' => 'posted'])
            ->select([
                'id' => 'm.id',
                'name' => 'm.name',
                'date' => 'm.date',
                'difference' => 'ROUND(SUM(l.debit) - SUM(l.credit), 4)',
            ])
            ->groupBy(['m.id', 'm.name', 'm.date'])
            ->having('ABS(SUM(l.debit) - SUM(l.credit)) > 0.0001')
            ->limit(50)
            ->all();

        $missingAccount = (new Query())
            ->from(['l' => 'accounts_account_move_lines'])
            ->innerJoin('accounts_account_moves m', 'm.id = l.move_id')
            ->leftJoin('accounts_accounts a', 'a.id = l.account_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['or', ['l.account_id' => null], ['a.id' => null]])
            ->count();

        $postedMoves = (int) (new Query())->from('accounts_account_moves')->where(['state' => 'posted'])->count();

        return [
            'unbalanced_moves' => array_map(static fn ($row) => [
                'id' => (int) $row['id'],
                'name' => $row['name'],
                'date' => $row['date'],
                'difference' => (float) $row['difference'],
            ], $unbalanced),
            'missing_account_lines' => (int) $missingAccount,
            'posted_moves' => $postedMoves,
            'ok' => $unbalanced === [] && (int) $missingAccount === 0,
        ];
    }

    private function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new ValidationException(['date' => ['Format tanggal harus YYYY-MM-DD.']]);
        }

        return $value;
    }
}
