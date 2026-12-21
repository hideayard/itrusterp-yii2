<?php

namespace app\controllers\v1;

use Yii;
use app\components\AssetDepreciationService;
use app\components\ResourceController;

/**
 * Aset perusahaan + aksi penyusutan bulanan.
 */
class AssetController extends ResourceController
{
    protected function verbs(): array
    {
        return array_merge(parent::verbs(), [
            'depreciate' => ['POST'],
        ]);
    }

    /**
     * Hitung penyusutan semua aset aktif untuk satu periode (YYYY-MM).
     * Body opsional: { "period": "2026-12" } — default bulan berjalan.
     */
    public function actionDepreciate()
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);

        $body = Yii::$app->request->getBodyParams();
        $body = is_array($body) ? $body : [];
        $period = trim((string) ($body['period'] ?? ''));
        if ($period === '') {
            $period = date('Y-m');
        }

        $result = (new AssetDepreciationService())->run($period);

        $message = $result['count'] > 0
            ? 'Penyusutan ' . $result['period'] . ' dihitung untuk ' . $result['count'] . ' aset.'
            : 'Tidak ada aset yang perlu disusutkan pada ' . $result['period'] . '.';

        return [
            'data' => $result,
            'message' => $message,
        ];
    }
}
