<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ResourceController;
use app\components\SalesEntryService;

/**
 * API Penjualan langsung (Input Penjualan).
 */
class SalesEntryController extends ResourceController
{
    public function actionCreate()
    {
        $cfg = $this->cfg();
        $this->authorize('create', $cfg);

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $result = (new SalesEntryService())->create($body);
        $model = $this->findModel($cfg, $result['id']);

        Yii::$app->response->setStatusCode(201);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Penjualan berhasil disimpan.',
        ];
    }

    public function actionUpdate($id)
    {
        $cfg = $this->cfg();
        $this->resolveParentIfNested($cfg);
        $this->authorize('update', $cfg);

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $result = (new SalesEntryService())->update((int) $id, $body);
        $model = $this->findModel($cfg, $result['id']);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Penjualan berhasil diperbarui.',
        ];
    }

    public function actionView($id)
    {
        $cfg = $this->cfg();
        $this->resolveParentIfNested($cfg);
        $this->authorize('view', $cfg);
        $this->resolveExpand($cfg);
        $entry = $this->findModel($cfg, $id);

        $journalLines = [];
        $move = null;
        if ($entry->move_id !== null) {
            $move = (new Query())->from('accounts_account_moves')->where(['id' => (int) $entry->move_id])->one();
            $journalLines = (new Query())
                ->from(['l' => 'accounts_account_move_lines'])
                ->leftJoin('accounts_accounts a', 'a.id = l.account_id')
                ->where(['l.move_id' => (int) $entry->move_id])
                ->select([
                    'l.id', 'l.account_id', 'account_code' => 'a.code', 'account_name' => 'a.name',
                    'l.name', 'l.debit', 'l.credit', 'l.display_type',
                ])
                ->orderBy(['l.id' => SORT_ASC])
                ->all();
        }

        $directExpenses = [];
        $directExpensesTotal = 0.0;
        $linked = (new Query())
            ->from('expenses_expenses')
            ->where(['sale_entry_id' => (int) $entry->id, 'deleted_at' => null])
            ->andWhere(['!=', 'state', 'cancelled'])
            ->select(['id', 'reference', 'name', 'date', 'amount', 'ppn_amount', 'state'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($linked as $row) {
            $directExpenses[] = $row;
            $directExpensesTotal += (float) $row['amount'] - (float) ($row['ppn_amount'] ?? 0);
        }

        return [
            'data' => $this->serialize($entry, $cfg),
            'journal_lines' => $journalLines,
            'move' => $move,
            'direct_expenses' => $directExpenses,
            'direct_expenses_total' => round($directExpensesTotal, 4),
        ];
    }
}
