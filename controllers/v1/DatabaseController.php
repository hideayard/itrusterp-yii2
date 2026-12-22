<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;

/**
 * Master data Database: daftar Customer / Vendor beserta ringkasan transaksi.
 *
 * GET database/customers  ?q=&sort=abjad|omzet|laba|piutang|jatuh_tempo&from=&to=
 * GET database/vendors    ?q=&sort=abjad|belanja|hutang|jatuh_tempo&from=&to=
 */
class DatabaseController extends ApiController
{
    protected function verbs(): array
    {
        return [
            'customers' => ['GET'],
            'vendors' => ['GET'],
        ];
    }

    public function actionCustomers()
    {
        return ['data' => $this->partyList('customer')];
    }

    public function actionVendors()
    {
        return ['data' => $this->partyList('vendor')];
    }

    private function partyList(string $kind): array
    {
        $req = Yii::$app->request;
        $q = trim((string) $req->get('q', ''));
        $sort = (string) $req->get('sort', 'abjad');
        [$from, $to] = $this->resolveRange();

        $isCustomer = $kind === 'customer';
        $rankCol = $isCustomer ? 'customer_rank' : 'supplier_rank';
        $moveType = $isCustomer ? 'out_invoice' : 'in_invoice';

        $query = (new Query())
            ->from(['p' => 'partners_partners'])
            ->where(['p.deleted_at' => null])
            ->andWhere(['>', 'p.' . $rankCol, 0])
            ->select([
                'id' => 'p.id', 'name' => 'p.name', 'email' => 'p.email',
                'phone' => 'p.phone', 'mobile' => 'p.mobile',
                'contact_text' => 'p.contact_text',
                'tax_id' => 'p.tax_id', 'nitku' => 'p.nitku',
                'street1' => 'p.street1', 'comment' => 'p.comment',
            ]);

        if ($q !== '') {
            $query->andWhere(['or',
                ['like', 'p.name', $q],
                ['like', 'p.email', $q],
                ['like', 'p.phone', $q],
                ['like', 'p.mobile', $q],
                ['like', 'p.tax_id', $q],
            ]);
        }

        $rows = [];
        foreach ($query->all() as $row) {
            $id = (int) $row['id'];
            $rows[$id] = $row + [
                'omzet' => 0.0,
                'keuntungan' => 0.0,
                'piutang' => 0.0,
                'due_date' => null,
            ];
        }

        if ($rows) {
            $periodQuery = (new Query())
                ->from('accounts_account_moves')
                ->where([
                    'move_type' => $moveType,
                    'state' => 'posted',
                    'deleted_at' => null,
                ])
                ->andWhere(['not', ['partner_id' => null]])
                ->select(['partner_id', 'total' => 'COALESCE(SUM(amount_total), 0)'])
                ->groupBy('partner_id');
            $this->applyDateRange($periodQuery, 'date', $from, $to);

            foreach ($periodQuery->all() as $agg) {
                $id = (int) $agg['partner_id'];
                if (isset($rows[$id])) {
                    $rows[$id]['omzet'] = round((float) $agg['total'], 2);
                }
            }

            $outstandingQuery = (new Query())
                ->from('accounts_account_moves')
                ->where([
                    'move_type' => $moveType,
                    'state' => 'posted',
                    'deleted_at' => null,
                ])
                ->andWhere(['not', ['partner_id' => null]])
                ->andWhere(['>', 'amount_residual', 0])
                ->select([
                    'partner_id',
                    'residual' => 'COALESCE(SUM(amount_residual), 0)',
                    'due' => 'MIN(invoice_date_due)',
                ])
                ->groupBy('partner_id');

            foreach ($outstandingQuery->all() as $agg) {
                $id = (int) $agg['partner_id'];
                if (isset($rows[$id])) {
                    $rows[$id]['piutang'] = round((float) $agg['residual'], 2);
                    $rows[$id]['due_date'] = $agg['due'] ?: null;
                }
            }

            if ($isCustomer) {
                $profitQuery = (new Query())
                    ->from('sales_entries')
                    ->where(['deleted_at' => null])
                    ->andWhere(['not', ['partner_id' => null]])
                    ->select(['partner_id', 'profit' => 'COALESCE(SUM(gross_profit), 0)'])
                    ->groupBy('partner_id');
                $this->applyDateRange($profitQuery, 'date', $from, $to);

                foreach ($profitQuery->all() as $agg) {
                    $id = (int) $agg['partner_id'];
                    if (isset($rows[$id])) {
                        $rows[$id]['keuntungan'] = round((float) $agg['profit'], 2);
                    }
                }
            }
        }

        $rows = array_values($rows);
        usort($rows, function ($a, $b) use ($sort) {
            switch ($sort) {
                case 'omzet':
                case 'belanja':
                    return $b['omzet'] <=> $a['omzet'] ?: strcasecmp($a['name'], $b['name']);
                case 'laba':
                case 'keuntungan':
                    return $b['keuntungan'] <=> $a['keuntungan'] ?: strcasecmp($a['name'], $b['name']);
                case 'piutang':
                case 'hutang':
                    return $b['piutang'] <=> $a['piutang'] ?: strcasecmp($a['name'], $b['name']);
                case 'jatuh_tempo':
                    $da = $a['due_date'] ?: '9999-12-31';
                    $db = $b['due_date'] ?: '9999-12-31';
                    return strcmp($da, $db) ?: strcasecmp($a['name'], $b['name']);
                default:
                    return strcasecmp($a['name'], $b['name']);
            }
        });

        return $rows;
    }

    private function resolveRange(): array
    {
        $req = Yii::$app->request;
        $ok = static function ($d): bool {
            return is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        };
        $from = $req->get('from');
        $to = $req->get('to');

        return [$ok($from) ? $from : null, $ok($to) ? $to : null];
    }

    private function applyDateRange(Query $query, string $column, ?string $from, ?string $to): void
    {
        if ($from !== null && $to !== null) {
            $query->andWhere(['between', $column, $from, $to]);
        } elseif ($from !== null) {
            $query->andWhere(['>=', $column, $from]);
        } elseif ($to !== null) {
            $query->andWhere(['<=', $column, $to]);
        }
    }
}
