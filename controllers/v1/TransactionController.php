<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Expression;
use yii\db\Query;
use yii\web\NotFoundHttpException;
use app\components\ApiController;
use app\components\SalesEntryService;
use app\components\PurchaseEntryService;

/**
 * Daftar Transaksi & detail transaksi (penjualan, pembelian, pengeluaran, transfer).
 *
 * ID transaksi = id jurnal (accounts_account_moves.id), dipakai lintas modul
 * sehingga /transaksi/{id} bisa membuka detail transaksi dari modul mana pun.
 */
class TransactionController extends ApiController
{
    private const TABLES = [
        'penjualan' => 'sales_entries',
        'pembelian' => 'purchases_entries',
        'pengeluaran' => 'expenses_expenses',
        'transfer' => 'account_transfers',
    ];

    protected function verbs(): array
    {
        return [
            'index' => ['GET'],
            'view' => ['GET'],
        ];
    }

    public function actionIndex()
    {
        $tab = strtolower(trim((string) Yii::$app->request->get('tab', 'semua')));
        if (!in_array($tab, ['semua', 'penjualan', 'pembelian', 'pengeluaran', 'transfer', 'jurnal'], true)) {
            $tab = 'semua';
        }
        $q = trim((string) Yii::$app->request->get('q', ''));
        $from = $this->parseDate(Yii::$app->request->get('from', ''));
        $to = $this->parseDate(Yii::$app->request->get('to', ''));
        $page = max(1, (int) Yii::$app->request->get('page', 1));
        $perPage = (int) Yii::$app->request->get('per_page', 20);
        $perPage = $perPage > 0 ? min(100, $perPage) : 20;

        $query = (new Query())
            ->from(['m' => 'accounts_account_moves'])
            ->leftJoin(['s' => 'sales_entries'], 's.move_id = m.id AND s.deleted_at IS NULL')
            ->leftJoin(['p' => 'purchases_entries'], 'p.move_id = m.id AND p.deleted_at IS NULL')
            ->leftJoin(['e' => 'expenses_expenses'], 'e.move_id = m.id AND e.deleted_at IS NULL')
            ->leftJoin(['t' => 'account_transfers'], 't.move_id = m.id AND t.deleted_at IS NULL')
            ->leftJoin(['fa' => 'accounts_accounts'], 'fa.id = t.from_account_id')
            ->leftJoin(['ta' => 'accounts_accounts'], 'ta.id = t.to_account_id')
            ->where(['m.state' => 'posted'])
            ->andWhere(['m.reversed_entry_id' => null]);
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $query->andWhere(['m.deleted_at' => null]);
        }

        if ($tab === 'penjualan') {
            $query->andWhere(['not', ['s.id' => null]]);
        } elseif ($tab === 'pembelian') {
            $query->andWhere(['not', ['p.id' => null]]);
        } elseif ($tab === 'pengeluaran') {
            $query->andWhere(['not', ['e.id' => null]]);
        } elseif ($tab === 'transfer') {
            $query->andWhere(['not', ['t.id' => null]]);
        } elseif ($tab === 'jurnal') {
            $query->andWhere(['s.id' => null, 'p.id' => null, 'e.id' => null, 't.id' => null]);
        }

        if ($from !== null) {
            $query->andWhere(['>=', 'm.date', $from]);
        }
        if ($to !== null) {
            $query->andWhere(['<=', 'm.date', $to]);
        }
        if ($q !== '') {
            $like = '%' . $q . '%';
            $query->andWhere(['or',
                ['like', 'm.name', $like],
                ['like', 'm.reference', $like],
                ['like', 's.name', $like],
                ['like', 's.customer_name', $like],
                ['like', 's.description', $like],
                ['like', 'p.name', $like],
                ['like', 'p.vendor_name', $like],
                ['like', 'p.description', $like],
                ['like', 'e.name', $like],
                ['like', 'e.description', $like],
                ['like', 't.reference', $like],
                ['like', 't.description', $like],
            ]);
        }

        $total = (int) (clone $query)->count('m.id');
        $typeExpr = "CASE
            WHEN s.id IS NOT NULL THEN 'penjualan'
            WHEN p.id IS NOT NULL THEN 'pembelian'
            WHEN e.id IS NOT NULL THEN 'pengeluaran'
            WHEN t.id IS NOT NULL THEN 'transfer'
            ELSE 'jurnal' END";
        $rows = $query
            ->select([
                'id' => 'm.id',
                'move_name' => 'm.name',
                'move_reference' => 'm.reference',
                'date' => 'm.date',
                'move_type' => 'm.move_type',
                'payment_state' => 'm.payment_state',
                'state' => 'm.state',
                'amount_total' => 'm.amount_total',
                'amount_residual' => 'm.amount_residual',
                'type' => new Expression($typeExpr),
                'sale_entry_id' => 's.id',
                'sale_name' => 's.name',
                'sale_customer' => 's.customer_name',
                'sale_description' => 's.description',
                'purchase_entry_id' => 'p.id',
                'purchase_name' => 'p.name',
                'purchase_vendor' => 'p.vendor_name',
                'purchase_description' => 'p.description',
                'expense_id' => 'e.id',
                'expense_reference' => 'e.reference',
                'expense_name' => 'e.name',
                'expense_description' => 'e.description',
                'transfer_id' => 't.id',
                'transfer_reference' => 't.reference',
                'transfer_description' => 't.description',
                'transfer_from' => 'fa.name',
                'transfer_to' => 'ta.name',
            ])
            ->orderBy(['m.date' => SORT_DESC, 'm.id' => SORT_DESC])
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->all();

        $data = [];
        foreach ($rows as $row) {
            $type = (string) $row['type'];
            $entryId = $type === 'penjualan'
                ? (int) $row['sale_entry_id']
                : ($type === 'pembelian'
                    ? (int) $row['purchase_entry_id']
                    : ($type === 'pengeluaran'
                        ? (int) $row['expense_id']
                        : ($type === 'transfer' ? (int) $row['transfer_id'] : null)));
            $displayReference = $row['move_reference'];
            $party = null;
            $description = $row['move_name'];
            if ($type === 'penjualan') {
                $displayReference = $row['sale_name'];
                $party = $row['sale_customer'];
                $description = $row['sale_description'] ?: $row['move_name'];
            } elseif ($type === 'pembelian') {
                $displayReference = $row['purchase_name'];
                $party = $row['purchase_vendor'];
                $description = $row['purchase_description'] ?: $row['move_name'];
            } elseif ($type === 'pengeluaran') {
                $displayReference = $row['expense_reference'] ?: $row['move_reference'];
                $description = $row['expense_description'] ?: $row['expense_name'];
            } elseif ($type === 'transfer') {
                $displayReference = $row['transfer_reference'] ?: $row['move_reference'];
                $party = trim(($row['transfer_from'] ?? '') . ' → ' . ($row['transfer_to'] ?? ''));
                $description = $row['transfer_description'] ?: $row['move_name'];
            }
            $data[] = [
                'id' => (int) $row['id'],
                'type' => $type,
                'reference' => $displayReference,
                'move_name' => $row['move_name'],
                'date' => $row['date'],
                'party' => $party,
                'description' => $description,
                'amount_total' => round((float) $row['amount_total'], 2),
                'amount_residual' => round((float) $row['amount_residual'], 2),
                'payment_state' => $row['payment_state'],
                'move_type' => $row['move_type'],
                'entry_id' => $entryId,
                'editable' => in_array($type, ['penjualan', 'pembelian'], true) && $entryId !== null,
            ];
        }

        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total === 0 ? null : ($page - 1) * $perPage + 1,
                'to' => $total === 0 ? null : min($total, $page * $perPage),
            ],
        ];
    }

    public function actionView($id)
    {
        $moveId = (int) $id;
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            throw new NotFoundHttpException('Transaction not found.');
        }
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

        $data = [
            'id' => $moveId,
            'type' => 'jurnal',
            'move' => $move,
            'journal_lines' => $journalLines,
            'editable' => false,
            'block_reason' => null,
            'sale_entry' => null,
            'purchase_entry' => null,
            'expense' => null,
            'transfer' => null,
        ];

        $sale = (new Query())
            ->from('sales_entries')
            ->where(['move_id' => $moveId, 'deleted_at' => null])
            ->one();
        if ($sale) {
            $sale['partner_name'] = !empty($sale['partner_id'])
                ? (new Query())->from('partners_partners')->where(['id' => (int) $sale['partner_id']])->select('name')->scalar()
                : null;
            $sale['items'] = (new Query())
                ->from('sales_entry_items')
                ->where(['entry_id' => (int) $sale['id']])
                ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
                ->all();
            $block = (new SalesEntryService())->editBlockReason((int) $sale['id']);
            $data['type'] = 'penjualan';
            $data['sale_entry'] = $sale;
            $data['block_reason'] = $block;
            $data['editable'] = $block === null;
            return ['data' => $data];
        }

        $purchase = (new Query())
            ->from('purchases_entries')
            ->where(['move_id' => $moveId, 'deleted_at' => null])
            ->one();
        if ($purchase) {
            $purchase['partner_name'] = !empty($purchase['partner_id'])
                ? (new Query())->from('partners_partners')->where(['id' => (int) $purchase['partner_id']])->select('name')->scalar()
                : null;
            $purchase['items'] = (new Query())
                ->from('purchases_entry_items')
                ->where(['entry_id' => (int) $purchase['id']])
                ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
                ->all();
            $asset = null;
            if (!empty($purchase['asset_id'])) {
                $asset = (new Query())->from('assets_assets')->where(['id' => (int) $purchase['asset_id']])->one();
            }
            $block = (new PurchaseEntryService())->editBlockReason((int) $purchase['id']);
            $data['type'] = 'pembelian';
            $data['purchase_entry'] = $purchase;
            $data['asset'] = $asset;
            $data['block_reason'] = $block;
            $data['editable'] = $block === null;
            return ['data' => $data];
        }

        $expense = (new Query())
            ->from('expenses_expenses')
            ->where(['move_id' => $moveId, 'deleted_at' => null])
            ->one();
        if ($expense) {
            $expense['category_name'] = !empty($expense['category_id'])
                ? (new Query())->from('expenses_categories')->where(['id' => (int) $expense['category_id']])->select('name')->scalar()
                : null;
            $data['type'] = 'pengeluaran';
            $data['expense'] = $expense;
            return ['data' => $data];
        }

        $transfer = (new Query())
            ->from('account_transfers')
            ->where(['move_id' => $moveId, 'deleted_at' => null])
            ->one();
        if ($transfer) {
            $from = (new Query())->from('accounts_accounts')->where(['id' => (int) $transfer['from_account_id']])->select(['code', 'name'])->one();
            $to = (new Query())->from('accounts_accounts')->where(['id' => (int) $transfer['to_account_id']])->select(['code', 'name'])->one();
            $transfer['from_code'] = $from['code'] ?? null;
            $transfer['from_name'] = $from['name'] ?? null;
            $transfer['to_code'] = $to['code'] ?? null;
            $transfer['to_name'] = $to['name'] ?? null;
            $data['type'] = 'transfer';
            $data['transfer'] = $transfer;
            return ['data' => $data];
        }

        return ['data' => $data];
    }

    private function parseDate($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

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
}
