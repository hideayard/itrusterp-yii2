<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

/**
 * Aset perusahaan. Kategori menentukan aset bergerak / tidak bergerak.
 * Nilai buku = perolehan − akumulasi penyusutan.
 */
class Asset extends BaseModel
{
    public const STATE_DRAFT = 'draft';
    public const STATE_IN_USE = 'in_use';
    public const STATE_DISPOSED = 'disposed';

    public static function tableName(): string
    {
        return 'assets_assets';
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
        $this->acquisition_cost ??= 0;
        $this->salvage_value ??= 0;
        $this->accumulated_depreciation ??= 0;
        if ($this->state === null || $this->state === '') {
            $this->state = self::STATE_DRAFT;
        }

        return true;
    }

    public function getCategory()
    {
        return $this->hasOne(AssetCategory::class, ['id' => 'category_id']);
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

    public static function apiFields(): array
    {
        return [
            'id', 'name', 'code', 'serial_number', 'category_id', 'partner_id',
            'company_id', 'currency_id', 'state', 'location', 'description',
            'acquisition_date', 'acquisition_cost', 'salvage_value',
            'accumulated_depreciation', 'useful_life_months', 'disposed_at', 'creator_id',
            'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'acquisition_cost' => 'float',
            'salvage_value' => 'float',
            'accumulated_depreciation' => 'float',
            'useful_life_months' => 'int',
            'acquisition_date' => 'date',
            'disposed_at' => 'date',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    /** Nilai buku: harga perolehan dikurangi akumulasi penyusutan. */
    public static function apiComputed(): array
    {
        return [
            'book_value' => fn ($m) => (float) $m->acquisition_cost - (float) $m->accumulated_depreciation,
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'category' => 'category',
            'partner' => 'partner',
            'company' => 'company',
            'currency' => 'currency',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['string', 'max:64'],
            'serial_number' => ['string', 'max:128'],
            'category_id' => ['integer', 'exists:assets_categories'],
            'partner_id' => ['integer', 'exists:partners_partners'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'currency_id' => ['integer', 'exists:currencies'],
            'state' => ['in:' . self::STATE_DRAFT . ',' . self::STATE_IN_USE . ',' . self::STATE_DISPOSED],
            'location' => ['string', 'max:255'],
            'description' => ['string'],
            'acquisition_date' => ['date'],
            'acquisition_cost' => ['number', 'min_num:0'],
            'salvage_value' => ['number', 'min_num:0'],
            'accumulated_depreciation' => ['number', 'min_num:0'],
            'useful_life_months' => ['integer', 'min_num:0'],
            'disposed_at' => ['date'],
        ];
    }
}
