<?php

namespace app\components;

use Yii;
use yii\db\Query;
use app\models\Partner;
use app\models\PurchaseEntry;
use app\models\PurchaseEntryItem;

/**
 * Mesin alur "Input Pembelian" (tiruan alur /pembelian di referensi finansial).
 *
 * Satu transaksi membuat:
 *  - purchases_entries + purchases_entry_items
 *  - jurnal in_invoice posted: Dr Persediaan/Aset Tetap, Cr Kas/Bank (bisa
 *    multi rekening) dan Cr Hutang (payment_term) bila belum dibayar penuh
 *  - stok produk bertambah + HPP rata-rata tertimbang diupdate
 *  - aset tetap (jika kategori aset_tetap)
 *  - vendor baru bila diminta
 *
 * Hutang yang tersisa tercatat di dokumen tagihan (accounts_account_moves
 * in_invoice) sehingga bisa dibayar lewat menu Documents (Bayar/Write-off).
 */
class PurchaseEntryService
{
    public function create(array $input): array
    {
        return $this->save(null, $input);
    }

    public function update(int $id, array $input): array
    {
        return $this->save($id, $input);
    }

    public function editBlockReason(int $id): ?string
    {
        $entry = (new Query())
            ->from('purchases_entries')
            ->where(['id' => $id, 'deleted_at' => null])
            ->select(['id', 'move_id', 'payable_amount'])
            ->one();
        if (!$entry) {
            throw new \yii\web\NotFoundHttpException('Resource not found.');
        }

        return MoveEditGuard::reason((int) ($entry['move_id'] ?? 0), (float) ($entry['payable_amount'] ?? 0));
    }

    private function save(?int $id, array $input): array
    {
        $existing = null;
        if ($id !== null) {
            $existing = (new Query())->from('purchases_entries')->where(['id' => $id, 'deleted_at' => null])->one();
            if (!$existing) {
                throw new \yii\web\NotFoundHttpException('Resource not found.');
            }
            $reason = $this->editBlockReason($id);
            if ($reason !== null) {
                throw new ValidationException([], $reason);
            }
            if (!empty($existing['asset_id'])) {
                $asset = (new Query())->from('assets_assets')->where(['id' => (int) $existing['asset_id']])->select(['id', 'accumulated_depreciation'])->one();
                if ($asset && (float) ($asset['accumulated_depreciation'] ?? 0) > 0.0001) {
                    throw new ValidationException([], 'Aset sudah disusutkan — transaksi tidak bisa diedit.');
                }
            }
        }

        $category = $this->resolveCategory($input['category'] ?? 'bahan_baku');
        $date = $this->normalizeDate((string) ($input['date'] ?? '')) ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ValidationException(['date' => ['Tanggal pembelian tidak boleh di masa depan.']]);
        }

        $companyId = $existing !== null && $existing['company_id'] !== null
            ? (int) $existing['company_id']
            : $this->resolveCompanyId($input['company_id'] ?? null);
        $currencyId = $existing !== null && $existing['currency_id'] !== null
            ? (int) $existing['currency_id']
            : $this->resolveCurrencyId($companyId, $input['currency_id'] ?? null);
        $creatorId = $existing !== null && $existing['creator_id'] !== null
            ? (int) $existing['creator_id']
            : Yii::$app->access?->currentUserId();
        $now = date('Y-m-d H:i:s');

        $vendorName = trim((string) ($input['vendor_name'] ?? ''));
        $saveVendor = $this->toBool($input['save_vendor'] ?? false);
        $description = trim((string) ($input['description'] ?? ''));
        $reference = trim((string) ($input['reference'] ?? ''));
        $taxInvoiceNo = trim((string) ($input['tax_invoice_no'] ?? ''));
        $paid = $this->number($input['paid_amount'] ?? 0, 'paid_amount');
        if ($paid < 0) {
            throw new ValidationException(['paid_amount' => ['Uang keluar tidak boleh negatif.']]);
        }
        $totalInput = $this->number($input['total'] ?? 0, 'total');
        $ppnPersen = $this->number($input['ppn_persen'] ?? 0, 'ppn_persen');
        $pph23Persen = $this->number($input['pph23_persen'] ?? 0, 'pph23_persen');
        if ($ppnPersen < 0 || $pph23Persen < 0) {
            throw new ValidationException(['ppn_persen' => ['Tarif pajak tidak boleh negatif.']]);
        }
        $cashMode = (string) ($input['cash_mode'] ?? 'single') === 'multi' ? 'multi' : 'single';
        $nonSkuValue = $this->number($input['non_sku_value'] ?? 0, 'non_sku_value');
        if ($nonSkuValue < 0) {
            throw new ValidationException(['non_sku_value' => ['Nilai persediaan non-SKU tidak boleh negatif.']]);
        }
        $nonSkuDescription = trim((string) ($input['non_sku_description'] ?? ''));

        $items = [];
        $assetCategory = null;
        $assetId = null;
        $assetName = trim((string) ($input['asset_name'] ?? ''));
        $assetCategoryId = isset($input['asset_category_id']) && $input['asset_category_id'] !== '' ? (int) $input['asset_category_id'] : null;
        $assetAccountId = isset($input['asset_account_id']) && $input['asset_account_id'] !== '' ? (int) $input['asset_account_id'] : null;
        $usefulLife = isset($input['useful_life_months']) && $input['useful_life_months'] !== '' ? max(0, (int) $input['useful_life_months']) : 0;
        $creditorName = trim((string) ($input['creditor_name'] ?? ''));
        $dueDate = $this->normalizeDate((string) ($input['due_date'] ?? ''));

        if ($category === PurchaseEntry::CATEGORY_BAHAN_BAKU) {
            $items = $this->normalizeItems($input['items'] ?? []);
            $itemsTotal = 0.0;
            foreach ($items as $item) {
                $itemsTotal += $item['subtotal'];
            }
            $computedTotal = round($itemsTotal + $nonSkuValue, 2);
            if ($items === [] && $nonSkuValue <= 0 && $totalInput <= 0) {
                throw new ValidationException(['total' => ['Isi produk/persediaan non-SKU atau nominal pembelian.']]);
            }
            $dpp = $computedTotal > 0 ? $computedTotal : round($totalInput, 4);
            if ($nonSkuValue > 0) {
                $items[] = [
                    'kind' => PurchaseEntryItem::KIND_NON_SKU,
                    'product_id' => null,
                    'name' => $nonSkuDescription !== '' ? $nonSkuDescription : 'Persediaan Non-SKU',
                    'unit' => null,
                    'qty' => 1.0,
                    'price_unit' => round($nonSkuValue, 4),
                    'subtotal' => round($nonSkuValue, 4),
                ];
            } elseif ($items === [] && $dpp > 0) {
                $items[] = [
                    'kind' => PurchaseEntryItem::KIND_NON_SKU,
                    'product_id' => null,
                    'name' => $description !== '' ? $description : 'Pembelian persediaan',
                    'unit' => null,
                    'qty' => 1.0,
                    'price_unit' => round($dpp, 4),
                    'subtotal' => round($dpp, 4),
                ];
            }
        } else {
            if ($assetName === '') {
                throw new ValidationException(['asset_name' => ['Nama aset wajib diisi untuk pembelian aset tetap.']]);
            }
            if ($totalInput <= 0) {
                throw new ValidationException(['total' => ['Nominal pembelian aset harus lebih dari nol.']]);
            }
            $dpp = round($totalInput, 4);
        }

        if ($dpp <= 0) {
            throw new ValidationException(['total' => ['Nominal pembelian harus lebih dari nol.']]);
        }
        $tax = TaxCalculator::forPurchase($dpp, $ppnPersen, $pph23Persen);
        $ppnAmount = $tax['ppn'];
        $pph23Amount = $tax['pph23'];
        $total = $tax['total'];
        $netDue = $tax['net_due'];
        if ($paid > $netDue + 0.0001) {
            throw new ValidationException(['paid_amount' => ['Uang keluar melebihi total pembelian setelah PPh dipotong.']]);
        }
        $paid = round($paid, 4);
        $payable = round(max(0.0, $netDue - $paid), 4);

        $cashLines = $this->resolveCashLines($input, $cashMode, $paid);
        $inventoryAccountId = $category === PurchaseEntry::CATEGORY_BAHAN_BAKU ? $this->inventoryAccountId() : null;
        $payableAccountId = null;
        if ($payable > 0) {
            $payableAccountId = $this->resolvePayableAccount($input['payable_account_id'] ?? null);
        }
        $vatAccountId = $ppnAmount > 0.0001 ? TaxAccounts::inputVat() : null;
        $pph23AccountId = $pph23Amount > 0.0001 ? TaxAccounts::payablePph23() : null;

        if ($category === PurchaseEntry::CATEGORY_ASET_TETAP) {
            [$assetCategory, $assetAccountId, $usefulLife] = $this->resolveAssetSetup($assetCategoryId, $assetAccountId, $usefulLife);
        }

        $entryName = $existing !== null ? (string) $existing['name'] : SequenceService::next('purchases.entry.' . $companyId, null, [
            'name' => 'Pembelian',
            'prefix' => 'PB/%(year)/',
            'padding' => 5,
            'initial_from' => [
                'table' => 'purchases_entries',
                'column' => 'name',
                'pattern' => '#^PB/\d{4}/(\d+)$#',
            ],
        ], $date);

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $partnerId = $this->resolveVendor($vendorName, $saveVendor, $companyId, $creatorId);
            $existingAssetId = $existing !== null && !empty($existing['asset_id']) ? (int) $existing['asset_id'] : null;
            $row = [
                'name' => $entryName,
                'date' => $date,
                'category' => $category,
                'partner_id' => $partnerId,
                'vendor_name' => $vendorName !== '' ? $vendorName : null,
                'reference' => $reference !== '' ? $reference : null,
                'tax_invoice_no' => $taxInvoiceNo !== '' ? $taxInvoiceNo : null,
                'description' => $description !== '' ? $description : null,
                'total' => $total,
                'ppn_persen' => round($ppnPersen, 4),
                'ppn_amount' => $ppnAmount,
                'pph23_persen' => round($pph23Persen, 4),
                'pph23_amount' => $pph23Amount,
                'paid_amount' => $paid,
                'payable_amount' => $payable,
                'cash_mode' => $cashMode,
                'payable_account_id' => $payableAccountId,
                'creditor_name' => $creditorName !== '' ? $creditorName : null,
                'due_date' => $dueDate,
                'non_sku_description' => $nonSkuDescription !== '' ? $nonSkuDescription : null,
                'non_sku_value' => round($nonSkuValue, 4),
                'asset_id' => $existingAssetId,
                'asset_category_id' => $category === PurchaseEntry::CATEGORY_ASET_TETAP ? ($assetCategory['id'] ?? null) : null,
                'asset_account_id' => $category === PurchaseEntry::CATEGORY_ASET_TETAP ? $assetAccountId : null,
                'inventory_account_id' => $inventoryAccountId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $affectedProducts = [];
            if ($existing !== null) {
                $entryId = (int) $existing['id'];
                $oldItems = (new Query())
                    ->from('purchases_entry_items')
                    ->where(['entry_id' => $entryId])
                    ->select(['kind', 'product_id', 'qty'])
                    ->all();
                foreach ($oldItems as $oldItem) {
                    $pid = (int) ($oldItem['product_id'] ?? 0);
                    if ((string) ($oldItem['kind'] ?? '') === PurchaseEntryItem::KIND_PRODUCT && $pid > 0 && (float) $oldItem['qty'] > 0) {
                        $this->adjustStock($pid, -(float) $oldItem['qty'], $companyId, $creatorId);
                        $affectedProducts[$pid] = true;
                    }
                }
                $db->createCommand()->delete('purchases_entry_items', ['entry_id' => $entryId])->execute();
                unset($row['name'], $row['company_id'], $row['currency_id'], $row['creator_id'], $row['created_at']);
                $db->createCommand()->update('purchases_entries', $row, ['id' => $entryId])->execute();
            } else {
                $db->createCommand()->insert('purchases_entries', $row)->execute();
                $entryId = (int) $db->getLastInsertID();
            }

            $sort = 0;
            foreach ($items as $item) {
                $productId = $item['product_id'] ?? null;
                $kind = $item['kind'] ?? PurchaseEntryItem::KIND_PRODUCT;
                if ($kind === PurchaseEntryItem::KIND_PRODUCT) {
                    $product = $this->resolveOrCreateProduct(
                        $productId,
                        $item['name'],
                        $item['price_unit'],
                        $companyId,
                        $currencyId,
                        $creatorId,
                        $item['unit'] ?? null,
                    );
                    $productId = $product['id'];
                    $item['name'] = $product['name'];
                    if ($existing !== null) {
                        $this->adjustStock($productId, (float) $item['qty'], $companyId, $creatorId);
                        $affectedProducts[(int) $productId] = true;
                    } else {
                        $this->applyStockIn($productId, (float) $item['qty'], (float) $item['price_unit'], $companyId, $creatorId);
                    }
                }

                $db->createCommand()->insert('purchases_entry_items', [
                    'entry_id' => $entryId,
                    'kind' => $kind,
                    'product_id' => $kind === PurchaseEntryItem::KIND_PRODUCT ? $productId : null,
                    'name' => $item['name'],
                    'unit' => $item['unit'] ?? null,
                    'qty' => $item['qty'],
                    'price_unit' => $item['price_unit'],
                    'subtotal' => $item['subtotal'],
                    'sort' => ++$sort,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
            }

            if ($existing !== null) {
                foreach (array_keys($affectedProducts) as $pid) {
                    $this->recomputeProductCost((int) $pid);
                }
            }

            $assetId = $existingAssetId;
            if ($category === PurchaseEntry::CATEGORY_ASET_TETAP) {
                if ($assetId !== null) {
                    $db->createCommand()->update('assets_assets', [
                        'name' => $assetName,
                        'category_id' => $assetCategory['id'],
                        'partner_id' => $partnerId,
                        'description' => $description !== '' ? $description : null,
                        'acquisition_date' => $date,
                        'acquisition_cost' => $dpp,
                        'useful_life_months' => $usefulLife,
                        'updated_at' => $now,
                    ], ['id' => $assetId])->execute();
                } else {
                    $db->createCommand()->insert('assets_assets', [
                        'name' => $assetName,
                        'code' => $this->nextAssetCode($companyId),
                        'category_id' => $assetCategory['id'],
                        'partner_id' => $partnerId,
                        'company_id' => $companyId,
                        'currency_id' => $currencyId,
                        'state' => 'in_use',
                        'description' => $description !== '' ? $description : null,
                        'acquisition_date' => $date,
                        'acquisition_cost' => $dpp,
                        'salvage_value' => 0,
                        'accumulated_depreciation' => 0,
                        'useful_life_months' => $usefulLife,
                        'creator_id' => $creatorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->execute();
                    $assetId = (int) $db->getLastInsertID();
                }
            } elseif ($assetId !== null) {
                $schema = Yii::$app->db->getTableSchema('assets_assets', true);
                if ($schema !== null && $schema->getColumn('deleted_at') !== null) {
                    $db->createCommand()->update('assets_assets', ['deleted_at' => $now, 'updated_at' => $now], ['id' => $assetId])->execute();
                } else {
                    $db->createCommand()->delete('assets_assets', ['id' => $assetId])->execute();
                }
                $assetId = null;
            }
            $db->createCommand()->update('purchases_entries', [
                'asset_id' => $assetId,
                'updated_at' => $now,
            ], ['id' => $entryId])->execute();

            $moveData = [
                'entry_name' => $entryName,
                'date' => $date,
                'due_date' => $dueDate,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'creator_id' => $creatorId,
                'reference' => $reference !== '' ? $reference : null,
                'description' => $description,
                'dpp' => $dpp,
                'total' => $total,
                'paid' => $paid,
                'payable' => $payable,
                'ppn_amount' => $ppnAmount,
                'vat_account_id' => $vatAccountId,
                'pph23_amount' => $pph23Amount,
                'pph23_account_id' => $pph23AccountId,
                'cash_lines' => $cashLines,
                'debit_account_id' => $category === PurchaseEntry::CATEGORY_BAHAN_BAKU ? $inventoryAccountId : $assetAccountId,
                'payable_account_id' => $payableAccountId,
            ];
            $moveId = $existing !== null ? (int) ($existing['move_id'] ?? 0) : 0;
            $move = $moveId > 0
                ? $this->updatePurchaseMove($moveId, $moveData)
                : $this->createPurchaseMove($moveData);

            $db->createCommand()->update('purchases_entries', [
                'move_id' => $move['move_id'],
                'updated_at' => $now,
            ], ['id' => $entryId])->execute();

            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [
            'id' => $entryId,
            'name' => $entryName,
            'move_id' => $move['move_id'],
            'move_name' => $move['name'],
            'asset_id' => $assetId ?? null,
            'total' => $total,
            'ppn_amount' => $ppnAmount,
            'pph23_amount' => $pph23Amount,
            'paid_amount' => $paid,
            'payable_amount' => $payable,
        ];
    }

    private function resolveCategory($raw): string
    {
        $raw = strtolower(trim((string) $raw));
        if (in_array($raw, ['aset_tetap', 'investasi_aset', 'aset'], true)) {
            return PurchaseEntry::CATEGORY_ASET_TETAP;
        }

        return PurchaseEntry::CATEGORY_BAHAN_BAKU;
    }

    private function resolveCompanyId($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            return (int) $raw;
        }
        $ids = Yii::$app->access?->activeCompanyIds() ?? [];
        if ($ids !== []) {
            return (int) $ids[0];
        }
        $id = (new Query())->from('companies')->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $id ? (int) $id : 1;
    }

    private function resolveCurrencyId(int $companyId, $raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            return (int) $raw;
        }
        $id = (new Query())->from('companies')->select('currency_id')->where(['id' => $companyId])->scalar();

        return $id ? (int) $id : (int) ((new Query())->from('currencies')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 1);
    }

    private function normalizeItems($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $productId = isset($row['product_id']) && $row['product_id'] !== '' ? (int) $row['product_id'] : null;
            $qty = $this->number($row['qty'] ?? 0, 'qty');
            $price = $this->number($row['price_unit'] ?? 0, 'price_unit');
            if ($name === '' && ($productId === null || $productId <= 0)) {
                continue;
            }
            if ($qty <= 0) {
                if ($name === '' && $price == 0.0) {
                    continue;
                }
                throw new ValidationException(['items' => ['Qty produk harus lebih dari nol.']]);
            }
            if ($price < 0) {
                throw new ValidationException(['items' => ['Harga beli tidak boleh negatif.']]);
            }
            $unit = trim((string) ($row['unit'] ?? ''));
            $out[] = [
                'kind' => PurchaseEntryItem::KIND_PRODUCT,
                'product_id' => $productId,
                'name' => $name,
                'unit' => $unit !== '' ? $unit : 'pcs',
                'qty' => round($qty, 4),
                'price_unit' => round($price, 4),
                'subtotal' => round($qty * $price, 4),
            ];
        }

        return $out;
    }

    private function resolveCashLines(array $input, string $cashMode, float $paid): array
    {
        if ($paid <= 0) {
            return [];
        }
        $lines = [];
        if ($cashMode === 'multi') {
            $rows = $input['cash_lines'] ?? [];
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $accountId = isset($row['account_id']) ? (int) $row['account_id'] : 0;
                $amount = $this->number($row['amount'] ?? 0, 'cash_amount');
                if ($accountId <= 0 && $amount <= 0) {
                    continue;
                }
                if ($accountId <= 0) {
                    throw new ValidationException(['cash_lines' => ['Rekening kas/bank belum dipilih.']]);
                }
                if ($amount <= 0) {
                    continue;
                }
                $this->assertCashAccount($accountId);
                $lines[] = ['account_id' => $accountId, 'amount' => round($amount, 4)];
            }
            if ($lines === []) {
                throw new ValidationException(['cash_lines' => ['Tabel multi rekening belum diisi.']]);
            }
            $sum = 0.0;
            foreach ($lines as $line) {
                $sum += $line['amount'];
            }
            if (abs($sum - $paid) > 0.01) {
                throw new ValidationException(['cash_lines' => ['Total multi rekening harus sama dengan uang keluar.']]);
            }
        } else {
            $accountId = isset($input['cash_account_id']) ? (int) $input['cash_account_id'] : 0;
            if ($accountId <= 0) {
                throw new ValidationException(['cash_account_id' => ['Rekening kas/bank wajib dipilih bila ada uang keluar.']]);
            }
            $this->assertCashAccount($accountId);
            $lines[] = ['account_id' => $accountId, 'amount' => round($paid, 4)];
        }

        return $lines;
    }

    private function assertCashAccount(int $accountId): void
    {
        $row = (new Query())->from('accounts_accounts')->select(['id', 'account_type'])->where(['id' => $accountId])->one();
        if (!$row) {
            throw new ValidationException(['cash_account_id' => ['Akun kas/bank tidak ditemukan.']]);
        }
        if ((string) $row['account_type'] !== 'asset_cash') {
            throw new ValidationException(['cash_account_id' => ['Akun yang dipilih bukan akun kas/bank.']]);
        }
    }

    private function inventoryAccountId(): int
    {
        $rows = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'asset_current'])
            ->select(['id', 'code', 'name'])
            ->orderBy(['id' => SORT_ASC])
            ->all();
        foreach ($rows as $row) {
            $code = (string) ($row['code'] ?? '');
            $name = strtolower((string) ($row['name'] ?? ''));
            if ($code === '110100' || str_contains($name, 'stock valuation') || str_contains($name, 'persediaan')) {
                return (int) $row['id'];
            }
        }
        if ($rows !== []) {
            return (int) $rows[0]['id'];
        }
        throw new ValidationException([], 'Akun persediaan belum tersedia di Bagan Akun.');
    }

    private function resolvePayableAccount($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            $id = (int) $raw;
            if (!(new Query())->from('accounts_accounts')->where(['id' => $id])->exists()) {
                throw new ValidationException(['payable_account_id' => ['Akun hutang tidak ditemukan.']]);
            }
            return $id;
        }
        $id = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'liability_payable'])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
        if (!$id) {
            throw new ValidationException([], 'Akun hutang (liability_payable) belum tersedia.');
        }

        return (int) $id;
    }

    /** @return array{0:array<string,mixed>,1:int,2:int} [kategori aset, akun aset, umur bulan] */
    private function resolveAssetSetup(?int $categoryId, ?int $accountId, int $usefulLife): array
    {
        $category = null;
        if ($categoryId !== null && $categoryId > 0) {
            $category = (new Query())->from('assets_categories')->where(['id' => $categoryId, 'deleted_at' => null])->one();
            if (!$category) {
                throw new ValidationException(['asset_category_id' => ['Kategori aset tidak ditemukan.']]);
            }
        } else {
            $category = (new Query())->from('assets_categories')->where(['deleted_at' => null])->orderBy(['id' => SORT_ASC])->one();
            if (!$category) {
                throw new ValidationException(['asset_category_id' => ['Kategori aset belum tersedia.']]);
            }
        }

        $resolvedAccount = $accountId !== null && $accountId > 0 ? $accountId : null;
        if ($resolvedAccount !== null) {
            if (!(new Query())->from('accounts_accounts')->where(['id' => $resolvedAccount])->exists()) {
                throw new ValidationException(['asset_account_id' => ['Akun aset tidak ditemukan.']]);
            }
        } elseif (!empty($category['account_asset_id'])) {
            $resolvedAccount = (int) $category['account_asset_id'];
        } else {
            $rows = (new Query())->from('accounts_accounts')->where(['account_type' => 'asset_fixed'])->select(['id', 'name'])->orderBy(['id' => SORT_ASC])->all();
            foreach ($rows as $row) {
                if (!str_contains(strtolower((string) $row['name']), 'accumulated')) {
                    $resolvedAccount = (int) $row['id'];
                    break;
                }
            }
            if ($resolvedAccount === null) {
                $resolvedAccount = $rows !== [] ? (int) $rows[0]['id'] : null;
            }
        }
        if ($resolvedAccount === null) {
            throw new ValidationException(['asset_account_id' => ['Akun aset tetap belum tersedia di Bagan Akun.']]);
        }

        if ($usefulLife <= 0) {
            $usefulLife = (int) ($category['useful_life_months'] ?? 0);
        }

        return [$category, $resolvedAccount, $usefulLife];
    }

    private function resolveVendor(string $vendorName, bool $saveVendor, int $companyId, ?int $creatorId): ?int
    {
        if ($vendorName === '') {
            return null;
        }
        $id = (new Query())
            ->from('partners_partners')
            ->where(['deleted_at' => null])
            ->andWhere(['name' => $vendorName])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
        if ($id) {
            return (int) $id;
        }
        if (!$saveVendor) {
            return null;
        }

        $partner = new Partner();
        $partner->setAttributes([
            'name' => $vendorName,
            'account_type' => 'individual',
            'company_id' => $companyId,
            'supplier_rank' => 1,
            'is_active' => 1,
            'creator_id' => $creatorId,
        ], false);
        if (!$partner->save(false)) {
            throw new ValidationException($partner->getErrors());
        }

        return (int) $partner->id;
    }

    /** @return array{id:int,name:string,cost:float} */
    private function resolveOrCreateProduct(?int $productId, string $name, float $price, int $companyId, int $currencyId, ?int $creatorId, ?string $unit): array
    {
        if ($productId !== null && $productId > 0) {
            $row = (new Query())->from('products_products')->where(['id' => $productId, 'deleted_at' => null])->select(['id', 'name', 'cost'])->one();
            if (!$row) {
                throw new ValidationException(['items' => ["Produk #{$productId} tidak ditemukan."]]);
            }
            return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'cost' => (float) $row['cost']];
        }

        if ($name === '') {
            throw new ValidationException(['items' => ['Nama produk wajib diisi.']]);
        }

        $row = (new Query())
            ->from('products_products')
            ->where(['deleted_at' => null])
            ->andWhere('LOWER(name) = LOWER(:name)', [':name' => $name])
            ->select(['id', 'name', 'cost'])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($row) {
            return ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'cost' => (float) $row['cost']];
        }

        $uomId = (int) ((new Query())->from('unit_of_measures')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 0);
        $categoryId = (int) ((new Query())->from('products_categories')->select('id')->orderBy(['id' => SORT_ASC])->scalar() ?: 0);
        if ($uomId <= 0 || $categoryId <= 0) {
            throw new ValidationException([], 'UoM/kategori produk default belum tersedia untuk membuat produk baru.');
        }

        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $db->createCommand()->insert('products_products', [
            'type' => 'goods',
            'name' => $name,
            'price' => 0,
            'cost' => round($price, 4),
            'uom_id' => $uomId,
            'uom_po_id' => $uomId,
            'category_id' => $categoryId,
            'company_id' => $companyId,
            'creator_id' => $creatorId,
            'enable_sales' => 1,
            'enable_purchase' => 1,
            'is_storable' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();

        return ['id' => (int) $db->getLastInsertID(), 'name' => $name, 'cost' => round($price, 4)];
    }

    /** Tambah stok di lokasi internal + update HPP rata-rata tertimbang. */
    private function applyStockIn(int $productId, float $qty, float $price, int $companyId, ?int $creatorId): void
    {
        if ($qty <= 0) {
            return;
        }
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');

        $product = (new Query())->from('products_products')->where(['id' => $productId])->select(['id', 'cost'])->one();
        if (!$product) {
            return;
        }

        $internalIds = (new Query())
            ->from('inventories_locations')
            ->where(['type' => 'internal', 'deleted_at' => null])
            ->select('id')
            ->column();
        $oldQty = 0.0;
        if ($internalIds !== []) {
            $oldQty = (float) ((new Query())
                ->from('inventories_product_quantities')
                ->where(['deleted_at' => null, 'product_id' => $productId])
                ->andWhere(['in', 'location_id', $internalIds])
                ->sum('quantity') ?: 0);
        }
        $oldQty = max(0.0, $oldQty);
        $oldCost = (float) $product['cost'];
        $newQty = $oldQty + $qty;
        $newCost = $newQty > 0 ? (($oldQty * $oldCost) + ($qty * $price)) / $newQty : $price;

        $db->createCommand()->update('products_products', [
            'cost' => round($newCost, 4),
            'updated_at' => $now,
        ], ['id' => $productId])->execute();

        $locationId = (new Query())
            ->from('inventories_locations')
            ->where(['type' => 'internal', 'deleted_at' => null])
            ->andWhere(['or', ['company_id' => $companyId], ['company_id' => null]])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
        if (!$locationId) {
            $locationId = $internalIds[0] ?? null;
        }
        if (!$locationId) {
            return;
        }
        $locationId = (int) $locationId;

        $existing = (new Query())
            ->from('inventories_product_quantities')
            ->where([
                'deleted_at' => null,
                'product_id' => $productId,
                'location_id' => $locationId,
                'lot_id' => null,
                'package_id' => null,
            ])
            ->select(['id', 'quantity'])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($existing) {
            $db->createCommand()->update('inventories_product_quantities', [
                'quantity' => round((float) $existing['quantity'] + $qty, 4),
                'updated_at' => $now,
            ], ['id' => (int) $existing['id']])->execute();
        } else {
            $db->createCommand()->insert('inventories_product_quantities', [
                'quantity' => round($qty, 4),
                'reserved_quantity' => 0,
                'incoming_at' => $now,
                'product_id' => $productId,
                'location_id' => $locationId,
                'company_id' => $companyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    /** Sesuaikan qty stok di lokasi internal (delta positif = masuk, negatif = keluar). */
    private function adjustStock(int $productId, float $delta, int $companyId, ?int $creatorId): void
    {
        if (abs($delta) < 0.00001) {
            return;
        }
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $internalIds = (new Query())
            ->from('inventories_locations')
            ->where(['type' => 'internal', 'deleted_at' => null])
            ->select('id')
            ->column();
        $locationId = (new Query())
            ->from('inventories_locations')
            ->where(['type' => 'internal', 'deleted_at' => null])
            ->andWhere(['or', ['company_id' => $companyId], ['company_id' => null]])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
        if (!$locationId) {
            $locationId = $internalIds[0] ?? null;
        }
        if (!$locationId) {
            return;
        }
        $locationId = (int) $locationId;
        $existing = (new Query())
            ->from('inventories_product_quantities')
            ->where([
                'deleted_at' => null,
                'product_id' => $productId,
                'location_id' => $locationId,
                'lot_id' => null,
                'package_id' => null,
            ])
            ->select(['id', 'quantity'])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if ($existing) {
            $db->createCommand()->update('inventories_product_quantities', [
                'quantity' => round((float) $existing['quantity'] + $delta, 4),
                'updated_at' => $now,
            ], ['id' => (int) $existing['id']])->execute();
        } else {
            $db->createCommand()->insert('inventories_product_quantities', [
                'quantity' => round($delta, 4),
                'reserved_quantity' => 0,
                'incoming_at' => $now,
                'product_id' => $productId,
                'location_id' => $locationId,
                'company_id' => $companyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    /** Hitung ulang HPP rata-rata tertimbang dari seluruh pembelian produk (stok keluar tidak mengubah HPP). */
    private function recomputeProductCost(int $productId): void
    {
        $row = (new Query())
            ->from(['i' => 'purchases_entry_items'])
            ->innerJoin(['e' => 'purchases_entries'], 'e.id = i.entry_id')
            ->where(['i.product_id' => $productId, 'i.kind' => PurchaseEntryItem::KIND_PRODUCT, 'e.deleted_at' => null])
            ->select([
                'qty' => 'COALESCE(SUM(i.qty), 0)',
                'cost' => 'COALESCE(SUM(i.qty * i.price_unit), 0)',
            ])
            ->one();
        $qty = (float) ($row['qty'] ?? 0);
        if ($qty <= 0.00001) {
            return;
        }
        Yii::$app->db->createCommand()->update('products_products', [
            'cost' => round((float) ($row['cost'] ?? 0) / $qty, 4),
            'updated_at' => date('Y-m-d H:i:s'),
        ], ['id' => $productId])->execute();
    }

    private function nextAssetCode(int $companyId): string
    {
        $id = SequenceService::next('assets.asset.' . $companyId, null, [
            'name' => 'Aset',
            'prefix' => 'AST-',
            'padding' => 4,
            'initial_from' => [
                'table' => 'assets_assets',
                'column' => 'code',
                'pattern' => '#^AST-(\d+)$#',
            ],
        ]);

        return $id;
    }

    private function buildPurchaseLines(array $d): array
    {
        $lines = [];
        $lines[] = [
            'account_id' => (int) $d['debit_account_id'],
            'debit' => $d['dpp'],
            'credit' => 0.0,
            'name' => $d['description'] !== '' ? $d['description'] : ('Pembelian ' . $d['entry_name']),
            'display_type' => 'product',
            'amount_residual' => 0.0,
            'reconciled' => 0,
        ];
        if ($d['ppn_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['vat_account_id'],
                'debit' => $d['ppn_amount'],
                'credit' => 0.0,
                'name' => 'PPN Masukan ' . $d['entry_name'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
                'reconciled' => 0,
            ];
        }
        foreach ($d['cash_lines'] as $cash) {
            $lines[] = [
                'account_id' => (int) $cash['account_id'],
                'debit' => 0.0,
                'credit' => (float) $cash['amount'],
                'name' => 'Pembayaran ' . $d['entry_name'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
                'reconciled' => 0,
            ];
        }
        if ($d['payable'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['payable_account_id'],
                'debit' => 0.0,
                'credit' => $d['payable'],
                'name' => 'Hutang pembelian ' . $d['entry_name'],
                'display_type' => 'payment_term',
                'amount_residual' => $d['payable'],
                'reconciled' => 0,
            ];
        }
        if ($d['pph23_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['pph23_account_id'],
                'debit' => 0.0,
                'credit' => $d['pph23_amount'],
                'name' => 'PPh 23 dipotong ' . $d['entry_name'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
                'reconciled' => 0,
            ];
        }

        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += $line['debit'];
            $credit += $line['credit'];
        }
        if (abs($debit - $credit) > 0.0001) {
            throw new ValidationException([], 'Jurnal pembelian tidak seimbang.');
        }

        return $lines;
    }

    private function insertPurchaseMoveLines(int $moveId, int $journalId, array $d, array $lines): void
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        foreach ($lines as $line) {
            $balance = round($line['debit'] - $line['credit'], 4);
            $amount = max($line['debit'], $line['credit']);
            $db->createCommand()->insert('accounts_account_move_lines', [
                'move_id' => $moveId,
                'journal_id' => $journalId,
                'company_id' => $d['company_id'],
                'company_currency_id' => $d['currency_id'],
                'currency_id' => $d['currency_id'],
                'account_id' => $line['account_id'],
                'partner_id' => $d['partner_id'],
                'creator_id' => $d['creator_id'],
                'name' => $line['name'],
                'reference' => $d['reference'],
                'parent_state' => 'posted',
                'display_type' => $line['display_type'],
                'date' => $d['date'],
                'quantity' => 1,
                'price_unit' => $amount,
                'price_subtotal' => $amount,
                'price_total' => $amount,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'balance' => $balance,
                'amount_currency' => $balance,
                'amount_residual' => $line['amount_residual'],
                'reconciled' => $line['reconciled'],
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    /** Buat jurnal in_invoice posted + baris kas/bank/hutang. */
    private function createPurchaseMove(array $d): array
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');

        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['type' => 'purchase'])
            ->andWhere(['or', ['company_id' => $d['company_id']], ['company_id' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if (!$journal) {
            $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        }
        if (!$journal) {
            throw new ValidationException([], 'Jurnal pembelian belum tersedia.');
        }
        $journalId = (int) $journal['id'];
        $name = AccountPoster::nextMoveName($journalId, (string) ($journal['code'] ?? 'BILL'), $d['date'], $d['company_id']);
        $lines = $this->buildPurchaseLines($d);
        $paymentState = $d['payable'] > 0.0001 ? 'not_paid' : 'paid';

        $db->createCommand()->insert('accounts_account_moves', [
            'journal_id' => $journalId,
            'company_id' => $d['company_id'],
            'currency_id' => $d['currency_id'],
            'partner_id' => $d['partner_id'],
            'creator_id' => $d['creator_id'],
            'name' => $name,
            'reference' => $d['reference'],
            'invoice_origin' => $d['entry_name'],
            'state' => 'posted',
            'move_type' => 'in_invoice',
            'payment_state' => $paymentState,
            'date' => $d['date'],
            'invoice_date' => $d['date'],
            'invoice_date_due' => $d['due_date'] ?? null,
            'amount_untaxed' => $d['dpp'],
            'amount_tax' => $d['ppn_amount'],
            'amount_total' => $d['total'],
            'amount_residual' => $d['payable'],
            'amount_untaxed_signed' => $d['dpp'],
            'amount_tax_signed' => $d['ppn_amount'],
            'amount_total_signed' => $d['total'],
            'amount_residual_signed' => $d['payable'],
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $moveId = (int) $db->getLastInsertID();
        $this->insertPurchaseMoveLines($moveId, $journalId, $d, $lines);

        return ['move_id' => $moveId, 'name' => $name];
    }

    private function updatePurchaseMove(int $moveId, array $d): array
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            throw new ValidationException([], 'Jurnal pembelian tidak ditemukan.');
        }
        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Jurnal pembelian tidak berstatus posted.');
        }
        $journalId = $move['journal_id'] !== null ? (int) $move['journal_id'] : 0;
        if ($journalId <= 0) {
            $journal = (new Query())
                ->from('accounts_journals')
                ->where(['type' => 'purchase'])
                ->andWhere(['or', ['company_id' => $d['company_id']], ['company_id' => null]])
                ->orderBy(['id' => SORT_ASC])
                ->one();
            if (!$journal) {
                $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
            }
            if (!$journal) {
                throw new ValidationException([], 'Jurnal pembelian belum tersedia.');
            }
            $journalId = (int) $journal['id'];
        }

        $lines = $this->buildPurchaseLines($d);
        $paymentState = $d['payable'] > 0.0001 ? 'not_paid' : 'paid';

        $db->createCommand()->delete('accounts_account_move_lines', ['move_id' => $moveId])->execute();
        $db->createCommand()->update('accounts_account_moves', [
            'journal_id' => $journalId,
            'partner_id' => $d['partner_id'],
            'reference' => $d['reference'],
            'payment_state' => $paymentState,
            'date' => $d['date'],
            'invoice_date' => $d['date'],
            'invoice_date_due' => $d['due_date'] ?? null,
            'amount_untaxed' => $d['dpp'],
            'amount_tax' => $d['ppn_amount'],
            'amount_total' => $d['total'],
            'amount_residual' => $d['payable'],
            'amount_untaxed_signed' => $d['dpp'],
            'amount_tax_signed' => $d['ppn_amount'],
            'amount_total_signed' => $d['total'],
            'amount_residual_signed' => $d['payable'],
            'updated_at' => $now,
        ], ['id' => $moveId])->execute();
        $this->insertPurchaseMoveLines($moveId, $journalId, $d, $lines);

        return ['move_id' => $moveId, 'name' => (string) $move['name']];
    }

    private function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $value = substr($value, 0, 10);
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private function number($value, string $field): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (!is_numeric($value)) {
            throw new ValidationException([$field => ['Nilai harus berupa angka.']]);
        }
        $float = (float) $value;
        if (!is_finite($float)) {
            throw new ValidationException([$field => ['Nilai harus berupa angka.']]);
        }

        return $float;
    }

    private function toBool($value): bool
    {
        return in_array($value, [true, 1, '1', 'true', 'on', 'yes'], true);
    }
}
