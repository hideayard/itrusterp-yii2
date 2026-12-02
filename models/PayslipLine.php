<?php

namespace app\models;

use app\components\BaseModel;

class PayslipLine extends BaseModel
{
    public static function tableName(): string
    {
        return 'payroll_payslip_lines';
    }

    public function getPayslip()
    {
        return $this->hasOne(Payslip::class, ['id' => 'payslip_id']);
    }

    public function getComponent()
    {
        return $this->hasOne(SalaryComponent::class, ['id' => 'component_id'])->withTrashed();
    }

    public function getAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'account_id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'payslip_id', 'component_id', 'name', 'type', 'amount',
            'account_id', 'sort', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'sort' => 'int',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return ['payslip' => 'payslip', 'component' => 'component', 'account' => 'account'];
    }

    public static function apiRules(): array
    {
        return [
            'payslip_id' => ['required', 'integer', 'exists:payroll_payslips'],
            'component_id' => ['integer', 'exists:payroll_salary_components'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:earning,deduction'],
            'amount' => ['required', 'number'],
            'account_id' => ['integer', 'exists:accounts_accounts'],
            'sort' => ['integer'],
        ];
    }
}
