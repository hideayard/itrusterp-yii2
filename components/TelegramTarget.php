<?php

namespace app\components;

use yii\log\Target;
use yii\helpers\VarDumper;

/**
 * Target log yang mengirim error ke Telegram.
 *
 * Aktif hanya bila `AUREUS_TELEGRAM_BOT_TOKEN` dan `AUREUS_TELEGRAM_CHAT_ID`
 * diisi. Tanpa kredensial, target ini tidak melakukan apa pun (aman untuk lokal).
 *
 * Contoh env:
 *   AUREUS_TELEGRAM_BOT_TOKEN=123456:ABC-DEF...
 *   AUREUS_TELEGRAM_CHAT_ID=-1001234567890
 *   AUREUS_TELEGRAM_THREAD_ID=42
 *   AUREUS_TELEGRAM_LOG_LEVELS=error
 *   AUREUS_TELEGRAM_MIN_INTERVAL=60
 */
class TelegramTarget extends Target
{
    public string $botToken = '';
    public string $chatId = '';
    /**
     * ID topik (topic) pada grup forum Telegram. Kosong = kirim ke chat utama.
     * Bila grup memakai Topics, pesan tanpa message_thread_id akan masuk ke
     * topik "General"; isi nilai ini agar masuk ke topik tertentu.
     */
    public string $threadId = '';
    /** Batas waktu (detik) mengirim request agar tidak memperlambat request utama. */
    public int $timeout = 5;
    /** Minimal jeda (detik) antar pesan untuk mencegah spam saat error beruntun. */
    public int $minInterval = 60;
    /** Panjang maksimum isi pesan Telegram (batas API 4096). */
    public int $maxMessageLength = 3500;
    /** Sertakan potongan stack trace. */
    public bool $includeTrace = true;

    private const CACHE_KEY = 'telegram:last_sent_at';

    public function init()
    {
        parent::init();

        $this->botToken = $this->botToken !== '' ? $this->botToken : (string) (getenv('AUREUS_TELEGRAM_BOT_TOKEN') ?: '');
        $this->chatId = $this->chatId !== '' ? $this->chatId : (string) (getenv('AUREUS_TELEGRAM_CHAT_ID') ?: '');
        $this->threadId = $this->threadId !== '' ? $this->threadId : (string) (getenv('AUREUS_TELEGRAM_THREAD_ID') ?: '');
        $this->minInterval = (int) (getenv('AUREUS_TELEGRAM_MIN_INTERVAL') ?: $this->minInterval);
    }

    public function export(): void
    {
        if ($this->botToken === '' || $this->chatId === '') {
            return;
        }
        if ($this->messages === []) {
            return;
        }

        // Hanya error server/tak terduga. 4xx (validasi, izin, 404) bukan
        // kegagalan server — jangan dikirim agar Telegram tidak banjir.
        $messages = array_values(array_filter(
            $this->messages,
            fn ($m) => !$this->isClientError($m[0])
        ));
        if ($messages === []) {
            return;
        }

        // Throttle lintas-request lewat cache (static property hanya berlaku
        // dalam satu request; PHP-FPM memproses tiap request di proses yang
        // sama namun objek baru, jadi static tidak menahan).
        $now = time();
        if ($this->minInterval > 0) {
            $cache = \Yii::$app->has('cache') ? \Yii::$app->cache : null;
            if ($cache !== null) {
                $last = (float) ($cache->get(self::CACHE_KEY) ?: 0);
                if ($last > 0 && ($now - (int) $last) < $this->minInterval) {
                    return;
                }
            }
        }

        $text = $this->buildMessage($messages);
        $ok = $this->send($text);
        if ($ok && $this->minInterval > 0 && \Yii::$app->has('cache')) {
            \Yii::$app->cache->set(self::CACHE_KEY, $now, max(60, $this->minInterval * 2));
        }
    }

    /** Apakah pesan ini berasal dari error 4xx (bukan kegagalan server)? */
    private function isClientError($text): bool
    {
        if ($text instanceof \yii\web\HttpException) {
            return $text->statusCode < 500;
        }

        return false;
    }

    /**
     * @param array<int,array{0:mixed,1:int,2:string,3:float}> $messages
     */
    private function buildMessage(array $messages): string
    {
        $app = (string) (\Yii::$app->id ?? 'app');
        $env = defined('YII_ENV') ? YII_ENV : '?';
        $lines = [];

        $lines[] = '🚨 <b>' . $this->escape($app) . '</b> · ' . $this->escape($env);
        $lines[] = '<i>' . gmdate('Y-m-d H:i:s') . ' UTC</i>';

        $request = \Yii::$app->has('request') ? \Yii::$app->request : null;
        if ($request instanceof \yii\web\Request) {
            $lines[] = $this->escape($request->getMethod() . ' ' . $request->getUrl());
        }
        $lines[] = '';

        foreach ($messages as $message) {
            [$text, $level, $category, $timestamp] = $message;
            $levelName = $this->levelName($level);

            // Ref dititipkan pada kategori oleh ApiErrorHandler (app.error.<ref>).
            $ref = '';
            if (preg_match('/\.([a-f0-9]{8})$/', (string) $category, $m)) {
                $ref = $m[1];
            }
            $categoryLabel = $ref !== '' ? 'ref ' . $ref . ' · ' . (string) $category : (string) $category;

            $lines[] = "<b>[{$levelName}]</b> {$this->escape($categoryLabel)}";

            if ($text instanceof \Throwable) {
                $lines[] = $this->escape(get_class($text) . ': ' . $text->getMessage());
                $lines[] = $this->escape('di ' . $text->getFile() . ':' . $text->getLine());
                if ($this->includeTrace) {
                    $trace = $this->shortTrace($text->getTraceAsString());
                    if ($trace !== '') {
                        $lines[] = '<pre>' . $this->escape($trace) . '</pre>';
                    }
                }
            } else {
                $lines[] = '<pre>' . $this->escape($this->truncate(VarDumper::dumpAsString($text))) . '</pre>';
            }

            $lines[] = '';
        }

        return $this->truncate(implode("\n", $lines));
    }

    private function shortTrace(string $trace): string
    {
        $rows = preg_split('/\r?\n/', $trace) ?: [];
        $rows = array_slice($rows, 0, 6);

        return implode("\n", $rows);
    }

    private function levelName(int $level): string
    {
        $map = [
            \yii\log\Logger::LEVEL_ERROR => 'ERROR',
            \yii\log\Logger::LEVEL_WARNING => 'WARNING',
            \yii\log\Logger::LEVEL_INFO => 'INFO',
            \yii\log\Logger::LEVEL_TRACE => 'TRACE',
            \yii\log\Logger::LEVEL_PROFILE => 'PROFILE',
        ];

        return $map[$level] ?? 'LOG';
    }

    private function truncate(string $text): string
    {
        $limit = max(200, $this->maxMessageLength);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        return mb_substr($text, 0, $limit - 20) . "\n… (dipotong)";
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Kirim via Bot API. Mengembalikan true bila sukses. */
    protected function send(string $text): bool
    {
        $url = 'https://api.telegram.org/bot' . $this->botToken . '/sendMessage';

        $params = [
            'chat_id' => $this->chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
        ];

        // Grup ber-topik (forum): arahkan pesan ke topik tertentu.
        if (trim($this->threadId) !== '') {
            $params['message_thread_id'] = (int) $this->threadId;
        }

        $payload = http_build_query($params);

        // Gunakan cURL bila tersedia; fallback ke stream context.
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => $this->timeout,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return $raw !== false && $status >= 200 && $status < 300;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $payload,
                'timeout' => $this->timeout,
            ],
        ]);

        $raw = @file_get_contents($url, false, $context);
        if ($raw === false) {
            return false;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) && ($decoded['ok'] ?? false) === true;
    }
}
