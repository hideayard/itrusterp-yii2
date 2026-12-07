<?php

namespace app\controllers\v1;

use Yii;
use app\components\ApiController;
use app\components\FundService;
use app\components\ValidationException;

/**
 * Modul Dana — ringkasan saldo, pemasukan, dan pemakaian.
 *
 * Aturan:
 *  - Pemasukan mengisi dana kas lebih dulu (sampai target), sisanya accounting.
 *  - Pemakaian memakai dana accounting lebih dulu; bila kurang, sisa diajukan
 *    sebagai permintaan dana kas (butuh approval lewat FundRequestController).
 */
class FundController extends ApiController
{
    protected function verbs(): array
    {
        return [
            'summary' => ['GET'],
            'income' => ['POST'],
            'spend' => ['POST'],
        ];
    }

    public function actionSummary()
    {
        return ['data' => (new FundService())->summary()];
    }

    public function actionIncome()
    {
        $this->authorizeWrite();
        $body = $this->jsonBody();
        $amount = $this->amount($body);
        $result = (new FundService())->income($amount, [
            'date' => $this->date($body),
            'description' => trim((string) ($body['description'] ?? '')) ?: 'Pemasukan',
            'source_type' => $body['source_type'] ?? null,
            'source_id' => $body['source_id'] ?? null,
        ]);

        Yii::$app->response->setStatusCode(201);

        return ['data' => $result, 'message' => 'Pemasukan dicatat.'];
    }

    public function actionSpend()
    {
        $this->authorizeWrite();
        $body = $this->jsonBody();
        $amount = $this->amount($body);
        $result = (new FundService())->spend($amount, [
            'date' => $this->date($body),
            'description' => trim((string) ($body['description'] ?? '')) ?: 'Pemakaian dana',
            'title' => $body['title'] ?? null,
            'reason' => $body['reason'] ?? null,
            'source_type' => $body['source_type'] ?? null,
            'source_id' => $body['source_id'] ?? null,
        ]);

        return [
            'data' => $result,
            'message' => $result['requested_kas'] > 0
                ? 'Sebagian dana diajukan ke dana kas dan menunggu persetujuan.'
                : 'Pemakaian dana accounting dicatat.',
        ];
    }

    /** Pemasukan/pemakaian dana mengubah saldo → butuh izin tulis modul dana. */
    private function authorizeWrite(): void
    {
        if (!Yii::$app->access->can('update_fund_account')) {
            throw new \yii\web\ForbiddenHttpException('This action is unauthorized.');
        }
    }

    private function amount(array $body): float
    {
        $value = $body['amount'] ?? null;
        if ($value === null || $value === '' || !is_numeric($value)) {
            throw new ValidationException(['amount' => ['Jumlah wajib diisi dan berupa angka.']]);
        }
        $amount = (float) $value;
        if ($amount <= 0) {
            throw new ValidationException(['amount' => ['Jumlah harus lebih dari nol.']]);
        }

        return $amount;
    }

    private function date(array $body): string
    {
        $value = trim((string) ($body['date'] ?? ''));
        if ($value === '') {
            return gmdate('Y-m-d');
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            throw new ValidationException(['date' => ['Tanggal harus berformat YYYY-MM-DD.']]);
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private function jsonBody(): array
    {
        $raw = Yii::$app->request->getRawBody();
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : (array) Yii::$app->request->post();
    }
}
