<?php

namespace app\components;

use Yii;
use yii\db\Query;
use app\models\Partner;
use app\models\SalesEntry;
use app\models\SalesEntryItem;

/**
 * Mesin alur "Penjualan langsung" (tiruan /pemasukan di referensi finansial).
 *
 * Membuat:
 *  - sales_entries + sales_entry_items
 *  - jurnal out_invoice posted: Dr Kas/Bank + Dr Piutang + Dr Beban Marketplace,
 *    Cr Pendapatan; plus Dr HPP / Cr Persediaan untuk produk stok
 *  - stok produk berkurang (HPP memakai nilai modal per item)
 *  - customer baru bila diminta
 *
 * Piutang tersimpan sebagai baris payment_term sehingga bisa ditagih/dibayar
 * lewat Accounting → Documents (Faktur Penjualan).
 */
class SalesEntryService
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
            ->from('sales_entries')
            ->where(['id' => $id, 'deleted_at' => null])
            ->select(['id', 'move_id', 'receivable_amount'])
            ->one();
        if (!$entry) {
            throw new \yii\web\NotFoundHttpException('Resource not found.');
        }

        return MoveEditGuard::reason((int) ($entry['move_id'] ?? 0), (float) ($entry['receivable_amount'] ?? 0));
    }

    private function save(?int $id, array $input): array
    {
        $existing = null;
        if ($id !== null) {
            $existing = (new Query())->from('sales_entries')->where(['id' => $id, 'deleted_at' => null])->one();
            if (!$existing) {
                throw new \yii\web\NotFoundHttpException('Resource not found.');
            }
            $reason = $this->editBlockReason($id);
            if ($reason !== null) {
                throw new ValidationException([], $reason);
            }
        }

        $date = $this->normalizeDate((string) ($input['date'] ?? '')) ?? date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new ValidationException(['date' => ['Tanggal penjualan tidak boleh di masa depan.']]);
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

        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '') {
            throw new ValidationException(['description' => ['Keterangan penjualan wajib diisi.']]);
        }
        $customerName = trim((string) ($input['customer_name'] ?? ''));
        $saveCustomer = $this->toBool($input['save_customer'] ?? false);
        $dueDate = $this->normalizeDate((string) ($input['due_date'] ?? ''));

        $discount = $this->number($input['discount'] ?? 0, 'discount');
        $shipping = $this->number($input['shipping'] ?? 0, 'shipping');
        $transactionFee = $this->number($input['transaction_fee'] ?? 0, 'transaction_fee');
        $marketplaceFee = $this->number($input['marketplace_fee'] ?? 0, 'marketplace_fee');
        $ppnPersen = $this->number($input['ppn_persen'] ?? 0, 'ppn_persen');
        $pph22Persen = $this->number($input['pph22_persen'] ?? 0, 'pph22_persen');
        $pph23Persen = $this->number($input['pph23_persen'] ?? 0, 'pph23_persen');
        foreach ([
            'discount' => $discount,
            'shipping' => $shipping,
            'transaction_fee' => $transactionFee,
            'marketplace_fee' => $marketplaceFee,
            'ppn_persen' => $ppnPersen,
            'pph22_persen' => $pph22Persen,
            'pph23_persen' => $pph23Persen,
        ] as $field => $value) {
            if ($value < 0) {
                throw new ValidationException([$field => ['Nilai penyesuaian/pajak tidak boleh negatif.']]);
            }
        }
        $ppnBulat = array_key_exists('ppn_bulat', $input) ? $this->toBool($input['ppn_bulat']) : true;

        $items = $this->normalizeItems($input['items'] ?? []);
        if ($items === []) {
            throw new ValidationException(['items' => ['Rincian penjualan minimal berisi satu item.']]);
        }

        $grossSales = 0.0;
        foreach ($items as $item) {
            $grossSales += $item['subtotal'];
        }
        $grossSales = round($grossSales, 4);
        if ($discount > $grossSales + 0.0001) {
            throw new ValidationException(['discount' => ['Diskon melebihi total penjualan.']]);
        }
        $dpp = round(max(0.0, $grossSales - $discount + $shipping + $transactionFee), 4);
        if ($dpp <= 0) {
            throw new ValidationException(['total' => ['Total penjualan harus lebih dari nol.']]);
        }
        $tax = TaxCalculator::forSale($dpp, $ppnPersen, $ppnBulat, $pph22Persen, $pph23Persen);
        $ppnAmount = $tax['ppn'];
        $pph22Amount = $tax['pph22'];
        $pph23Amount = $tax['pph23'];
        $total = $tax['total'];
        $grossDue = $tax['gross_due'];
        if ($marketplaceFee > $total + 0.0001) {
            throw new ValidationException(['marketplace_fee' => ['Potongan marketplace melebihi total penjualan.']]);
        }

        $paid = $this->number($input['paid_amount'] ?? 0, 'paid_amount');
        if ($paid < 0) {
            throw new ValidationException(['paid_amount' => ['Uang masuk tidak boleh negatif.']]);
        }
        if ($paid > $grossDue + 0.0001) {
            throw new ValidationException(['paid_amount' => ['Uang masuk melebihi jumlah yang harus dibayar pelanggan.']]);
        }
        $paid = round($paid, 4);

        $netSettle = round(max(0.0, $grossDue - $marketplaceFee), 4);
        $ratio = $grossDue > 0 ? min(1.0, $paid / $grossDue) : 0.0;
        $cashReceived = round($netSettle * $ratio, 4);
        $receivable = round(max(0.0, $netSettle - $cashReceived), 4);

        $cashAccountId = null;
        if ($cashReceived > 0.0001) {
            $cashAccountId = isset($input['cash_account_id']) ? (int) $input['cash_account_id'] : 0;
            if ($cashAccountId <= 0) {
                throw new ValidationException(['cash_account_id' => ['Rekening kas/bank wajib dipilih bila ada uang masuk.']]);
            }
            $this->assertCashAccount($cashAccountId);
        }

        $receivableAccountId = null;
        if ($receivable > 0.0001) {
            $receivableAccountId = $this->resolveReceivableAccount($input['receivable_account_id'] ?? null);
        }

        $revenueAccountId = $this->resolveRevenueAccount();
        $cogsAccountId = $this->resolveCogsAccount();
        $inventoryAccountId = $this->resolveInventoryAccount();
        $marketplaceAccountId = $marketplaceFee > 0.0001 ? $this->resolveMarketplaceAccount() : null;
        $vatOutAccountId = $ppnAmount > 0.0001 ? TaxAccounts::outputVat() : null;
        $pph22AccountId = $pph22Amount > 0.0001 ? TaxAccounts::prepaidPph22() : null;
        $pph23AccountId = $pph23Amount > 0.0001 ? TaxAccounts::prepaidPph23() : null;

        $hppTotal = 0.0;
        foreach ($items as $item) {
            $hppTotal += $item['hpp_subtotal'];
        }
        $hppTotal = round($hppTotal, 4);
        $grossProfit = round($dpp - $hppTotal, 4);

        $entryName = $existing !== null ? (string) $existing['name'] : SequenceService::next('sales.entry.' . $companyId, null, [
            'name' => 'Penjualan',
            'prefix' => 'PJ/%(year)/',
            'padding' => 5,
            'initial_from' => [
                'table' => 'sales_entries',
                'column' => 'name',
                'pattern' => '#^PJ/\d{4}/(\d+)$#',
            ],
        ], $date);

        $db = Yii::$app->db;
        $transaction = $db->beginTransaction();
        try {
            $partnerId = $this->resolveCustomer($customerName, $saveCustomer, $companyId, $creatorId);
            $row = [
                'name' => $entryName,
                'date' => $date,
                'partner_id' => $partnerId,
                'customer_name' => $customerName !== '' ? $customerName : null,
                'description' => $description,
                'due_date' => $dueDate,
                'gross_sales' => $grossSales,
                'discount' => round($discount, 4),
                'shipping' => round($shipping, 4),
                'transaction_fee' => round($transactionFee, 4),
                'marketplace_fee' => round($marketplaceFee, 4),
                'ppn_persen' => round($ppnPersen, 4),
                'ppn_bulat' => $ppnBulat ? 1 : 0,
                'ppn_amount' => $ppnAmount,
                'pph22_persen' => round($pph22Persen, 4),
                'pph22_amount' => $pph22Amount,
                'pph23_persen' => round($pph23Persen, 4),
                'pph23_amount' => $pph23Amount,
                'total' => $total,
                'paid_amount' => $paid,
                'cash_received' => $cashReceived,
                'receivable_amount' => $receivable,
                'hpp_total' => $hppTotal,
                'gross_profit' => $grossProfit,
                'cash_account_id' => $cashAccountId,
                'receivable_account_id' => $receivableAccountId,
                'revenue_account_id' => $revenueAccountId,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'creator_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($existing !== null) {
                $entryId = (int) $existing['id'];
                $oldItems = (new Query())
                    ->from('sales_entry_items')
                    ->where(['entry_id' => $entryId])
                    ->select(['product_id', 'qty'])
                    ->all();
                foreach ($oldItems as $oldItem) {
                    if (!empty($oldItem['product_id']) && (float) $oldItem['qty'] > 0) {
                        $this->applyStockDelta((int) $oldItem['product_id'], (float) $oldItem['qty'], $companyId);
                    }
                }
                $db->createCommand()->delete('sales_entry_items', ['entry_id' => $entryId])->execute();
                unset($row['name'], $row['company_id'], $row['currency_id'], $row['creator_id'], $row['created_at']);
                $db->createCommand()->update('sales_entries', $row, ['id' => $entryId])->execute();
            } else {
                $db->createCommand()->insert('sales_entries', $row)->execute();
                $entryId = (int) $db->getLastInsertID();
            }

            $sort = 0;
            foreach ($items as $item) {
                if (!empty($item['product_id']) && (float) $item['qty'] > 0) {
                    $this->applyStockDelta((int) $item['product_id'], -(float) $item['qty'], $companyId);
                }
                $db->createCommand()->insert('sales_entry_items', [
                    'entry_id' => $entryId,
                    'product_id' => !empty($item['product_id']) ? (int) $item['product_id'] : null,
                    'name' => $item['name'],
                    'qty' => $item['qty'],
                    'price_unit' => $item['price_unit'],
                    'hpp_unit' => $item['hpp_unit'],
                    'discount' => $item['discount'],
                    'subtotal' => $item['subtotal'],
                    'hpp_subtotal' => $item['hpp_subtotal'],
                    'sort' => ++$sort,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->execute();
            }

            $moveData = [
                'entry_name' => $entryName,
                'date' => $date,
                'due_date' => $dueDate,
                'company_id' => $companyId,
                'currency_id' => $currencyId,
                'partner_id' => $partnerId,
                'creator_id' => $creatorId,
                'description' => $description,
                'dpp' => $dpp,
                'total' => $total,
                'cash_received' => $cashReceived,
                'receivable' => $receivable,
                'marketplace_fee' => round($marketplaceFee, 4),
                'ppn_amount' => $ppnAmount,
                'vat_account_id' => $vatOutAccountId,
                'pph22_amount' => $pph22Amount,
                'pph22_account_id' => $pph22AccountId,
                'pph23_amount' => $pph23Amount,
                'pph23_account_id' => $pph23AccountId,
                'hpp_total' => $hppTotal,
                'cash_account_id' => $cashAccountId,
                'receivable_account_id' => $receivableAccountId,
                'revenue_account_id' => $revenueAccountId,
                'cogs_account_id' => $cogsAccountId,
                'inventory_account_id' => $inventoryAccountId,
                'marketplace_account_id' => $marketplaceAccountId,
            ];
            $moveId = $existing !== null ? (int) ($existing['move_id'] ?? 0) : 0;
            $move = $moveId > 0
                ? $this->updateSaleMove($moveId, $moveData)
                : $this->createSaleMove($moveData);

            $db->createCommand()->update('sales_entries', [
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
            'total' => $total,
            'paid_amount' => $paid,
            'cash_received' => $cashReceived,
            'receivable_amount' => $receivable,
            'ppn_amount' => $ppnAmount,
            'pph22_amount' => $pph22Amount,
            'pph23_amount' => $pph23Amount,
            'hpp_total' => $hppTotal,
        ];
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
            $productId = isset($row['product_id']) && $row['product_id'] !== '' ? (int) $row['product_id'] : null;
            $name = trim((string) ($row['name'] ?? ''));
            if ($productId === null && $name === '') {
                continue;
            }

            $product = null;
            if ($productId !== null && $productId > 0) {
                $product = (new Query())
                    ->from('products_products')
                    ->where(['id' => $productId, 'deleted_at' => null])
                    ->select(['id', 'name', 'price', 'cost'])
                    ->one();
                if (!$product) {
                    throw new ValidationException(['items' => ["Produk #{$productId} tidak ditemukan."]]);
                }
                if ($name === '') {
                    $name = (string) $product['name'];
                }
            } else {
                $productId = null;
            }

            $qty = $this->number($row['qty'] ?? 1, 'qty');
            if ($qty <= 0) {
                throw new ValidationException(['items' => ['Qty item harus lebih dari nol.']]);
            }

            $hasPrice = array_key_exists('price_unit', $row) && $row['price_unit'] !== '' && $row['price_unit'] !== null;
            $price = $this->number($hasPrice ? $row['price_unit'] : ($product['price'] ?? 0), 'price_unit');
            if ($price < 0) {
                throw new ValidationException(['items' => ['Harga jual tidak boleh negatif.']]);
            }

            $discount = $this->number($row['discount'] ?? 0, 'item_discount');
            if ($discount < 0) {
                throw new ValidationException(['items' => ['Diskon item tidak boleh negatif.']]);
            }
            $gross = round($qty * $price, 4);
            if ($discount > $gross + 0.0001) {
                throw new ValidationException(['items' => ['Diskon item melebihi subtotal bruto.']]);
            }

            $hpp = 0.0;
            if ($productId !== null) {
                $hasHpp = array_key_exists('hpp_unit', $row) && $row['hpp_unit'] !== '' && $row['hpp_unit'] !== null;
                $hpp = $this->number($hasHpp ? $row['hpp_unit'] : ($product['cost'] ?? 0), 'hpp_unit');
                if ($hpp < 0) {
                    throw new ValidationException(['items' => ['HPP tidak boleh negatif.']]);
                }
            }

            $subtotal = round(max(0.0, $gross - $discount), 4);
            $out[] = [
                'product_id' => $productId,
                'name' => $name,
                'qty' => round($qty, 4),
                'price_unit' => round($price, 4),
                'hpp_unit' => round($hpp, 4),
                'discount' => round($discount, 4),
                'subtotal' => $subtotal,
                'hpp_subtotal' => round($hpp * $qty, 4),
            ];
        }

        return $out;
    }

    private function resolveCustomer(string $customerName, bool $saveCustomer, int $companyId, ?int $creatorId): ?int
    {
        if ($customerName === '') {
            return null;
        }
        $id = (new Query())
            ->from('partners_partners')
            ->where(['deleted_at' => null])
            ->andWhere(['name' => $customerName])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
        if ($id) {
            return (int) $id;
        }
        if (!$saveCustomer) {
            return null;
        }

        $partner = new Partner();
        $partner->setAttributes([
            'name' => $customerName,
            'account_type' => 'individual',
            'company_id' => $companyId,
            'customer_rank' => 1,
            'is_active' => 1,
            'creator_id' => $creatorId,
        ], false);
        if (!$partner->save(false)) {
            throw new ValidationException($partner->getErrors());
        }

        return (int) $partner->id;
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

    private function resolveReceivableAccount($raw): int
    {
        if ($raw !== null && $raw !== '' && (int) $raw > 0) {
            $id = (int) $raw;
            if (!(new Query())->from('accounts_accounts')->where(['id' => $id])->exists()) {
                throw new ValidationException(['receivable_account_id' => ['Akun piutang tidak ditemukan.']]);
            }
            return $id;
        }
        $id = (new Query())
            ->from('accounts_accounts')
            ->where(['account_type' => 'asset_receivable'])
            ->select('id')
            ->orderBy(['reconcile' => SORT_DESC, 'id' => SORT_ASC])
            ->scalar();

        return $id ? (int) $id : $this->firstAccountByType(['asset_receivable', 'asset_current'], 'Akun piutang');
    }

    private function resolveRevenueAccount(): int
    {
        $rows = (new Query())->from('accounts_accounts')->where(['account_type' => 'income'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
        foreach ($rows as $row) {
            if (($row['code'] ?? '') === '400000' || stripos((string) $row['name'], 'sales') !== false) {
                return (int) $row['id'];
            }
        }

        return $rows !== [] ? (int) $rows[0]['id'] : $this->firstAccountByType(['income', 'income_other'], 'Akun pendapatan');
    }

    private function resolveCogsAccount(): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['account_type' => 'expense_direct_cost'])->select('id')->orderBy(['id' => SORT_ASC])->scalar();

        return $id ? (int) $id : $this->firstAccountByType(['expense'], 'Akun HPP');
    }

    private function resolveInventoryAccount(): int
    {
        $rows = (new Query())->from('accounts_accounts')->where(['account_type' => 'asset_current'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
        foreach ($rows as $row) {
            $name = strtolower((string) ($row['name'] ?? ''));
            if (($row['code'] ?? '') === '110100' || str_contains($name, 'stock valuation') || str_contains($name, 'persediaan')) {
                return (int) $row['id'];
            }
        }

        return $rows !== [] ? (int) $rows[0]['id'] : $this->firstAccountByType(['asset_current'], 'Akun persediaan');
    }

    private function resolveMarketplaceAccount(): int
    {
        $rows = (new Query())->from('accounts_accounts')->where(['account_type' => 'expense'])->select(['id', 'code', 'name'])->orderBy(['id' => SORT_ASC])->all();
        foreach ($rows as $row) {
            $name = strtolower((string) ($row['name'] ?? ''));
            if (($row['code'] ?? '') === '600000' || str_contains($name, 'administrasi') || str_contains($name, 'marketplace')) {
                return (int) $row['id'];
            }
        }

        return $rows !== [] ? (int) $rows[0]['id'] : $this->firstAccountByType(['expense'], 'Akun beban');
    }

    private function firstAccountByType(array $types, string $label): int
    {
        $id = (new Query())->from('accounts_accounts')->where(['in', 'account_type', $types])->select('id')->orderBy(['id' => SORT_ASC])->scalar();
        if (!$id) {
            throw new ValidationException([], $label . ' belum tersedia di Bagan Akun.');
        }

        return (int) $id;
    }

    private function applyStockDelta(int $productId, float $delta, int $companyId): void
    {
        if (abs($delta) < 0.00001) {
            return;
        }
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');

        $locationId = (new Query())
            ->from('inventories_locations')
            ->where(['type' => 'internal', 'deleted_at' => null])
            ->andWhere(['or', ['company_id' => $companyId], ['company_id' => null]])
            ->select('id')
            ->orderBy(['id' => SORT_ASC])
            ->scalar();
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
                'creator_id' => Yii::$app->access?->currentUserId(),
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    private function buildSaleLines(array $d): array
    {
        $lines = [];
        if ($d['cash_received'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['cash_account_id'],
                'debit' => $d['cash_received'],
                'credit' => 0.0,
                'name' => 'Kas masuk ' . $d['entry_name'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
            ];
        }
        if ($d['receivable'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['receivable_account_id'],
                'debit' => $d['receivable'],
                'credit' => 0.0,
                'name' => 'Piutang ' . $d['entry_name'],
                'display_type' => 'payment_term',
                'amount_residual' => $d['receivable'],
            ];
        }
        if ($d['pph22_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['pph22_account_id'],
                'debit' => $d['pph22_amount'],
                'credit' => 0.0,
                'name' => 'PPh 22 dipungut pelanggan ' . $d['entry_name'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
            ];
        }
        if ($d['pph23_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['pph23_account_id'],
                'debit' => $d['pph23_amount'],
                'credit' => 0.0,
                'name' => 'PPh 23 dipotong pelanggan ' . $d['entry_name'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
            ];
        }
        if ($d['marketplace_fee'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['marketplace_account_id'],
                'debit' => $d['marketplace_fee'],
                'credit' => 0.0,
                'name' => 'Potongan marketplace ' . $d['entry_name'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
            ];
        }
        $lines[] = [
            'account_id' => (int) $d['revenue_account_id'],
            'debit' => 0.0,
            'credit' => $d['dpp'],
            'name' => $d['description'],
            'display_type' => 'product',
            'amount_residual' => 0.0,
        ];
        if ($d['ppn_amount'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['vat_account_id'],
                'debit' => 0.0,
                'credit' => $d['ppn_amount'],
                'name' => 'PPN Keluaran ' . $d['entry_name'],
                'display_type' => 'tax',
                'amount_residual' => 0.0,
            ];
        }
        if ($d['hpp_total'] > 0.0001) {
            $lines[] = [
                'account_id' => (int) $d['cogs_account_id'],
                'debit' => $d['hpp_total'],
                'credit' => 0.0,
                'name' => 'HPP ' . $d['entry_name'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
            ];
            $lines[] = [
                'account_id' => (int) $d['inventory_account_id'],
                'debit' => 0.0,
                'credit' => $d['hpp_total'],
                'name' => 'Persediaan keluar ' . $d['entry_name'],
                'display_type' => 'product',
                'amount_residual' => 0.0,
            ];
        }

        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += $line['debit'];
            $credit += $line['credit'];
        }
        if (abs($debit - $credit) > 0.0001) {
            throw new ValidationException([], 'Jurnal penjualan tidak seimbang.');
        }

        return $lines;
    }

    private function insertSaleMoveLines(int $moveId, int $journalId, array $d, array $lines): void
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
                'reference' => $d['entry_name'],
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
                'reconciled' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute();
        }
    }

    private function createSaleMove(array $d): array
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');

        $journal = (new Query())
            ->from('accounts_journals')
            ->where(['type' => 'sale'])
            ->andWhere(['or', ['company_id' => $d['company_id']], ['company_id' => null]])
            ->orderBy(['id' => SORT_ASC])
            ->one();
        if (!$journal) {
            $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
        }
        if (!$journal) {
            throw new ValidationException([], 'Jurnal penjualan belum tersedia.');
        }
        $journalId = (int) $journal['id'];
        $name = AccountPoster::nextMoveName($journalId, (string) ($journal['code'] ?? 'INV'), $d['date'], $d['company_id']);
        $lines = $this->buildSaleLines($d);
        $paymentState = $d['receivable'] > 0.0001 ? 'not_paid' : 'paid';

        $db->createCommand()->insert('accounts_account_moves', [
            'journal_id' => $journalId,
            'company_id' => $d['company_id'],
            'currency_id' => $d['currency_id'],
            'partner_id' => $d['partner_id'],
            'creator_id' => $d['creator_id'],
            'name' => $name,
            'reference' => $d['entry_name'],
            'invoice_origin' => $d['entry_name'],
            'state' => 'posted',
            'move_type' => 'out_invoice',
            'payment_state' => $paymentState,
            'date' => $d['date'],
            'invoice_date' => $d['date'],
            'invoice_date_due' => $d['due_date'],
            'amount_untaxed' => $d['dpp'],
            'amount_tax' => $d['ppn_amount'],
            'amount_total' => $d['total'],
            'amount_residual' => $d['receivable'],
            'amount_untaxed_signed' => $d['dpp'],
            'amount_tax_signed' => $d['ppn_amount'],
            'amount_total_signed' => $d['total'],
            'amount_residual_signed' => $d['receivable'],
            'created_at' => $now,
            'updated_at' => $now,
        ])->execute();
        $moveId = (int) $db->getLastInsertID();
        $this->insertSaleMoveLines($moveId, $journalId, $d, $lines);

        return ['move_id' => $moveId, 'name' => $name];
    }

    private function updateSaleMove(int $moveId, array $d): array
    {
        $db = Yii::$app->db;
        $now = date('Y-m-d H:i:s');
        $move = (new Query())->from('accounts_account_moves')->where(['id' => $moveId])->one();
        if (!$move) {
            throw new ValidationException([], 'Jurnal penjualan tidak ditemukan.');
        }
        if ((string) $move['state'] !== 'posted') {
            throw new ValidationException([], 'Jurnal penjualan tidak berstatus posted.');
        }
        $journalId = $move['journal_id'] !== null ? (int) $move['journal_id'] : 0;
        if ($journalId <= 0) {
            $journal = (new Query())
                ->from('accounts_journals')
                ->where(['type' => 'sale'])
                ->andWhere(['or', ['company_id' => $d['company_id']], ['company_id' => null]])
                ->orderBy(['id' => SORT_ASC])
                ->one();
            if (!$journal) {
                $journal = (new Query())->from('accounts_journals')->where(['type' => 'general'])->orderBy(['id' => SORT_ASC])->one();
            }
            if (!$journal) {
                throw new ValidationException([], 'Jurnal penjualan belum tersedia.');
            }
            $journalId = (int) $journal['id'];
        }

        $lines = $this->buildSaleLines($d);
        $paymentState = $d['receivable'] > 0.0001 ? 'not_paid' : 'paid';

        $db->createCommand()->delete('accounts_account_move_lines', ['move_id' => $moveId])->execute();
        $db->createCommand()->update('accounts_account_moves', [
            'journal_id' => $journalId,
            'partner_id' => $d['partner_id'],
            'payment_state' => $paymentState,
            'date' => $d['date'],
            'invoice_date' => $d['date'],
            'invoice_date_due' => $d['due_date'],
            'amount_untaxed' => $d['dpp'],
            'amount_tax' => $d['ppn_amount'],
            'amount_total' => $d['total'],
            'amount_residual' => $d['receivable'],
            'amount_untaxed_signed' => $d['dpp'],
            'amount_tax_signed' => $d['ppn_amount'],
            'amount_total_signed' => $d['total'],
            'amount_residual_signed' => $d['receivable'],
            'updated_at' => $now,
        ], ['id' => $moveId])->execute();
        $this->insertSaleMoveLines($moveId, $journalId, $d, $lines);

        return ['move_id' => $moveId, 'name' => (string) $move['name']];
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
