<?php

namespace app\components;

use Yii;
use yii\web\ErrorHandler;
use yii\web\HttpException;
use yii\web\Response;

class ApiErrorHandler extends ErrorHandler
{
    /** Kode singkat untuk menghubungkan balasan klien dengan baris log. */
    private ?string $ref = null;

    public function renderException($exception)
    {
        $response = Yii::$app->has('response') ? Yii::$app->getResponse() : new Response();
        [$status, $data] = $this->payload($exception);

        $response->format = Response::FORMAT_JSON;
        $response->setStatusCode($status);
        $response->data = $data;
        $response->send();
    }

    /**
     * Catat error ke log sekali, dengan `ref` di kategori.
     *
     * Kategori berbentuk `app.error.<ref>` supaya baris log bisa dicari dengan
     * `grep <ref>`; kategori ini juga tampil di pesan Telegram. Error 4xx
     * (validasi/izin) tetap dicatat seperti biasa tanpa ref — bukan kegagalan
     * server dan tidak dikirim ke Telegram.
     */
    public function logException($exception)
    {
        if (!$this->isServerError($exception)) {
            parent::logException($exception);
            return;
        }

        $ref = $this->ref();
        Yii::error($exception, 'app.error.' . $ref);
    }

    /**
     * Bentuk status + body JSON untuk sebuah exception.
     *
     * Dipisah dari renderException() agar bisa diuji tanpa mengirim header.
     *
     * @return array{0:int,1:array<string,mixed>}
     */
    public function payload($exception): array
    {
        if ($exception instanceof ValidationException) {
            return [$exception->statusCode, [
                'message' => $exception->getMessage(),
                'errors' => $exception->errors,
            ]];
        }
        if ($exception instanceof \yii\web\NotFoundHttpException) {
            return [404, ['message' => 'Resource not found.']];
        }
        if ($exception instanceof \yii\web\UnauthorizedHttpException) {
            return [401, ['message' => 'Unauthenticated.']];
        }
        if ($exception instanceof \yii\web\ForbiddenHttpException) {
            return [403, ['message' => 'This action is unauthorized.']];
        }
        if ($exception instanceof \yii\web\MethodNotAllowedHttpException) {
            return [405, ['message' => 'The requested method is not allowed for this route.']];
        }

        if ($exception instanceof HttpException && $exception->statusCode < 500) {
            return [$exception->statusCode, ['message' => $exception->getMessage() ?: 'Request ditolak.']];
        }

        // Error server (5xx / tak terduga): detail JANGAN dikirim ke klien
        // (bisa membocorkan path/SQL). Klien menerima ref untuk dicocokkan
        // dengan log/Telegram.
        $ref = $this->ref();

        $status = $exception instanceof HttpException ? $exception->statusCode : 500;

        return [$status, [
            'message' => YII_DEBUG
                ? $exception->getMessage()
                : 'Server Error (ref: ' . $ref . ')',
            'ref' => $ref,
        ]];
    }

    /** Error yang layak dilaporkan sebagai kegagalan server (5xx / tak terduga). */
    public function isServerError($exception): bool
    {
        if ($exception instanceof HttpException) {
            return $exception->statusCode >= 500;
        }

        return true;
    }

    private function ref(): string
    {
        if ($this->ref === null) {
            $this->ref = substr(bin2hex(random_bytes(4)), 0, 8);
        }

        return $this->ref;
    }
}
