<?php

namespace app\models;

use Yii;
use app\components\BaseModel;
use app\components\SequenceService;

/**
 * Permintaan pemakaian dana (biasanya dana kas) yang melewati approval.
 *
 * Alur: draft → submitted → approved → paid (atau rejected / cancelled).
 * Saat `paid`, saldo kantong dana terkait berkurang dan tercatat sebagai
 * FundTransaction kategori `kas_request`.
 */
class FundRequest extends BaseModel
{
    public const STATE_DRAFT = 'draft';
    public const STATE_SUBMITTED = 'submitted';
    public const STATE_APPROVED = 'approved';
    public const STATE_REJECTED = 'rejected';
    public const STATE_PAID = 'paid';
    public const STATE_CANCELLED = 'cancelled';

    public static function tableName(): string
    {
        return 'funds_requests';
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
        $userId = Yii::$app->access?->currentUserId();
        if ($insert) {
            $this->creator_id ??= $userId;
            $this->requested_by ??= $userId;
            $this->state ??= self::STATE_DRAFT;
            $this->date ??= gmdate('Y-m-d');
            $this->amount ??= 0;
        }

        if (!$this->reference) {
            $companyId = $this->company_id !== null ? (int) $this->company_id : null;
            $this->reference = SequenceService::next('funds.request', $companyId, [
                'name' => 'Fund Request',
                'prefix' => 'FREQ/',
                'padding' => 5,
                'initial_from' => [
                    'table' => 'funds_requests',
                    'column' => 'reference',
                    'pattern' => '/FREQ\/(\d+)\s*$/',
                ],
            ]);
        }

        return true;
    }

    public function getFundAccount()
    {
        return $this->hasOne(FundAccount::class, ['id' => 'fund_account_id']);
    }

    public function getRequester()
    {
        return $this->hasOne(User::class, ['id' => 'requested_by']);
    }

    public function getApprover()
    {
        return $this->hasOne(User::class, ['id' => 'approved_by']);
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
            'id', 'reference', 'title', 'reason', 'amount', 'fund_account_id', 'state',
            'date', 'requested_by', 'approved_by', 'approved_at', 'paid_at', 'notes',
            'company_id', 'creator_id', 'created_at', 'updated_at', 'deleted_at',
        ];
    }

    public static function apiCasts(): array
    {
        return [
            'amount' => 'float',
            'date' => 'date',
            'approved_at' => 'iso',
            'paid_at' => 'iso',
            'created_at' => 'iso',
            'updated_at' => 'iso',
            'deleted_at' => 'iso',
        ];
    }

    public static function apiRelations(): array
    {
        return [
            'fund_account' => 'fundAccount',
            'requester' => 'requester',
            'approver' => 'approver',
            'company' => 'company',
            'creator' => 'creator',
        ];
    }

    public static function apiRules(): array
    {
        return [
            'reference' => ['string', 'max:64'],
            'title' => ['required', 'string', 'max:255'],
            'reason' => ['string'],
            'amount' => ['required', 'number', 'min_num:0'],
            'fund_account_id' => ['integer', 'exists:funds_accounts'],
            'state' => ['in:' . self::STATE_DRAFT . ',' . self::STATE_SUBMITTED . ',' . self::STATE_APPROVED . ',' . self::STATE_REJECTED . ',' . self::STATE_PAID . ',' . self::STATE_CANCELLED],
            'date' => ['date'],
            'requested_by' => ['integer', 'exists:users'],
            'approved_by' => ['integer', 'exists:users'],
            'approved_at' => ['date'],
            'paid_at' => ['date'],
            'notes' => ['string'],
            'company_id' => ['integer', 'exists:companies', 'company_allowed'],
        ];
    }
}
