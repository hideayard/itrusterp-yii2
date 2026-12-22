<?php

namespace app\models;

use app\components\BaseModel;

class SalesEntryItem extends BaseModel
{
    public static function tableName(): string
    {
        return 'sales_entry_items';
    }

    public static function isCompanyScoped(): bool
    {
        return false;
    }

    public function getEntry()
    {
        return $this->hasOne(SalesEntry::class, ['id' => 'entry_id']);
    }

    public function getProduct()
    {
        return $this->hasOne(Product::class, ['id' => 'product_id']);
    }

    public static function apiFields(): array
    {
        return [
            'id', 'entry_id', 'product_id', 'name', 'qty', 'price_unit', 'hpp_unit',
            'discount', 'subtotal', 'hpp_subtotal', 'sort', 'created_at', 'updated_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'qty' => 'float',
            'price_unit' => 'float',
            'hpp_unit' => 'float',
            'discount' => 'float',
            'subtotal' => 'float',
            'hpp_subtotal' => 'float',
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
