<?php

namespace app\models;

use Yii;
use yii\db\Query;
use app\components\BaseModel;
use app\components\ValidationException;

class Account extends BaseModel
{
    /** 51 akun seed bawaan (Chart of Accounts standar). */
    private const DEFAULT_MAX_ID = 51;

    public static function tableName(): string
    {
        return 'accounts_accounts';
    }

    public function getCurrency()
    {
        return $this->hasOne(Currency::class, ['id' => 'currency_id']);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'creator_id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'account_type', 'name', 'code', 'note', 'deprecated', 'reconcile', 'non_trade',
            'currency_id', 'creator_id', 'created_at', 'updated_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'deprecated' => 'bool',
            'reconcile' => 'bool',
            'non_trade' => 'bool',
            'created_at' => 'iso',
            'updated_at' => 'iso',
        ];
    }

    public static function apiComputed(): array
    {
        return [
            'usage_count' => static fn ($m) => static::usageCount((int) $m->id),
            'is_default' => static fn ($m) => static::isDefaultAccount((int) $m->id),
        ];
    }

    public static function isDefaultAccount(int $id): bool
    {
        return $id >= 1 && $id <= self::DEFAULT_MAX_ID;
    }

    /** Jumlah baris jurnal yang memakai akun ini (untuk kunci edit/hapus). */
    public static function usageCount(int $id): int
    {
        static $counts = null;
        if ($counts === null) {
            $counts = [];
            try {
                $query = (new Query())
                    ->select(['account_id', 'cnt' => 'COUNT(*)'])
                    ->from('accounts_account_move_lines')
                    ->where(['not', ['account_id' => null]])
                    ->groupBy('account_id');
                $schema = Yii::$app->db->getTableSchema('accounts_account_move_lines', true);
                if ($schema !== null && $schema->getColumn('deleted_at') !== null) {
                    $query->andWhere(['deleted_at' => null]);
                }
                foreach ($query->all() as $row) {
                    $counts[(int) $row['account_id']] = (int) $row['cnt'];
                }
            } catch (\Throwable $e) {
                $counts = [];
            }
        }

        return $counts[$id] ?? 0;
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }

        if (!$insert) {
            $used = static::usageCount((int) $this->id);
            $locked = $used > 0 || static::isDefaultAccount((int) $this->id);
            if ($locked && ($this->isAttributeChanged('code') || $this->isAttributeChanged('account_type'))) {
                $reason = $used > 0
                    ? "sudah dipakai di {$used} entri jurnal"
                    : 'akun bawaan sistem';
                throw new ValidationException([], "Kode dan tipe akun tidak bisa diubah karena {$reason}. Nama akun masih bisa diubah.");
            }
        }

        return true;
    }

    public function beforeDelete()
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        $id = (int) $this->id;
        if (static::isDefaultAccount($id)) {
            throw new ValidationException([], 'Akun bawaan sistem tidak bisa dihapus.');
        }
        $used = static::usageCount($id);
        if ($used > 0) {
            throw new ValidationException([], "Akun tidak bisa dihapus karena sudah dipakai di {$used} entri jurnal.");
        }

        return true;
    }

    public static function apiRelations(): array
    {
        return ['currency' => 'currency', 'creator' => 'creator'];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:64'],
            'account_type' => ['required', 'in:asset_receivable,asset_cash,asset_current,asset_non_current,asset_prepayments,asset_fixed,liability_payable,liability_credit_card,liability_current,liability_non_current,equity,equity_unaffected,income,income_other,expense,expense_depreciation,expense_direct_cost,off_balance'],
            'currency_id' => ['integer', 'exists:currencies'],
            'note' => ['string'],
            'deprecated' => ['boolean'],
            'reconcile' => ['boolean'],
            'non_trade' => ['boolean'],
        ];
    }
}
