<?php
/**
 * Meniru ResourceController::actionCreate dengan payload PERSIS dari curl
 * (form /expenses/new di server). Tujuannya: bila kode benar, create harus
 * sukses — kalau gagal, kita lihat exception aslinya.
 *
 *   php tests/expense-create-payload-check.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

$config = require __DIR__ . '/../config/console.php';
$config['components']['errorHandler'] = ['class' => app\components\ApiErrorHandler::class];
new yii\console\Application($config);

use app\models\Expense;

// Persis field yang dikirim form (multipart → string), tanpa actual_amount.
$body = [
    'name' => 'pensil',
    'category_id' => '4',
    'employee_id' => '11',
    'date' => '2026-12-09',
    'amount' => '200000',
    'currency_id' => '12',
    'payment_mode' => 'own_account',
    'account_id' => '33',
    'receipt_reference' => '',
    'description' => 'qwe',
    'notes' => 'eqw',
    // Form mengirim null ketika realisasi belum diisi (kolom NOT NULL).
    'actual_amount' => null,
];

$model = new Expense();
$writable = $model::writableAttributes();
echo 'writable: ' . implode(',', $writable) . "\n";

// parseBody
$input = [];
foreach ($body as $k => $v) {
    if (in_array($k, $writable, true)) {
        $input[$k] = $v;
    }
}
// loadAttributes
foreach ($input as $k => $v) {
    $model->setAttribute($k, $v);
}
// validateModel
if (!$model->validate()) {
    echo "VALIDASI GAGAL: " . json_encode($model->getErrors()) . "\n";
    exit(2);
}
// save(false)
if (!$model->save(false)) {
    echo "SAVE GAGAL: " . json_encode($model->getErrors()) . "\n";
    exit(3);
}

echo "OK tersimpan id={$model->id} ref={$model->reference}\n";
assert((float) $model->getAttribute('actual_amount') === 0.0, 'actual_amount null harus disimpan sebagai 0');

// serialize (yang dikirim balik ke klien)
$out = $model->toArray();
echo 'variance=' . var_export($out['variance'] ?? null, true) . "\n";
echo "OK — payload server berhasil dibuat tanpa error.\n";
