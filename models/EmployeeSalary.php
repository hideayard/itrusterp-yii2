<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

class EmployeeSalary extends BaseModel
{
    public static function tableName(): string
    {
        return 'payroll_employee_salaries';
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
        $this->payment_frequency ??= 'monthly';
        $this->effective_date ??= gmdate('Y-m-d');

        return true;
    }

    public function getEmployee()
    {
        return $this->hasOne(Employee::class, ['id' => 'employee_id']);
    }

    public function getCompany()
    {
        return $this->hasOne(Company::class, ['id' => 'company_id']);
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
            'id', 'employee_id', 'company_id', 'currency_id', 'base_salary',
            'payment_frequency', 'effective_date', 'is_active', 'notes',
            'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'base_salary' => 'float',
            'is_active' => 'bool',
            'effective_date' => 'iso',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'employee' => 'employee',
            'company' => 'company',
            'currency' => 'currency',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees_employees'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'currency_id' => ['integer', 'exists:currencies'],
            'base_salary' => ['required', 'number', 'min_num:0'],
            'payment_frequency' => ['in:monthly,biweekly,weekly'],
            'effective_date' => ['date'],
            'is_active' => ['boolean'],
            'notes' => ['string'],
        ];
    }
}
