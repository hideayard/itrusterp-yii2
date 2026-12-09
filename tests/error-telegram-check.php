<?php
/**
 * Uji integrasi error → log → Telegram.
 *
 *   php tests/error-telegram-check.php
 *
 * Tidak mengirim ke Telegram sungguhan: method send() di-override untuk
 * menangkap isi pesan. Memastikan:
 *  - error server (500/tak terduga) dicatat dengan kategori app.error.<ref>;
 *  - isi Telegram memuat ref, tidak memuat detail sensitif berlebih;
 *  - error 4xx (validasi) TIDAK dikirim ke Telegram;
 *  - throttle tidak mengirim dua kali dalam satu interval.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

new yii\console\Application(require __DIR__ . '/../config/console.php');

use app\components\ApiErrorHandler;
use app\components\TelegramTarget;
use app\components\ValidationException;

/** Target yang menangkap teks alih-alih mengirim ke Telegram. */
class CapturingTelegramTarget extends TelegramTarget
{
    public array $sent = [];

    protected function send(string $text): bool
    {
        $this->sent[] = $text;
        return true;
    }
}

$handler = new ApiErrorHandler();

// --- 1. Error server: ref konsisten antara log & balasan -------------------
$exception = new RuntimeException('SQLSTATE[42S22] rahasia internal');
$handler->logException($exception);          // dipanggil Yii::handleException
[, $payload] = $handler->payload($exception); // dipanggil renderException

echo "payload: " . json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
assert(isset($payload['ref']) && strlen((string) $payload['ref']) === 8, 'ref 8 karakter');
assert(str_contains((string) $payload['message'], 'Server Error (ref: ' . $payload['ref']), 'ref harus sama');
assert(!str_contains((string) $payload['message'], 'rahasia internal'), 'detail internal tidak boleh bocor');

$logger = Yii::getLogger();
$ref = (string) $payload['ref'];
$categories = array_map(static fn ($m) => (string) $m[2], $logger->messages);
assert(in_array('app.error.' . $ref, $categories, true), 'kategori log harus memuat ref');

// --- 2. Telegram: error server dikirim, 4xx tidak -------------------------
$target = new CapturingTelegramTarget([
    'botToken' => 'test-token',
    'chatId' => 'test-chat',
    'minInterval' => 0,
    'logVars' => [],
]);
$target->messages = [
    [$exception, \yii\log\Logger::LEVEL_ERROR, 'app.error.' . $ref, microtime(true)],
    [new ValidationException(['name' => ['wajib']], 'Data tidak valid.'), \yii\log\Logger::LEVEL_ERROR, 'yii\\web\\HttpException:422', microtime(true)],
];
$target->export();

assert(count($target->sent) === 1, 'harus mengirim tepat satu pesan');
$text = $target->sent[0];
echo "\n--- pesan Telegram ---\n" . $text . "\n--------------------\n";
assert(str_contains($text, $ref), 'pesan harus memuat ref');
assert(str_contains($text, 'RuntimeException'), 'pesan harus memuat kelas exception');
assert(!str_contains($text, 'wajib'), 'error 4xx tidak boleh ikut terkirim');

// --- 3. Throttle berlaku lintas instance (lewat cache) --------------------
Yii::$app->cache->set('telegram:last_sent_at', time(), 120);

$throttled = new CapturingTelegramTarget([
    'botToken' => 'test-token',
    'chatId' => 'test-chat',
    'minInterval' => 60,
    'logVars' => [],
]);
$throttled->messages = [[$exception, \yii\log\Logger::LEVEL_ERROR, 'app.error.' . $ref, microtime(true)]];
$throttled->export();
assert(count($throttled->sent) === 0, 'pesan kedua dalam interval harus ditahan');

echo "OK — error server tercatat & dikirim ke Telegram (ref sama), 4xx & throttle benar.\n";
