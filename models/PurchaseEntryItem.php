<?php

namespace app\models;

use app\components\BaseModel;

class PurchaseEntryItem extends BaseModel
{
    public const KIND_PRODUCT = 'product';
    public const KIND_NON_SKU = 'non_sku';

    public static function tableName(): string
    {
        return 'purchases_entry_items';
    }

    public static function isCompanyScoped(): bool
    {
        return false;
    }

    public function getEntry()
    {
        return $this->hasOne(PurchaseEntry::class, ['id' => 'entry_id']);
    }

    public function getProduct()
    {
        return $this->hasOne(Product::class, ['id' => 'product_id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'entry_id', 'kind', 'product_id', 'name', 'unit', 'qty',
            'price_unit', 'subtotal', 'sort', 'created_at', 'updated_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'qty' => 'float',
            'price_unit' => 'float',
            'subtotal' => 'float',
            'sort' => 'int',
            'created_at' => 'iso',
            'updated_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'entry' => 'entry',
            'product' => 'product',
        ];
    }
}
