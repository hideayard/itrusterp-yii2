<?php

namespace app\components;

use yii\db\Query;

/**
 * Cek apakah jurnal transaksi masih boleh diedit (belum dibayar/direkonsiliasi/dibalik).
 */
class MoveEditGuard
{
    public static function reason(int $moveId, float $openAmount): ?string
    {
        if ($moveId <= 0) {
            return null;
        }
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            return 'Jurnal transaksi tidak ditemukan.';
        }
        if ((string) $move['state'] !== 'posted') {
            return 'Jurnal transaksi tidak berstatus posted.';
        }
        $reversed = (new Query())
            ->from('accounts_account_moves')
            ->where(['reversed_entry_id' => $moveId])
            ->andWhere(['!=', 'state', 'cancel'])
            ->exists();
        if ($reversed) {
            return 'Transaksi sudah dibalik (reversal) dan tidak bisa diedit.';
        }
        if ((new Query())->from('accounts_accounts_move_payment')->where(['invoice_id' => $moveId])->exists()) {
            return 'Transaksi sudah memiliki pembayaran — tidak bisa diedit.';
        }
        $lineIds = (new Query())->from('accounts_account_move_lines')->where(['move_id' => $moveId])->column();
        if ($lineIds !== []) {
            $reconciled = (new Query())
                ->from('accounts_partial_reconciles')
                ->where(['or', ['debit_move_id' => $lineIds], ['credit_move_id' => $lineIds]])
                ->exists();
            if ($reconciled) {
                return 'Transaksi sudah direkonsiliasi/pembayaran — tidak bisa diedit.';
            }
        }
        if ($openAmount > 0.0001) {
            $residual = round((float) ($move['amount_residual'] ?? 0), 4);
            if ($residual < round($openAmount, 4) - 0.0001) {
                return 'Transaksi sudah dibayar sebagian/lunas — tidak bisa diedit.';
            }
        }

        return null;
    }
}
