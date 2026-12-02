<?php

namespace app\controllers\v1;

use Yii;
use yii\web\BadRequestHttpException;
use app\components\ResourceController;
use app\components\ValidationException;
use app\models\Expense;

class ExpenseController extends ResourceController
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
        return $this->transition($id, [Expense::STATE_DRAFT, Expense::STATE_REJECTED], Expense::STATE_SUBMITTED, 'Pengeluaran diajukan.');
    }

    public function actionApprove($id)
    {
        return $this->transition($id, [Expense::STATE_SUBMITTED], Expense::STATE_APPROVED, 'Pengeluaran disetujui.', function (Expense $m) {
            $m->approved_at = gmdate('Y-m-d H:i:s');
            $m->approved_by = Yii::$app->access?->currentUserId();
        });
    }

    public function actionReject($id)
    {
        return $this->transition($id, [Expense::STATE_SUBMITTED, Expense::STATE_APPROVED], Expense::STATE_REJECTED, 'Pengeluaran ditolak.', function (Expense $m) {
            $m->approved_at = null;
            $m->approved_by = null;
        });
    }

    public function actionPay($id)
    {
        return $this->transition($id, [Expense::STATE_APPROVED], Expense::STATE_PAID, 'Pengeluaran ditandai dibayar.', function (Expense $m) {
            $m->paid_at = gmdate('Y-m-d H:i:s');
        });
    }

    public function actionCancel($id)
    {
        return $this->transition($id, [Expense::STATE_DRAFT, Expense::STATE_SUBMITTED, Expense::STATE_APPROVED, Expense::STATE_REJECTED], Expense::STATE_CANCELLED, 'Pengeluaran dibatalkan.');
    }

    public function actionDraft($id)
    {
        return $this->transition($id, [Expense::STATE_CANCELLED, Expense::STATE_REJECTED], Expense::STATE_DRAFT, 'Pengeluaran dikembalikan ke draft.', function (Expense $m) {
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

        /** @var Expense $model */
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
