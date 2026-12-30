<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\PurchaseEntryService;
use app\components\ResourceController;

/**
 * API modul Pembelian langsung (Input Pembelian).
 */
class PurchaseEntryController extends ResourceController
{
    public function actionCreate()
    {
        $cfg = $this->cfg();
        $this->authorize('create', $cfg);

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $result = (new PurchaseEntryService())->create($body);
        $model = $this->findModel($cfg, $result['id']);

        Yii::$app->response->setStatusCode(201);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Pembelian berhasil disimpan.',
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

        $result = (new PurchaseEntryService())->update((int) $id, $body);
        $model = $this->findModel($cfg, $result['id']);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Pembelian berhasil diperbarui.',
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

        $asset = null;
        if ($entry->asset_id !== null) {
            $asset = (new Query())
                ->from('assets_assets')
                ->where(['id' => (int) $entry->asset_id])
                ->select(['id', 'name', 'code', 'acquisition_cost', 'accumulated_depreciation'])
                ->one();
        }

        return [
            'data' => $this->serialize($entry, $cfg),
            'journal_lines' => $journalLines,
            'move' => $move,
            'asset' => $asset,
        ];
    }
}
