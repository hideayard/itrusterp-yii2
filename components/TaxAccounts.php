<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Akun COA pajak (mengikuti COA referensi finansial). Bila belum ada di
 * Bagan Akun, akun dibuat otomatis memakai kode 6 digit gaya ERP.
 */
class TaxAccounts
{
    public static function outputVat(): int
    {
        return self::ensure('251000', 'PPN Keluaran', 'liability_current', ['%ppn keluaran%', '%hutang ppn%', '%vat output%']);
    }

    public static function inputVat(): int
    {
        return self::ensure('132000', 'PPN Masukan', 'asset_current', ['%ppn masukan%', '%vat input%']);
    }

    public static function prepaidPph22(): int
    {
        return self::ensure('133000', 'PPh 22 Dibayar Dimuka', 'asset_current', ['%pph 22%', '%pph22%']);
    }

    public static function prepaidPph23(): int
    {
        return self::ensure('131000', 'PPh 23 Dibayar Dimuka', 'asset_current', ['%pph 23%', '%pph23%']);
    }

    public static function payablePph23(): int
    {
        return self::ensure('252100', 'Hutang PPh 23', 'liability_current', ['%hutang pph 23%', '%pph 23 payable%']);
    }

    private static function ensure(string $code, string $name, string $type, array $namePatterns): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['code' => $code])->select('id')->scalar();
        if ($id !== false && $id !== null) {
            return (int) $id;
        }
        foreach ($namePatterns as $pattern) {
            $id = (new Query())
                ->from('accounts_accounts')
                ->where(['account_type' => $type])
                ->andWhere(['like', 'name', $pattern])
                ->select('id')
                ->orderBy(['id' => SORT_ASC])
                ->scalar();
            if ($id !== false && $id !== null) {
                return (int) $id;
            }
        }

        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $db->createCommand()->insert('accounts_accounts', [
            'name' => $name,
            'code' => $code,
            'account_type' => $type,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $db->getLastInsertID();
    }
}
