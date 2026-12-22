<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Penyusutan aset tetap garis lurus per bulan.
 *
 * Satu jurnal per aset per periode (referensi DEP/<asset_id>/<YYYY-MM>) —
 * idempoten: menjalankan ulang bulan yang sama tidak menambah beban.
 * Nilai penyusutan = (harga perolehan − nilai sisa) / umur ekonomis (bulan),
 * dibatasi sisa nilai yang belum disusutkan.
 */
class AssetDepreciationService
{
    public function run(string $period, ?int $companyId = null): array
    {
        $period = trim($period);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            throw new ValidationException(['period' => ['Periode harus berformat YYYY-MM.']]);
        }
        $periodDate = $period . '-01';
        $periodEnd = date('Y-m-t', strtotime($periodDate));

        if (!$this->tableExists('assets_assets') || !$this->tableExists('assets_categories')) {
            throw new ValidationException([], 'Tabel aset belum ada di database. Jalankan migrasi docker/mysql/migrate-assets.sql.');
        }

        $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        if (!$journal) {
            throw new ValidationException([], 'Jurnal umum (type general) belum tersedia untuk jurnal penyusutan.');
        }

        $expenseAccountId = $this->ensureAccount('613000', 'Depreciation Expense', 'expense', ['%penyusutan%', '%depresiasi%', '%depreciation%']);
        $defaultAccumAccountId = $this->ensureAccount('151100', 'Accumulated Depreciation', 'asset_fixed', ['%akumulasi penyusutan%', '%accumulated depreciation%']);

        $query = (new Query())
            ->from(['a' => 'assets_assets'])
            ->innerJoin('assets_categories c', 'c.id = a.category_id')
            ->where(['a.deleted_at' => null, 'c.deleted_at' => null])
            ->andWhere(['a.state' => 'in_use'])
            ->andWhere(['>', 'c.useful_life_months', 0])
            ->andWhere(['not', ['a.acquisition_date' => null]])
            ->andWhere(['<=', 'a.acquisition_date', $periodEnd])
            ->andWhere(['>', 'a.acquisition_cost', 0])
            ->select([
                'a.id', 'a.name', 'a.company_id', 'a.currency_id', 'a.acquisition_date',
                'a.acquisition_cost', 'a.salvage_value', 'a.accumulated_depreciation',
                'asset_useful_life_months' => 'a.useful_life_months',
                'category_depreciation_account_id' => 'c.account_depreciation_id',
                'useful_life_months' => 'c.useful_life_months',
            ])
            ->orderBy(['a.id' => SORT_ASC]);
        if ($companyId !== null) {
            $query->andWhere(['a.company_id' => $companyId]);
        }
        $assets = $query->all();

        $defaultCurrencyId = (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 0);
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $items = [];
        $skipped = [];
        $total = 0.0;

        $transaction = $db->beginTransaction();
        try {
            foreach ($assets as $asset) {
                $assetId = (int) $asset['id'];
                $reference = 'DEP/' . $assetId . '/' . $period;

                $already = (new Query())
                    ->from('accounts_account_moves')
                    ->where(['reference' => $reference])
                    ->andWhere(['!=', 'state', 'cancel'])
                    ->exists();
                if ($already) {
                    $skipped[] = ['asset_id' => $assetId, 'name' => $asset['name'], 'reason' => 'already_depreciated'];
                    continue;
                }

                $cost = (float) $asset['acquisition_cost'];
                $salvage = (float) $asset['salvage_value'];
                $accumulated = (float) $asset['accumulated_depreciation'];
                $assetLife = (int) ($asset['asset_useful_life_months'] ?? 0);
                $life = max(1, $assetLife > 0 ? $assetLife : (int) $asset['useful_life_months']);

                $depreciable = round($cost - $salvage, 2);
                $remaining = round($depreciable - $accumulated, 2);
                if ($remaining <= 0.00001) {
                    $skipped[] = ['asset_id' => $assetId, 'name' => $asset['name'], 'reason' => 'fully_depreciated'];
                    continue;
                }

                $monthly = round($depreciable / $life, 2);
                if ($monthly <= 0.00001) {
                    $skipped[] = ['asset_id' => $assetId, 'name' => $asset['name'], 'reason' => 'zero_amount'];
                    continue;
                }
                $amount = round(min($monthly, $remaining), 2);

                $accumAccountId = !empty($asset['category_depreciation_account_id'])
                    ? (int) $asset['category_depreciation_account_id']
                    : $defaultAccumAccountId;

                $entry = (new AccountPoster())->createEntry([
                    'journal_id' => (int) $journal['id'],
                    'company_id' => $asset['company_id'] !== null ? (int) $asset['company_id'] : null,
                    'currency_id' => $asset['currency_id'] !== null ? (int) $asset['currency_id'] : ($defaultCurrencyId > 0 ? $defaultCurrencyId : null),
                    'date' => $periodEnd,
                    'reference' => $reference,
                    'move_type' => 'entry',
                ], [
                    [
                        'account_id' => $expenseAccountId,
                        'debit' => $amount,
                        'name' => 'Penyusutan ' . $asset['name'] . ' ' . $period,
                    ],
                    [
                        'account_id' => $accumAccountId,
                        'credit' => $amount,
                        'name' => 'Akumulasi penyusutan ' . $asset['name'] . ' ' . $period,
                    ],
                ]);

                $newAccumulated = round($accumulated + $amount, 2);
                $db->createCommand()->update('assets_assets', [
                    'accumulated_depreciation' => $newAccumulated,
                    'updated_at' => $now,
                ], ['id' => $assetId])->execute();

                $total += $amount;
                $items[] = [
                    'asset_id' => $assetId,
                    'name' => $asset['name'],
                    'amount' => $amount,
                    'accumulated_depreciation' => $newAccumulated,
                    'book_value' => round($cost - $newAccumulated, 2),
                    'move_id' => $entry['move_id'],
                    'move_name' => $entry['name'],
                ];
            }

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'period' => $period,
            'date' => $periodEnd,
            'count' => count($items),
            'total' => round($total, 2),
            'items' => $items,
            'skipped' => $skipped,
        ];
    }

    private function ensureAccount(string $code, string $name, string $type, array $namePatterns): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['code' => $code])->select('id')->scalar();
        if ($id !== false && $id !== null) {
            return (int) $id;
        }
        foreach ($namePatterns as $pattern) {
            $id = (new Query())
                ->from('accounts_accounts')
                ->where(['account_type' => $type])
                ->andWhere(['like', 'name', $pattern])
                ->select('id')
                ->orderBy(['id' => SORT_ASC])
                ->scalar();
            if ($id !== false && $id !== null) {
                return (int) $id;
            }
        }

        $db = Yii::$app->db;
        $now = gmdate('Y-m-d H:i:s');
        $db->createCommand()->insert('accounts_accounts', [
            'name' => $name,
            'code' => $code,
            'account_type' => $type,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return (int) $db->getLastInsertID();
    }

    private function tableExists(string $table): bool
    {
        try {
            return Yii::$app->db->getTableSchema($table, true) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
