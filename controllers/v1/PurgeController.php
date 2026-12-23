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
 * bertanggal SEBELUM `before` (eksklusif). Data tetap ada di DB dan bisa
 * dipulihkan lewat endpoint /restore masing-masing resource.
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
    /** @var array<string,array{label:string,date:string,datetime:bool,permission:string}> */
    private const TARGETS = [
        'sales_orders' => [
            'label' => 'Penjualan',
            'date' => 'date_order',
            'datetime' => false,
            'permission' => 'sale_order',
        ],
        'purchases_orders' => [
            'label' => 'Pembelian',
            'date' => 'ordered_at',
            'datetime' => true,
            'permission' => 'purchase_purchase::order',
        ],
        'expenses_expenses' => [
            'label' => 'Pengeluaran',
            'date' => 'date',
            'datetime' => false,
            'permission' => 'expense_expense',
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

        foreach ($keys as $key) {
            $cfg = self::TARGETS[$key];
            $cutoff = $cfg['datetime'] ? $before . ' 00:00:00' : $before;

            $query = (new Query())
                ->from($key)
                ->where(['<', $cfg['date'], $cutoff])
                ->andWhere(['deleted_at' => null]);
            $count = (int) $query->count();
            $targets[] = [
                'key' => $key,
                'label' => $cfg['label'],
                'date_column' => $cfg['date'],
                'count' => $count,
            ];
            $total += $count;
        }

        if ($execute && $total > 0) {
            $transaction = $db->beginTransaction();
            try {
                foreach ($keys as $key) {
                    $cfg = self::TARGETS[$key];
                    $cutoff = $cfg['datetime'] ? $before . ' 00:00:00' : $before;
                    $db->createCommand()->update(
                        $key,
                        ['deleted_at' => gmdate('Y-m-d H:i:s')],
                        ['and', ['<', $cfg['date'], $cutoff], ['deleted_at' => null]]
                    )->execute();
                }
                $transaction->commit();
            } catch (\Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }
        }

        return [
            'data' => [
                'before' => $before,
                'execute' => $execute,
                'targets' => $targets,
                'total' => $total,
            ],
            'message' => $execute
                ? "{$total} data ditandai terhapus (soft delete)."
                : "{$total} data akan terhapus.",
        ];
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
