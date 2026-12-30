<?php

namespace app\models;

use app\components\BaseModel;

/**
 * Pembelian langsung (Input Pembelian). Menyimpan header transaksi; jurnal
 * dibuat di accounts_account_moves (move_type in_invoice) dan rincian di
 * purchases_entry_items.
 */
class PurchaseEntry extends BaseModel
{
    public const CATEGORY_BAHAN_BAKU = 'bahan_baku';
    public const CATEGORY_ASET_TETAP = 'aset_tetap';

    public static function tableName(): string
    {
        return 'purchases_entries';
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
        return $this->hasMany(PurchaseEntryItem::class, ['entry_id' => 'id'])->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC]);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'name', 'date', 'category', 'partner_id', 'vendor_name', 'reference',
            'tax_invoice_no', 'description', 'total', 'ppn_persen', 'ppn_amount',
            'pph23_persen', 'pph23_amount', 'paid_amount', 'payable_amount',
            'cash_mode', 'payable_account_id', 'creditor_name', 'due_date',
            'non_sku_description', 'non_sku_value', 'asset_id', 'asset_category_id',
            'asset_account_id', 'inventory_account_id', 'move_id', 'company_id',
            'currency_id', 'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'total' => 'float',
            'ppn_persen' => 'float',
            'ppn_amount' => 'float',
            'pph23_persen' => 'float',
            'pph23_amount' => 'float',
            'paid_amount' => 'float',
            'payable_amount' => 'float',
            'non_sku_value' => 'float',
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
            'category' => ['required', 'in:bahan_baku,aset_tetap'],
        ];
    }
}
