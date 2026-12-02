<?php

namespace app\models;

use Yii;
use app\components\BaseModel;
use app\components\SequenceService;

class Payslip extends BaseModel
{
    public const STATE_DRAFT = 'draft';
    public const STATE_CONFIRMED = 'confirmed';
    public const STATE_PAID = 'paid';
    public const STATE_CANCELLED = 'cancelled';

    public static function tableName(): string
    {
        return 'payroll_payslips';
    }

    public static function isCompanyScoped(): bool
    {
        return true;
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }

        if ($insert) {
            $this->creator_id ??= Yii::$app->access?->currentUserId();
            $this->state ??= self::STATE_DRAFT;
        }

        if (!$this->reference) {
            $companyId = $this->company_id !== null ? (int) $this->company_id : null;
            $this->reference = SequenceService::next('payroll.payslip', $companyId, [
                'name' => 'Payslip',
                'prefix' => 'PAY/',
                'padding' => 5,
                'initial_from' => [
                    'table' => 'payroll_payslips',
                    'column' => 'reference',
                    'pattern' => '/PAY\/(\d+)\s*$/',
                ],
            ]);
        }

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

    public function getConfirmer()
    {
        return $this->hasOne(User::class, ['id' => 'confirmed_by']);
    }

    public function getLines()
    {
        return $this->hasMany(PayslipLine::class, ['payslip_id' => 'id'])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC]);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'reference', 'employee_id', 'company_id', 'currency_id',
            'period_start', 'period_end', 'payment_date', 'state',
            'basic_salary', 'total_earnings', 'total_deductions', 'net_salary',
            'notes', 'creator_id', 'confirmed_by', 'confirmed_at', 'paid_at',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'basic_salary' => 'float',
            'total_earnings' => 'float',
            'total_deductions' => 'float',
            'net_salary' => 'float',
            'period_start' => 'iso',
            'period_end' => 'iso',
            'payment_date' => 'iso',
            'confirmed_at' => 'iso',
            'paid_at' => 'iso',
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
            'confirmer' => 'confirmer',
            'lines' => 'lines',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees_employees'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'currency_id' => ['integer', 'exists:currencies'],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date'],
            'payment_date' => ['date'],
            'state' => ['in:draft,confirmed,paid,cancelled'],
            'basic_salary' => ['number', 'min_num:0'],
            'notes' => ['string'],
        ];
    }

    /**
     * Hitung ulang total dari baris slip gaji.
     *
     * Gaji pokok adalah pendapatan dasar, jadi ikut dihitung ke total pendapatan
     * (baris komponen hanya berisi tunjangan dan potongan tambahan).
     */
    public function recomputeTotals(): void
    {
        $earnings = (float) $this->basic_salary;
        $deductions = 0.0;
        foreach ($this->lines as $line) {
            if ($line->type === SalaryComponent::TYPE_DEDUCTION) {
                $deductions += (float) $line->amount;
            } else {
                $earnings += (float) $line->amount;
            }
        }

        $this->total_earnings = round($earnings, 4);
        $this->total_deductions = round($deductions, 4);
        $this->net_salary = round($earnings - $deductions, 4);
    }
}
