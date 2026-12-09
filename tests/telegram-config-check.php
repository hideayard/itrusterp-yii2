<?php
/**
 * Uji wiring konfigurasi: bila token Telegram diisi, target Telegram terpasang
 * di web + console dan menerima semua kategori error (bukan hanya application).
 *
 *   php tests/telegram-config-check.php
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

// Jangan sentuh jaringan: cek array konfigurasi saja.
putenv('AUREUS_TELEGRAM_BOT_TOKEN=dummy');
putenv('AUREUS_TELEGRAM_CHAT_ID=1');

foreach (['web', 'console'] as $kind) {
    $config = require __DIR__ . '/../config/' . $kind . '.php';
    $targets = $config['components']['log']['targets'] ?? [];

    $telegram = null;
    foreach ($targets as $target) {
        if (($target['class'] ?? null) === app\components\TelegramTarget::class) {
            $telegram = $target;
        }
    }

    assert($telegram !== null, "[$kind] target Telegram tidak terpasang");
    assert(!isset($telegram['categories']), "[$kind] categories masih membatasi kategori (error tak terduga bisa terlewat)");
    assert(in_array('error', (array) $telegram['levels'], true), "[$kind] level error harus aktif");

    echo "[$kind] OK — Telegram target terpasang, tanpa batasan kategori, level=error\n";
}

echo "OK — konfigurasi web & console mengirim semua error server ke Telegram.\n";
