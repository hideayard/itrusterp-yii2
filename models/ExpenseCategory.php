<?php

namespace app\models;

use Yii;
use app\components\BaseModel;

class ExpenseCategory extends BaseModel
{
    public static function tableName(): string
    {
        return 'expenses_categories';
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

        return true;
    }

    public function getAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'account_id']);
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
            'id', 'name', 'code', 'description', 'account_id', 'company_id',
            'creator_id', 'is_active', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'is_active' => 'bool',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'account' => 'account',
            'company' => 'company',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['string', 'max:64'],
            'description' => ['string'],
            'account_id' => ['integer', 'exists:accounts_accounts'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
            'is_active' => ['boolean'],
        ];
    }
}
