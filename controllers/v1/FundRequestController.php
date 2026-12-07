<?php

namespace app\controllers\v1;

use Yii;
use yii\web\BadRequestHttpException;
use app\components\ResourceController;
use app\components\ValidationException;
use app\components\FundService;
use app\models\FundRequest;

/**
 * Permintaan dana kas dengan alur approval.
 *
 * Transisi: draft → submitted → approved → paid
 *           (rejected dari submitted/approved, cancelled dari status mana pun).
 * Saat `paid`, FundService mengurangi saldo dana kas dan mencatat mutasi.
 */
class FundRequestController extends ResourceController
{
    protected function verbs(): array
    {
        return array_merge(parent::verbs(), [
            'submit' => ['POST'],
            'approve' => ['POST'],
            'reject' => ['POST'],
            'pay' => ['POST'],
            'cancel' => ['POST'],
            'draft' => ['POST'],
        ]);
    }

    public function actionSubmit($id)
    {
        return $this->transition($id, [FundRequest::STATE_DRAFT, FundRequest::STATE_REJECTED], FundRequest::STATE_SUBMITTED, 'Permintaan dana diajukan.');
    }

    public function actionApprove($id)
    {
        return $this->transition($id, [FundRequest::STATE_SUBMITTED], FundRequest::STATE_APPROVED, 'Permintaan dana disetujui.', function (FundRequest $m) {
            $m->approved_at = gmdate('Y-m-d H:i:s');
            $m->approved_by = Yii::$app->access?->currentUserId();
        });
    }

    public function actionReject($id)
    {
        return $this->transition($id, [FundRequest::STATE_SUBMITTED, FundRequest::STATE_APPROVED], FundRequest::STATE_REJECTED, 'Permintaan dana ditolak.', function (FundRequest $m) {
            $m->approved_at = null;
            $m->approved_by = null;
        });
    }

    public function actionPay($id)
    {
        $cfg = $this->cfg();
        $this->resolveExpand($cfg);
        $this->authorize('update', $cfg);

        /** @var FundRequest $model */
        $model = $this->findModel($cfg, $id);
        if ((string) $model->state !== FundRequest::STATE_APPROVED) {
            throw new BadRequestHttpException("Transisi tidak valid dari status '{$model->state}'.");
        }

        (new FundService())->payRequest($model);

        return [
            'data' => $this->serialize($model, $cfg, true),
            'message' => 'Dana kas dicairkan.',
        ];
    }

    public function actionCancel($id)
    {
        return $this->transition($id, [
            FundRequest::STATE_DRAFT,
            FundRequest::STATE_SUBMITTED,
            FundRequest::STATE_APPROVED,
            FundRequest::STATE_REJECTED,
        ], FundRequest::STATE_CANCELLED, 'Permintaan dana dibatalkan.');
    }

    public function actionDraft($id)
    {
        return $this->transition($id, [FundRequest::STATE_CANCELLED, FundRequest::STATE_REJECTED], FundRequest::STATE_DRAFT, 'Permintaan dana dikembalikan ke draft.', function (FundRequest $m) {
            $m->approved_at = null;
            $m->approved_by = null;
            $m->paid_at = null;
        });
    }

    private function transition(int|string $id, array $from, string $to, string $message, ?callable $beforeSave = null): array
    {
        $cfg = $this->cfg();
        $this->resolveExpand($cfg);
        $this->authorize('update', $cfg);

        /** @var FundRequest $model */
        $model = $this->findModel($cfg, $id);
        $current = (string) $model->state;
        if (!in_array($current, $from, true)) {
            throw new BadRequestHttpException("Transisi tidak valid dari status '{$current}'.");
        }

        $model->state = $to;
        if ($beforeSave) {
            $beforeSave($model);
        }
        if (!$model->save()) {
            throw new ValidationException($model->getErrors());
        }

        return [
            'data' => $this->serialize($model, $cfg, true),
            'message' => $message,
        ];
    }
}
