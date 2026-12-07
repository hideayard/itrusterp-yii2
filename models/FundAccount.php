<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

/**
 * Kantong dana perusahaan. Ada dua baris tetap:
 *   - `accounting` : dana utama, dipakai lebih dulu untuk pengeluaran.
 *   - `kas`        : dana cadangan yang wajib dipenuhi lebih dulu dari pemasukan.
 *
 * `target_balance` pada dana kas = jumlah minimal yang harus terisi sebelum
 * sisa pemasukan boleh masuk ke dana accounting.
 */
class FundAccount extends BaseModel
{
    public const CODE_ACCOUNTING = 'accounting';
    public const CODE_KAS = 'kas';

    public static function tableName(): string
    {
        return 'funds_accounts';
    }

    public static function isCompanyScoped(): bool
    {
        return true;
    }

    public static function autoAssignCompany(): bool
    {
        return true;
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        if ($insert && !$this->creator_id) {
            $this->creator_id = Yii::$app->access?->currentUserId();
        }
        $this->balance ??= 0;
        $this->target_balance ??= 0;
        if ($this->is_active === null || $this->is_active === '') {
            $this->is_active = 1;
        }

        return true;
    }

    public function getAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'account_id']);
    }

    public function getCompany()
    {
        return $this->hasOne(Company::class, ['id' => 'company_id']);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'creator_id']);
    }

    public function getTransactions()
    {
        return $this->hasMany(FundTransaction::class, ['fund_account_id' => 'id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'code', 'name', 'balance', 'target_balance', 'account_id',
            'company_id', 'creator_id', 'is_active', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'balance' => 'float',
            'target_balance' => 'float',
            'is_active' => 'bool',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    /** Kekurangan dana kas terhadap target (0 bila sudah terpenuhi). */
    public static function apiComputed(): array
    {
        return [
            'deficit' => fn ($m) => max(0, (float) $m->target_balance - (float) $m->balance),
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'account' => 'account',
            'company' => 'company',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'code' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:255'],
            'balance' => ['number'],
            'target_balance' => ['number', 'min_num:0'],
            'account_id' => ['integer', 'exists:accounts_accounts'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'is_active' => ['boolean'],
        ];
    }
}
