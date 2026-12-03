<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

/**
 * Kategori aset perusahaan — dibedakan menjadi aset bergerak dan tidak bergerak.
 */
class AssetCategory extends BaseModel
{
    public const MOBILITY_MOVABLE = 'bergerak';
    public const MOBILITY_IMMOVABLE = 'tidak_bergerak';

    public static function tableName(): string
    {
        return 'assets_categories';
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
        if ($this->is_active === null || $this->is_active === '') {
            $this->is_active = 1;
        }
        if ($this->mobility === null || $this->mobility === '') {
            $this->mobility = self::MOBILITY_MOVABLE;
        }

        return true;
    }

    public function getAssets()
    {
        return $this->hasMany(Asset::class, ['category_id' => 'id']);
    }

    public function getAccountAsset()
    {
        return $this->hasOne(Account::class, ['id' => 'account_asset_id']);
    }

    public function getAccountDepreciation()
    {
        return $this->hasOne(Account::class, ['id' => 'account_depreciation_id']);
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
            'id', 'name', 'code', 'mobility', 'description', 'account_asset_id',
            'account_depreciation_id', 'useful_life_months', 'company_id', 'creator_id',
            'is_active', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'useful_life_months' => 'int',
            'is_active' => 'bool',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'assets' => 'assets',
            'account_asset' => 'accountAsset',
            'account_depreciation' => 'accountDepreciation',
            'company' => 'company',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['string', 'max:64'],
            'mobility' => ['required', 'in:' . self::MOBILITY_MOVABLE . ',' . self::MOBILITY_IMMOVABLE],
            'description' => ['string'],
            'account_asset_id' => ['integer', 'exists:accounts_accounts'],
            'account_depreciation_id' => ['integer', 'exists:accounts_accounts'],
            'useful_life_months' => ['integer', 'min_num:0'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'is_active' => ['boolean'],
        ];
    }
}
