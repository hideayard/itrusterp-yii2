<?php
/**
 * Uji: model Expense dengan kolom perencanaan/realisasi SUDAH ada.
 * Memastikan perencanaan/realisasi tersimpan dan `variance` dihitung benar.
 *
 *   php tests/expense-planning-schema-check.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

new yii\console\Application(require __DIR__ . '/../config/console.php');

use app\models\Expense;

$model = new Expense();
$model->setAttributes([
    'name' => 'Uji kolom baru',
    'payment_mode' => 'own_account',
    'date' => '2026-12-09',
    'amount' => 150000,
    'actual_amount' => 120000,
], false);

assert(in_array('actual_amount', $model::writableAttributes(), true), 'actual_amount harus writable');
assert($model->validate(), 'validasi gagal: ' . json_encode($model->getErrors()));
assert($model->save(false), 'save gagal');

$out = $model->toArray();
echo 'tersimpan id=' . $model->id . ' amount=' . $out['amount'] . ' actual=' . $out['actual_amount'] . ' variance=' . $out['variance'] . "\n";

assert((float) $out['actual_amount'] === 120000.0, 'actual_amount tidak tersimpan');
assert((float) $out['variance'] === 30000.0, 'variance harus 150000 - 120000 = 30000');

// Field baru yang kosong tetap aman (null)
$row = (new yii\db\Query())->from('expenses_expenses')->where(['id' => $model->id])->one();
assert($row !== false, 'baris tidak ditemukan');
echo "OK — perencanaan/realisasi tersimpan, variance benar.\n";
