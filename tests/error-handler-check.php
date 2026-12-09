<?php
/**
 * Uji ApiErrorHandler::payload():
 *  - error tak terduga → 500 "Server Error (ref: …)" dan ref tercatat di log;
 *  - ValidationException → 422 dengan pesan + errors.
 *
 *   php tests/error-handler-check.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

new yii\console\Application(require __DIR__ . '/../config/console.php');

use app\components\ApiErrorHandler;
use app\components\ValidationException;

$handler = new ApiErrorHandler();

$exception = new RuntimeException('boom uji handler');
$handler->logException($exception); // Yii memanggil ini sebelum renderException
[$status, $data] = $handler->payload($exception);
Yii::getLogger()->flush(true);

echo "500 → status={$status} data=" . json_encode($data) . "\n";
assert($status === 500, 'status harus 500');
assert(isset($data['ref']) && strlen((string) $data['ref']) === 8, 'ref harus 8 karakter');
assert(str_contains((string) $data['message'], 'Server Error (ref: '), 'message harus memuat ref');
assert(!str_contains((string) $data['message'], 'boom uji handler'), 'detail internal tidak boleh bocor');

$logFile = Yii::getAlias('@app/runtime/logs/app.log');
$found = is_file($logFile) && str_contains((string) @file_get_contents($logFile), (string) $data['ref']);
assert($found, 'ref tidak ditemukan di log server');

[$status2, $data2] = $handler->payload(new ValidationException(['name' => ['wajib diisi']], 'Data tidak valid.'));
echo "422 → status={$status2} data=" . json_encode($data2) . "\n";
assert($status2 === 422, 'ValidationException harus 422');
assert(($data2['errors']['name'][0] ?? null) === 'wajib diisi', 'errors harus ikut');

echo "OK — 500 bertanda ref + tercatat di log; 422 memuat detail validasi.\n";
