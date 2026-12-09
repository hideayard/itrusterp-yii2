<?php

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';
$routes = require __DIR__ . '/routes.php';

$config = [
    'id' => 'itrust-api',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log'],
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'components' => [
        'request' => [
            'cookieValidationKey' => (string) (getenv('AUREUS_COOKIE_VALIDATION_KEY') ?: 'itrust-api-local'),
            'parsers' => [
                'application/json' => \yii\web\JsonParser::class,
            ],
        ],
        'response' => [
            'format' => \yii\web\Response::FORMAT_JSON,
            'charset' => 'UTF-8',
        ],
        'user' => [
            'identityClass' => \app\models\User::class,
            'enableAutoLogin' => false,
            'enableSession' => false,
            'loginUrl' => null,
        ],
        'access' => [
            'class' => \app\components\Access::class,
        ],
        'errorHandler' => [
            'class' => \app\components\ApiErrorHandler::class,
        ],
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => array_values(array_filter([
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                ],
                // Kirim error ke Telegram bila kredensial diisi (lihat AUREUS_TELEGRAM_*).
                // Tanpa batasan `categories`: error tak terduga dicatat Yii dengan
                // kategori nama class (RuntimeException, PDOException, …), bukan
                // hanya `application`/`yii\*`. Filter 4xx dilakukan di target.
                (string) (getenv('AUREUS_TELEGRAM_BOT_TOKEN') ?: '') !== ''
                    ? [
                        'class' => \app\components\TelegramTarget::class,
                        'levels' => array_filter(array_map('trim', explode(
                            ',',
                            (string) (getenv('AUREUS_TELEGRAM_LOG_LEVELS') ?: 'error')
                        ))) ?: ['error'],
                        'logVars' => [],
                    ]
                    : null,
            ])),
        ],
        'db' => $db,
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'enableStrictParsing' => true,
            'rules' => $routes,
        ],
    ],
    'params' => $params,
];

return $config;
