<?php

namespace app\models;

use Yii;
use app\components\BaseModel;
use app\components\SequenceService;

class Expense extends BaseModel
{
    public const STATE_DRAFT = 'draft';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_APPROVED = 'approved';
    public const STATE_REJECTED = 'rejected';
    public const STATE_PAID = 'paid';
    public const STATE_CANCELLED = 'cancelled';

    public const PAY_OWN = 'own_account';
    public const PAY_COMPANY = 'company_account';

    /** Pengeluaran harian / reimbursement karyawan (default). */
    public const TYPE_EMPLOYEE = 'employee';
    /** Perbaikan aset perusahaan — dibedakan dari biaya harian. */
    public const TYPE_ASSET_REPAIR = 'asset_repair';

    public static function tableName(): string
    {
        return 'expenses_expenses';
    }

    public static function isCompanyScoped(): bool
    {
        return true;
    }

    public static function isOwnershipScoped(): bool
    {
        return true;
    }

    public static function ownershipSources(): array
    {
        return ['creator_id', 'employee_id'];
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

        $userId = Yii::$app->access?->currentUserId();
        if ($insert) {
            $this->creator_id ??= $userId;
            $this->state ??= self::STATE_DRAFT;
            $this->date ??= gmdate('Y-m-d');
            $this->payment_mode ??= self::PAY_OWN;
        }

        // Kolom `type` mungkin belum ada sebelum migrasi dijalankan.
        if ($this->hasAttribute('type') && !$this->getAttribute('type')) {
            $this->setAttribute('type', self::TYPE_EMPLOYEE);
        }

        // Kolom numeric NOT NULL: klien boleh mengirim null (mis. form baru
        // yang belum mengisi realisasi). Tanpa ini MySQL menolak dengan
        // "Column 'actual_amount' cannot be null" (SQLSTATE 23000 / 1048).
        foreach (['actual_amount', 'fund_committed_amount', 'returned_amount'] as $column) {
            if ($this->hasAttribute($column) && $this->getAttribute($column) === null) {
                $this->setAttribute($column, 0);
            }
        }

        // Default akun dari kategori bila kosong.
        if (!$this->account_id && $this->category_id) {
            $cat = ExpenseCategory::find()->withTrashed()->where(['id' => (int) $this->category_id])->one();
            if ($cat && $cat->account_id) {
                $this->account_id = (int) $cat->account_id;
            }
        }

        if (!$this->reference) {
            $companyId = $this->company_id !== null ? (int) $this->company_id : null;
            $this->reference = SequenceService::next('expenses.expense', $companyId, [
                'name' => 'Expense',
                'prefix' => 'EXP/',
                'padding' => 5,
                'initial_from' => [
                    'table' => 'expenses_expenses',
                    'column' => 'reference',
                    'pattern' => '/EXP\/(\d+)\s*$/',
                ],
            ]);
        }

        return true;
    }

    public function getCategory()
    {
        return $this->hasOne(ExpenseCategory::class, ['id' => 'category_id'])->withTrashed();
    }

    public function getEmployee()
    {
        return $this->hasOne(Employee::class, ['id' => 'employee_id']);
    }

    public function getPartner()
    {
        return $this->hasOne(Partner::class, ['id' => 'partner_id']);
    }

    public function getCompany()
    {
        return $this->hasOne(Company::class, ['id' => 'company_id']);
    }

    public function getCurrency()
    {
        return $this->hasOne(Currency::class, ['id' => 'currency_id']);
    }

    public function getAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'account_id']);
    }

    public function getJournal()
    {
        return $this->hasOne(Journal::class, ['id' => 'journal_id']);
    }

    public function getApprover()
    {
        return $this->hasOne(User::class, ['id' => 'approved_by']);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'creator_id']);
    }

    public function getSaleEntry()
    {
        return $this->hasOne(SalesEntry::class, ['id' => 'sale_entry_id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'reference', 'name', 'description', 'category_id', 'employee_id', 'partner_id',
            'employee_name', 'company_id', 'currency_id', 'account_id', 'journal_id', 'move_id',
            'payment_mode', 'state', 'date', 'due_date', 'paid_at', 'approved_at', 'approved_by', 'amount',
            'ppn_persen', 'ppn_amount', 'pph23_persen', 'pph23_amount', 'sale_entry_id',
            'actual_amount', 'fund_committed_amount', 'returned_amount', 'fund_request_id',
            'settled_at', 'receipt_reference', 'notes', 'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'ppn_persen' => 'float',
            'ppn_amount' => 'float',
            'pph23_persen' => 'float',
            'pph23_amount' => 'float',
            'actual_amount' => 'float',
            'fund_committed_amount' => 'float',
            'returned_amount' => 'float',
            'date' => 'iso',
            'due_date' => 'iso',
            'paid_at' => 'iso',
            'approved_at' => 'iso',
            'settled_at' => 'iso',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    /** Selisih perencanaan vs realisasi (positif = sisa, negatif = lebih). */
    public static function apiComputed(): array
    {
        return [
            // getAttribute() (bukan `->actual_amount`) agar tidak melempar
            // UnknownPropertyException bila migrasi kolom belum dijalankan di
            // server — halaman tetap tampil (nilai 0) alih-alih 500 total.
            'variance' => fn ($m) => round((float) $m->getAttribute('amount') - (float) $m->getAttribute('actual_amount'), 2),
            // Kolom `type` dijaga agar aman sebelum migrasi dijalankan.
            'type' => fn ($m) => $m->hasAttribute('type') ? $m->getAttribute('type') : self::TYPE_EMPLOYEE,
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'category' => 'category',
            'employee' => 'employee',
            'partner' => 'partner',
            'company' => 'company',
            'currency' => 'currency',
            'account' => 'account',
            'journal' => 'journal',
            'approver' => 'approver',
            'creator' => 'creator',
            'saleEntry' => 'saleEntry',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'reference' => ['string', 'max:255'],
            'description' => ['string'],
            'category_id' => ['integer', 'exists:expenses_categories'],
            'employee_id' => ['integer', 'exists:employees_employees'],
            'partner_id' => ['integer', 'exists:partners_partners'],
            'employee_name' => ['string', 'max:255'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'currency_id' => ['integer', 'exists:currencies'],
            'account_id' => ['integer', 'exists:accounts_accounts'],
            'journal_id' => ['integer', 'exists:accounts_journals'],
            'payment_mode' => ['in:own_account,company_account'],
            'type' => ['in:employee,asset_repair'],
            'state' => ['in:draft,submitted,approved,rejected,paid,cancelled'],
            'date' => ['date'],
            'due_date' => ['date'],
            'paid_at' => ['date'],
            'approved_at' => ['date'],
            'approved_by' => ['integer', 'exists:users'],
            'amount' => ['required', 'number', 'min_num:0'],
            'ppn_persen' => ['number', 'min_num:0'],
            'ppn_amount' => ['number', 'min_num:0'],
            'pph23_persen' => ['number', 'min_num:0'],
            'pph23_amount' => ['number', 'min_num:0'],
            'sale_entry_id' => ['integer'],
            'actual_amount' => ['number', 'min_num:0'],
            'fund_committed_amount' => ['number', 'min_num:0'],
            'returned_amount' => ['number', 'min_num:0'],
            'fund_request_id' => ['integer'],
            'settled_at' => ['date'],
            'receipt_reference' => ['string', 'max:255'],
            'notes' => ['string'],
        ];
    }
}
