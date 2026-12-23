<?php

namespace app\controllers\v1;

use Yii;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UploadedFile;
use app\components\ApiController;
use app\components\DatabaseBackupService;
use app\components\FinansialImporter;
use app\components\ValidationException;

/**
 * Import database SQLite Finansial lewat upload file (halaman Pengaturan Astro).
 *
 * POST finansial/import (multipart/form-data):
 *   file    = file .db/.sqlite/.sqlite3
 *   mode    = insert (fresh, duplikat dilewati) | update (update master duplikat)
 *   backup  = 1 untuk membuat backup MySQL sebelum import
 *
 * GET finansial/backups           -> daftar file backup di runtime/backups
 * GET finansial/backups/download  -> unduh file backup (?file=...)
 */
class FinansialImportController extends ApiController
{
    private const MAX_UPLOAD_BYTES = 32 * 1024 * 1024;

    protected function verbs(): array
    {
        return [
            'import' => ['POST'],
            'backups' => ['GET'],
            'backup-download' => ['GET'],
        ];
    }

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $user = Yii::$app->access?->user();
        if (!$user || !$user->hasRole(['Admin', 'super_admin'])) {
            throw new ForbiddenHttpException('Hanya user Admin yang dapat mengimpor database.');
        }
        return true;
    }

    public function actionImport()
    {
        $request = Yii::$app->request;
        $upload = UploadedFile::getInstanceByName('file');
        if (!$upload) {
            throw new ValidationException(['file' => ['File database (.db / .sqlite) wajib dipilih.']]);
        }
        if ((int) $upload->error !== UPLOAD_ERR_OK) {
            throw new ValidationException(['file' => ['Upload gagal (kode ' . (int) $upload->error . ').']]);
        }
        $ext = strtolower((string) pathinfo((string) $upload->name, PATHINFO_EXTENSION));
        if (!in_array($ext, ['db', 'sqlite', 'sqlite3'], true)) {
            throw new ValidationException(['file' => ['Format file harus .db, .sqlite, atau .sqlite3.']]);
        }
        if ((int) $upload->size <= 0) {
            throw new ValidationException(['file' => ['File database kosong.']]);
        }
        if ((int) $upload->size > self::MAX_UPLOAD_BYTES) {
            throw new ValidationException(['file' => ['Ukuran file terlalu besar (maksimal 32 MB).']]);
        }

        $mode = strtolower(trim((string) $request->post('mode', 'insert')));
        if (!in_array($mode, ['insert', 'update'], true)) {
            throw new ValidationException(['mode' => ['Pilihan mode tidak valid.']]);
        }
        $backupFlag = (string) $request->post('backup', '0');
        $doBackup = in_array(strtolower($backupFlag), ['1', 'true', 'yes', 'on'], true);

        $tmpDir = Yii::getAlias('@runtime') . '/tmp';
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0775, true);
        }
        $tmpPath = $tmpDir . '/finansial-upload-' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.db';
        if (!$upload->saveAs($tmpPath)) {
            throw new ValidationException(['file' => ['Gagal menyimpan file upload sementara.']]);
        }

        $backupInfo = null;
        try {
            if ($doBackup) {
                $backupInfo = (new DatabaseBackupService())->create('erp');
            }

            $importer = new FinansialImporter();
            $result = $importer->import($tmpPath, [
                'mode' => $mode,
                'import_opening' => true,
                'import_transactions' => true,
                'creator_id' => (int) (Yii::$app->access?->currentUserId() ?: 1),
            ]);
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }

        return [
            'message' => $mode === 'update'
                ? 'Import selesai (update duplikat master; transaksi posted yang sudah ada dilewati).'
                : 'Import selesai (tambah data baru; duplikat dilewati).',
            'data' => [
                'mode' => $result['mode'],
                'stats' => $result['stats'],
                'source' => $result['source'],
                'backup' => $backupInfo,
            ],
        ];
    }

    public function actionBackups()
    {
        return ['data' => (new DatabaseBackupService())->list()];
    }

    public function actionBackupDownload()
    {
        $file = (string) Yii::$app->request->get('file', '');
        $path = (new DatabaseBackupService())->resolve($file);
        if ($path === null) {
            throw new NotFoundHttpException('File backup tidak ditemukan.');
        }
        $filename = basename($path);
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', 'application/sql; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('Content-Length', (string) filesize($path));
        return file_get_contents($path);
    }
}
