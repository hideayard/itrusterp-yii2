<?php

namespace app\controllers\v1;

use Yii;
use yii\db\Query;
use app\components\ApiController;
use app\components\ValidationException;

/**
 * Hapus data dummy transaksi secara massal (SOFT DELETE).
 *
 * Menandai `deleted_at` pada Sales Order, Purchase Order, dan Expenses yang
 * bertanggal SEBELUM `before` (eksklusif). Untuk Sales/Purchase, invoice/bill
 * dan baris jurnal terkait (accounts_account_moves / move_lines) ikut ditandai
 * terhapus agar tidak lagi terhitung di dashboard akuntansi.
 *
 * POST /admin/api/v1/system/purge
 * {
 *   "before": "2026-12-21",
 *   "targets": ["sales_orders", "purchases_orders", "expenses_expenses"],
 *   "execute": false        // false = hanya hitung (preview), true = soft delete
 * }
 */
class PurgeController extends ApiController
{
    /** @var array<string,array{label:string,date:string,datetime:bool,permission:string,pivot:?array}> */
    private const TARGETS = [
        'sales_orders' => [
            'label' => 'Penjualan',
            'date' => 'date_order',
            'datetime' => false,
            'permission' => 'sale_order',
            'pivot' => ['sales_order_invoices', 'order_id', 'move_id'],
        ],
        'purchases_orders' => [
            'label' => 'Pembelian',
            'date' => 'ordered_at',
            'datetime' => true,
            'permission' => 'purchase_purchase::order',
            'pivot' => ['purchases_order_account_moves', 'order_id', 'move_id'],
        ],
        'expenses_expenses' => [
            'label' => 'Pengeluaran',
            'date' => 'date',
            'datetime' => false,
            'permission' => 'expense_expense',
            'pivot' => null,
        ],
    ];

    protected function verbs(): array
    {
        return ['run' => ['POST']];
    }

    public function actionRun()
    {
        $body = $this->jsonBody();

        $before = $this->resolveDate($body['before'] ?? '');
        $execute = (bool) ($body['execute'] ?? false);
        $rawTargets = $body['targets'] ?? [];
        if (!is_array($rawTargets) || $rawTargets === []) {
            throw new ValidationException(['targets' => ['Pilih minimal satu jenis data.']]);
        }

        $keys = array_values(array_unique(array_map('strval', $rawTargets)));
        $unknown = array_diff($keys, array_keys(self::TARGETS));
        if ($unknown !== []) {
            throw new ValidationException(['targets' => ['Jenis data tidak dikenal: ' . implode(', ', $unknown)]]);
        }

        $db = Yii::$app->db;
        foreach ($keys as $key) {
            $cfg = self::TARGETS[$key];

            // Izin mengikuti resource terkait (super_admin selalu boleh).
            if (!Yii::$app->access->can('update_' . $cfg['permission'])) {
                throw new \yii\web\ForbiddenHttpException('This action is unauthorized.');
            }
            if ($db->getTableSchema($key, true)?->getColumn('deleted_at') === null) {
                throw new ValidationException([], "Tabel {$key} belum punya kolom deleted_at. Jalankan migrate-soft-delete.sql.");
            }
        }

        $targets = [];
        $total = 0;
        $documentsTotal = 0;
        $linkedByKey = [];

        foreach ($keys as $key) {
            $cfg = self::TARGETS[$key];
            $cutoff = $cfg['datetime'] ? $before . ' 00:00:00' : $before;

            $count = (int) (new Query())
                ->from($key)
                ->where(['<', $cfg['date'], $cutoff])
                ->andWhere(['deleted_at' => null])
                ->count();

            // Dokumen/jurnal terkait diambil dari SEMUA order yang cocok
            // (termasuk yang sudah di-soft-delete sebelumnya) agar sisa data
            // dummy lama ikut dibersihkan bila proses diulang.
            $moveIds = $this->linkedMoveIds($key, $cutoff);
            $documents = $this->countPendingMoves($moveIds);

            $targets[] = [
                'key' => $key,
                'label' => $cfg['label'],
                'date_column' => $cfg['date'],
                'count' => $count,
                'documents' => $documents,
            ];
            $total += $count;
            $documentsTotal += $documents;
            $linkedByKey[$key] = $moveIds;
        }

        if ($execute && ($total > 0 || $documentsTotal > 0)) {
            $now = gmdate('Y-m-d H:i:s');
            $transaction = $db->beginTransaction();
            try {
                foreach ($keys as $key) {
                    $cfg = self::TARGETS[$key];
                    $cutoff = $cfg['datetime'] ? $before . ' 00:00:00' : $before;
                    $db->createCommand()->update(
                        $key,
                        ['deleted_at' => $now],
                        ['and', ['<', $cfg['date'], $cutoff], ['deleted_at' => null]]
                    )->execute();
                }

                $allMoves = [];
                foreach ($linkedByKey as $ids) {
                    foreach ($ids as $id) {
                        $allMoves[$id] = true;
                    }
                }
                $this->softDeleteMoves(array_keys($allMoves), $now);

                $transaction->commit();
            } catch (\Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }
        }

        $message = $execute
            ? "{$total} transaksi ditandai terhapus (soft delete)" . ($documentsTotal > 0 ? ", termasuk {$documentsTotal} dokumen/jurnal terkait." : '.')
            : "{$total} transaksi akan terhapus" . ($documentsTotal > 0 ? " beserta {$documentsTotal} dokumen/jurnal terkait." : '.');

        return [
            'data' => [
                'before' => $before,
                'execute' => $execute,
                'targets' => $targets,
                'total' => $total,
                'documents_total' => $documentsTotal,
            ],
            'message' => $message,
        ];
    }

    /**
     * ID jurnal (accounts_account_moves) yang terkait order sebelum `cutoff`.
     * Termasuk jurnal pembayaran yang terkait invoice order tsb.
     *
     * @return int[]
     */
    private function linkedMoveIds(string $key, string $cutoff): array
    {
        $cfg = self::TARGETS[$key];
        if (($cfg['pivot'] ?? null) === null) {
            return [];
        }

        $orderIds = (new Query())
            ->from($key)
            ->select('id')
            ->where(['<', $cfg['date'], $cutoff])
            ->column();

        if ($orderIds === []) {
            return [];
        }

        [$pivot, $orderColumn, $moveColumn] = $cfg['pivot'];
        if (!Yii::$app->db->getTableSchema($pivot, true)) {
            return [];
        }

        $moves = (new Query())
            ->from($pivot)
            ->select($moveColumn)
            ->where([$orderColumn => $orderIds])
            ->column();
        $moves = array_map('intval', $moves);
        if ($moves === []) {
            return [];
        }

        // Ikutkan jurnal pembayaran yang terhubung ke invoice order ini.
        for ($i = 0; $i < 2; $i++) {
            $paymentIds = (new Query())
                ->from('accounts_accounts_move_payment')
                ->select('payment_id')
                ->where(['invoice_id' => $moves])
                ->column();
            if ($paymentIds === []) {
                break;
            }
            $payMoves = (new Query())
                ->from('accounts_account_payments')
                ->select('move_id')
                ->where(['id' => $paymentIds])
                ->column();
            $payMoves = array_map('intval', $payMoves);
            $merged = array_values(array_unique(array_merge($moves, $payMoves)));
            if (count($merged) === count($moves)) {
                break;
            }
            $moves = $merged;
        }

        return array_values(array_unique($moves));
    }

    private function countPendingMoves(array $moveIds): int
    {
        if ($moveIds === []) {
            return 0;
        }
        $query = (new Query())->from('accounts_account_moves')->where(['id' => $moveIds]);
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $query->andWhere(['deleted_at' => null]);
        }

        return (int) $query->count();
    }

    private function softDeleteMoves(array $moveIds, string $now): void
    {
        if ($moveIds === []) {
            return;
        }
        $db = Yii::$app->db;
        if ($this->hasColumn('accounts_account_moves', 'deleted_at')) {
            $db->createCommand()->update(
                'accounts_account_moves',
                ['deleted_at' => $now],
                ['and', ['id' => $moveIds], ['deleted_at' => null]]
            )->execute();
        }
        if ($this->hasColumn('accounts_account_move_lines', 'deleted_at')) {
            $db->createCommand()->update(
                'accounts_account_move_lines',
                ['deleted_at' => $now],
                ['and', ['move_id' => $moveIds], ['deleted_at' => null]]
            )->execute();
        }
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            return Yii::$app->db->getTableSchema($table, true)?->getColumn($column) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function resolveDate($value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new ValidationException(['before' => ['Tanggal wajib diisi.']]);
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $value);
        if (!$dt || $dt->format('Y-m-d') !== $value) {
            throw new ValidationException(['before' => ['Tanggal harus berformat YYYY-MM-DD.']]);
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private function jsonBody(): array
    {
        $raw = Yii::$app->request->getRawBody();
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : (array) Yii::$app->request->post();
    }
}
