<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

class SalaryComponent extends BaseModel
{
    public const TYPE_EARNING = 'earning';
    public const TYPE_DEDUCTION = 'deduction';

    public static function tableName(): string
    {
        return 'payroll_salary_components';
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

    public static function apiFields(): array
    {
        return [
            'id', 'name', 'code', 'type', 'computation', 'amount', 'percent', 'taxable',
            'account_id', 'company_id', 'creator_id', 'is_active', 'sort',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'percent' => 'float',
            'taxable' => 'bool',
            'is_active' => 'bool',
            'sort' => 'int',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return ['account' => 'account', 'company' => 'company', 'creator' => 'creator'];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['string', 'max:64'],
            'type' => ['required', 'in:earning,deduction'],
            'computation' => ['required', 'in:fixed,percent'],
            'amount' => ['number', 'min_num:0'],
            'percent' => ['number', 'min_num:0'],
            'taxable' => ['boolean'],
            'account_id' => ['integer', 'exists:accounts_accounts'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'is_active' => ['boolean'],
            'sort' => ['integer'],
        ];
    }

    public function isPercent(): bool
    {
        return $this->computation === 'percent';
    }

    /**
     * Hitung nominal komponen untuk gaji pokok tertentu.
     */
    public function computeAmount(float $baseSalary): float
    {
        if ($this->isPercent()) {
            return round($baseSalary * ((float) $this->percent / 100), 4);
        }

        return (float) $this->amount;
    }
}
