<?php

namespace app\controllers\v1;

use Yii;
use app\components\CashTransferService;
use app\components\ResourceController;

/**
 * API Transfer Rekening (pindah dana antar akun kas/bank).
 */
class AccountTransferController extends ResourceController
{
    public function actionCreate()
    {
        $cfg = $this->cfg();
        $this->authorize('create', $cfg);

        $body = Yii::$app->request->getBodyParams();
        if (!is_array($body)) {
            $body = [];
        }

        $result = (new CashTransferService())->create($body);
        $model = $this->findModel($cfg, $result['id']);
        Yii::$app->response->setStatusCode(201);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'entry' => $result,
            'message' => 'Transfer rekening berhasil disimpan.',
        ];
    }
}
