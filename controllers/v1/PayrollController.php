<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use app\components\ResourceController;
use app\components\ValidationException;
use app\models\EmployeeSalary;
use app\models\Payslip;
use app\models\PayslipLine;
use app\models\SalaryComponent;

class PayrollController extends ResourceController
{
    protected function verbs(): array
    {
        return array_merge(parent::verbs(), [
            'generate' => ['POST'],
            'confirm' => ['POST'],
            'pay' => ['POST'],
            'cancel' => ['POST'],
            'draft' => ['POST'],
            'recompute' => ['POST'],
        ]);
    }

    /**
     * Buat slip gaji untuk satu karyawan pada satu periode, otomatis mengisi
     * komponen aktif dengan nominal dari gaji pokok karyawan.
     *
     * Body: employee_id, period_start, period_end, payment_date (opsional)
     */
    public function actionGenerate()
    {
        $cfg = $this->cfg();
        $this->authorize('create', $cfg);
        $this->resolveExpand($cfg);

        $body = Yii::$app->request->getBodyParams();
        $employeeId = (int) ($body['employee_id'] ?? 0);
        $periodStart = trim((string) ($body['period_start'] ?? ''));
        $periodEnd = trim((string) ($body['period_end'] ?? ''));

        $errors = [];
        if ($employeeId <= 0) {
            $errors['employee_id'][] = 'The employee_id field is required.';
        }
        if ($periodStart === '') {
            $errors['period_start'][] = 'The period_start field is required.';
        }
        if ($periodEnd === '') {
            $errors['period_end'][] = 'The period_end field is required.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $salary = EmployeeSalary::find()
            ->where(['employee_id' => $employeeId, 'is_active' => 1])
            ->orderBy(['effective_date' => SORT_DESC, 'id' => SORT_DESC])
            ->one();

        if ($salary === null) {
            throw new BadRequestHttpException('Karyawan belum punya gaji pokok aktif. Isi data Gaji Karyawan terlebih dahulu.');
        }

        $existing = Payslip::find()
            ->where(['employee_id' => $employeeId, 'period_start' => $periodStart, 'period_end' => $periodEnd])
            ->andWhere(['not', ['state' => Payslip::STATE_CANCELLED]])
            ->exists();
        if ($existing) {
            throw new BadRequestHttpException('Slip gaji untuk karyawan ini pada periode tersebut sudah ada.');
        }

        $components = SalaryComponent::find()
            ->where(['is_active' => 1])
            ->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        $baseSalary = (float) $salary->base_salary;

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $payslip = new Payslip();
            $payslip->employee_id = $employeeId;
            $payslip->company_id = $salary->company_id;
            $payslip->currency_id = $salary->currency_id;
            $payslip->period_start = $periodStart;
            $payslip->period_end = $periodEnd;
            $payslip->payment_date = $body['payment_date'] ?? $periodEnd;
            $payslip->basic_salary = $baseSalary;
            $payslip->notes = $body['notes'] ?? null;
            $payslip->state = Payslip::STATE_DRAFT;
            if (!$payslip->save()) {
                throw new ValidationException($payslip->getErrors());
            }

            $sort = 0;
            foreach ($components as $component) {
                $amount = $component->computeAmount($baseSalary);
                // Komponen tanpa nilai (mis. tunjangan yang belum diisi) tidak
                // perlu masuk slip agar rincian tidak dipenuhi baris nol.
                if (round($amount, 4) == 0.0) {
                    continue;
                }

                $line = new PayslipLine();
                $line->payslip_id = $payslip->id;
                $line->component_id = $component->id;
                $line->name = $component->name;
                $line->type = $component->type;
                $line->amount = $amount;
                $line->account_id = $component->account_id;
                $line->sort = ++$sort;
                if (!$line->save()) {
                    throw new ValidationException($line->getErrors());
                }
            }

            $payslip->refresh();
            $payslip->recomputeTotals();
            $payslip->save(false);

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        Yii::$app->response->setStatusCode(201);

        return [
            'data' => $this->serialize($payslip, $cfg, true),
            'message' => 'Slip gaji berhasil dibuat.',
        ];
    }

    /** Hitung ulang total slip dari baris yang ada. */
    public function actionRecompute($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $this->resolveExpand($cfg);

        /** @var Payslip $payslip */
        $payslip = $this->findModel($cfg, $id);
        $this->assertEditable($payslip, 'hitung ulang');

        $payslip->refresh();
        $payslip->recomputeTotals();
        $payslip->save(false);

        return ['data' => $this->serialize($payslip, $cfg, true), 'message' => 'Total slip dihitung ulang.'];
    }

    public function actionConfirm($id)
    {
        return $this->transition($id, [Payslip::STATE_DRAFT], Payslip::STATE_CONFIRMED, 'Slip gaji dikonfirmasi.', function (Payslip $m) {
            $m->confirmed_at = gmdate('Y-m-d H:i:s');
            $m->confirmed_by = Yii::$app->access?->currentUserId();
        });
    }

    public function actionPay($id)
    {
        return $this->transition($id, [Payslip::STATE_CONFIRMED], Payslip::STATE_PAID, 'Slip gaji ditandai dibayar.', function (Payslip $m) {
            $m->paid_at = gmdate('Y-m-d H:i:s');
        });
    }

    public function actionCancel($id)
    {
        return $this->transition($id, [Payslip::STATE_DRAFT, Payslip::STATE_CONFIRMED], Payslip::STATE_CANCELLED, 'Slip gaji dibatalkan.');
    }

    public function actionDraft($id)
    {
        return $this->transition($id, [Payslip::STATE_CANCELLED], Payslip::STATE_DRAFT, 'Slip gaji dikembalikan ke draft.', function (Payslip $m) {
            $m->confirmed_at = null;
            $m->confirmed_by = null;
            $m->paid_at = null;
        });
    }

    private function assertEditable(Payslip $payslip, string $action): void
    {
        if ((string) $payslip->state !== Payslip::STATE_DRAFT) {
            throw new BadRequestHttpException("Slip gaji berstatus '{$payslip->state}' tidak bisa di{$action}.");
        }
    }

    private function transition(int|string $id, array $from, string $to, string $message, ?callable $beforeSave = null): array
    {
        $cfg = $this->cfg();
        $this->resolveExpand($cfg);
        $this->authorize('update', $cfg);

        /** @var Payslip $model */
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
