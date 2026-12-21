<?php

namespace app\controllers\v1;

use Yii;
use app\components\AccountPoster;
use app\components\PaymentRegistrar;
use app\components\ResourceController;
use app\components\ValidationException;

/**
 * Posting jurnal untuk dokumen Accounts (invoice/bill/credit note/refund).
 *
 * Sumber memakai `Account` facade (computeAccountMove + post/cancel). Yang diport di sini:
 * `post` (draft → posted, resolusi akun, debit/credit balance) dan `reset-to-draft`.
 * Rekonsiliasi pembayaran & lock date belum diport.
 */
class AccountMoveController extends ResourceController
{
    protected function verbs(): array
    {
        return array_merge(parent::verbs(), [
            'post' => ['POST'],
            'reset-to-draft' => ['POST'],
            'register-payment' => ['POST'],
            'reverse' => ['POST'],
            'write-off' => ['POST'],
        ]);
    }

    /** Balik jurnal posted menjadi entri baru (debit/kredit tertukar). */
    public function actionReverse($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $move = $this->findModel($cfg, $id);

        $body = Yii::$app->request->getBodyParams();
        $body = is_array($body) ? $body : [];

        $result = (new AccountPoster())->reverse((int) $move->id, [
            'date' => $body['date'] ?? null,
        ]);

        return [
            'data' => $this->serialize($this->findModel($cfg, $id), $cfg, true),
            'reversal' => $result,
            'message' => 'Reversal entry created.',
        ];
    }

    /** Hapuskan sisa piutang (invoice) atau utang (bill) lewat entri write-off. */
    public function actionWriteOff($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $move = $this->findModel($cfg, $id);

        $body = Yii::$app->request->getBodyParams();
        $body = is_array($body) ? $body : [];
        $direction = (string) ($body['direction'] ?? $this->defaultDirection($cfg));

        $result = (new PaymentRegistrar())->writeOff($direction, (int) $move->id, [
            'date' => $body['date'] ?? null,
            'account_id' => isset($body['account_id']) && $body['account_id'] !== '' ? (int) $body['account_id'] : null,
        ]);

        return [
            'data' => $this->serialize($this->findModel($cfg, $id), $cfg, true),
            'writeoff' => $result,
            'message' => 'Outstanding balance written off.',
        ];
    }

    /**
     * Catat pembayaran untuk invoice penjualan (inbound) atau tagihan vendor
     * (outbound): membuat jurnal kas/bank ↔ piutang/utang, merekonsiliasi,
     * lalu memperbarui `payment_state` dokumen dan `payment_status` order.
     */
    public function actionRegisterPayment($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $move = $this->findModel($cfg, $id);

        $body = Yii::$app->request->getBodyParams();
        $body = is_array($body) ? $body : [];

        $direction = (string) ($body['direction'] ?? $this->defaultDirection($cfg));
        $amount = $body['amount'] ?? null;
        if ($amount === null || $amount === '' || !is_numeric($amount)) {
            throw new ValidationException(['amount' => ['The amount field is required and must be a number.']]);
        }

        $result = (new PaymentRegistrar())->register($direction, (int) $move->id, (float) $amount, [
            'date' => $body['date'] ?? null,
            'reference' => $body['reference'] ?? null,
            'memo' => $body['memo'] ?? null,
            'account_id' => isset($body['account_id']) && $body['account_id'] !== '' ? (int) $body['account_id'] : null,
        ]);

        return [
            'data' => $this->serialize($this->findModel($cfg, $id), $cfg, true),
            'payment' => $result,
            'message' => 'Payment registered successfully.',
        ];
    }

    /** Arah pembayaran default menurut jenis dokumen resource. */
    private function defaultDirection(array $cfg): string
    {
        return ($cfg['baseWhere']['move_type'] ?? '') === 'in_invoice' ? 'outbound' : 'inbound';
    }

    public function actionPost($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $move = $this->findModel($cfg, $id);

        $result = (new AccountPoster())->post((int) $move->id);

        return [
            'data' => $this->serialize($this->fresh($cfg, $id), $cfg, true),
            'posting' => $result,
            'message' => ($cfg['label'] ?? 'Entry') . ' posted successfully.',
        ];
    }

    public function actionResetToDraft($id)
    {
        $cfg = $this->cfg();
        $this->authorize('update', $cfg);
        $move = $this->findModel($cfg, $id);

        $result = (new AccountPoster())->resetToDraft((int) $move->id);

        return [
            'data' => $this->serialize($this->fresh($cfg, $id), $cfg, true),
            'posting' => $result,
            'message' => ($cfg['label'] ?? 'Entry') . ' reset to draft successfully.',
        ];
    }

    private function fresh(array $cfg, $id)
    {
        return $this->findModel($cfg, $id);
    }
}
