<?php
/**
 * Uji: model Expense (kode terbaru) + tabel expenses TANPA kolom baru.
 * Meniru ResourceController::actionCreate (parseBody → setAttribute → validate → save).
 *
 *   php tests/expense-legacy-schema-check.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

new yii\console\Application(require __DIR__ . '/../config/console.php');

use app\models\Expense;

$model = new Expense();

// Payload seperti yang dikirim form /expenses/new (actual_amount selalu ikut).
$body = [
    'name' => 'Uji skema lama',
    'description' => null,
    'category_id' => null,
    'employee_id' => null,
    'company_id' => null,
    'currency_id' => null,
    'account_id' => null,
    'journal_id' => null,
    'payment_mode' => 'own_account',
    'date' => '2026-12-09',
    'amount' => 150000,
    'actual_amount' => null,
    'receipt_reference' => null,
    'notes' => null,
];

$writable = $model::writableAttributes();
echo "writable: " . implode(', ', $writable) . "\n";
assert(!in_array('actual_amount', $writable, true), 'actual_amount seharusnya disaring (kolom belum ada)');

// Tiru parseBody + loadAttributes
foreach ($body as $k => $v) {
    if (in_array($k, $writable, true)) {
        $model->setAttribute($k, $v);
    }
}

// Tiru validateModel + save
assert($model->validate(), 'validasi gagal: ' . json_encode($model->getErrors()));

$ok = $model->save(false);
assert($ok, 'save gagal');
echo "tersimpan id={$model->id} reference={$model->reference} amount={$model->amount}\n";

// Pastikan record benar-benar ada dan field lama utuh.
$row = (new yii\db\Query())->from('expenses_expenses')->where(['id' => $model->id])->one();
assert($row !== false, 'baris tidak ditemukan');
assert((string) $row['name'] === 'Uji skema lama', 'nama salah');
echo "OK — create berhasil walau kolom perencanaan/realisasi belum ada.\n";
