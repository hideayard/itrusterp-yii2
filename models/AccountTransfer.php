<?php

namespace app\models;

use app\components\BaseModel;

class AccountTransfer extends BaseModel
{
    public static function tableName(): string
    {
        return 'account_transfers';
    }

    public static function isCompanyScoped(): bool
    {
        return true;
    }

    public static function autoAssignCompany(): bool
    {
        return true;
    }

    public function getFromAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'from_account_id']);
    }

    public function getToAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'to_account_id']);
    }

    public function getAdminAccount()
    {
        return $this->hasOne(Account::class, ['id' => 'admin_account_id']);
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
            'id', 'reference', 'date', 'from_account_id', 'to_account_id', 'amount',
            'admin_fee', 'admin_account_id', 'description', 'move_id', 'company_id',
            'currency_id', 'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'admin_fee' => 'float',
            'date' => 'date',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'fromAccount' => 'fromAccount',
            'toAccount' => 'toAccount',
            'adminAccount' => 'adminAccount',
            'company' => 'company',
            'currency' => 'currency',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'date' => ['required', 'date'],
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required', 'integer'],
            'amount' => ['required', 'number', 'min_num:0'],
            'admin_fee' => ['number', 'min_num:0'],
            'description' => ['string'],
        ];
    }
}
