<?php

namespace app\models;

use app\components\BaseModel;

class SalesEntry extends BaseModel
{
    public static function tableName(): string
    {
        return 'sales_entries';
    }

    public static function isCompanyScoped(): bool
    {
        return true;
    }

    public static function autoAssignCompany(): bool
    {
        return true;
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

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'creator_id']);
    }

    public function getItems()
    {
        return $this->hasMany(SalesEntryItem::class, ['entry_id' => 'id'])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC]);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'name', 'date', 'partner_id', 'customer_name', 'description', 'due_date',
            'gross_sales', 'discount', 'shipping', 'transaction_fee', 'marketplace_fee',
            'ppn_persen', 'ppn_bulat', 'ppn_amount', 'pph22_persen', 'pph22_amount',
            'pph23_persen', 'pph23_amount',
            'total', 'paid_amount', 'cash_received', 'receivable_amount', 'hpp_total',
            'gross_profit', 'cash_account_id', 'receivable_account_id', 'revenue_account_id',
            'move_id', 'company_id', 'currency_id', 'creator_id',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'gross_sales' => 'float',
            'discount' => 'float',
            'shipping' => 'float',
            'transaction_fee' => 'float',
            'marketplace_fee' => 'float',
            'ppn_persen' => 'float',
            'ppn_bulat' => 'bool',
            'ppn_amount' => 'float',
            'pph22_persen' => 'float',
            'pph22_amount' => 'float',
            'pph23_persen' => 'float',
            'pph23_amount' => 'float',
            'total' => 'float',
            'paid_amount' => 'float',
            'cash_received' => 'float',
            'receivable_amount' => 'float',
            'hpp_total' => 'float',
            'gross_profit' => 'float',
            'date' => 'date',
            'due_date' => 'date',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'partner' => 'partner',
            'company' => 'company',
            'currency' => 'currency',
            'creator' => 'creator',
            'items' => 'items',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['string', 'max:64'],
            'date' => ['required', 'date'],
        ];
    }
}
