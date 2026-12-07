<?php

namespace app\models;

use Yii;
use app\components\BaseModel;
use app\components\SequenceService;

/**
 * Buku besar mutasi dana. Satu baris = satu gerakan uang masuk/keluar dari
 * satu kantong dana (accounting atau kas).
 */
class FundTransaction extends BaseModel
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const CATEGORY_INCOME = 'income';
    public const CATEGORY_EXPENSE = 'expense';
    public const CATEGORY_KAS_REQUEST = 'kas_request';
    public const CATEGORY_ADJUSTMENT = 'adjustment';

    public static function tableName(): string
    {
        return 'funds_transactions';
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
        $this->date ??= gmdate('Y-m-d');
        $this->direction ??= self::DIRECTION_IN;
        $this->category ??= self::CATEGORY_ADJUSTMENT;
        $this->amount ??= 0;

        if (!$this->reference) {
            $companyId = $this->company_id !== null ? (int) $this->company_id : null;
            $this->reference = SequenceService::next('funds.transaction', $companyId, [
                'name' => 'Fund Transaction',
                'prefix' => 'FND/',
                'padding' => 5,
                'initial_from' => [
                    'table' => 'funds_transactions',
                    'column' => 'reference',
                    'pattern' => '/FND\/(\d+)\s*$/',
                ],
            ]);
        }

        return true;
    }

    public function getFundAccount()
    {
        return $this->hasOne(FundAccount::class, ['id' => 'fund_account_id']);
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
            'id', 'reference', 'fund_account_id', 'direction', 'category', 'amount',
            'balance_after', 'date', 'description', 'source_type', 'source_id',
            'request_id', 'company_id', 'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'balance_after' => 'float',
            'date' => 'date',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'fund_account' => 'fundAccount',
            'company' => 'company',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'reference' => ['string', 'max:64'],
            'fund_account_id' => ['integer', 'exists:funds_accounts'],
            'direction' => ['in:' . self::DIRECTION_IN . ',' . self::DIRECTION_OUT],
            'category' => ['in:' . self::CATEGORY_INCOME . ',' . self::CATEGORY_EXPENSE . ',' . self::CATEGORY_KAS_REQUEST . ',' . self::CATEGORY_ADJUSTMENT],
            'amount' => ['number', 'min_num:0'],
            'balance_after' => ['number'],
            'date' => ['date'],
            'description' => ['string', 'max:255'],
            'source_type' => ['string', 'max:64'],
            'source_id' => ['integer'],
            'request_id' => ['integer'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
        ];
    }
}
