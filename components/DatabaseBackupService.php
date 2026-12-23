<?php

namespace app\components;

use Yii;
use PDO;

/**
 * Backup database MySQL ERP ke file .sql di runtime/backups.
 * Tidak membutuhkan mysqldump (container API tidak memasangnya).
 */
class DatabaseBackupService
{
    public function directory(): string
    {
        $dir = Yii::getAlias('@runtime') . '/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    public function create(string $prefix = 'erp'): array
    {
        $dir = $this->directory();
        if (!is_writable($dir)) {
            throw new \RuntimeException('Folder backup tidak bisa ditulis: ' . $dir);
        }

        $safePrefix = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) ?: 'erp';
        $filename = sprintf('%s-backup-%s.sql', $safePrefix, date('Ymd-His'));
        $path = $dir . '/' . $filename;

        $db = Yii::$app->db;
        $db->open();
        $pdo = $db->pdo;
        if (!$pdo instanceof PDO) {
            throw new \RuntimeException('Koneksi database tidak tersedia untuk backup.');
        }

        $previousTimeLimit = ini_get('max_execution_time');
        @set_time_limit(0);

        $fh = fopen($path, 'wb');
        if (!$fh) {
            throw new \RuntimeException('Gagal membuat file backup: ' . $filename);
        }

        try {
            fwrite($fh, "-- Backup ERP\n-- Dibuat: " . date('Y-m-d H:i:s') . "\n");
            fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");

            $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
            foreach ($tables as $tableRow) {
                $table = (string) ($tableRow[0] ?? '');
                $type = strtoupper((string) ($tableRow[1] ?? ''));
                if ($table === '' || $type !== 'BASE TABLE') {
                    continue;
                }
                $quoted = '`' . str_replace('`', '``', $table) . '`';
                $createRow = $pdo->query("SHOW CREATE TABLE {$quoted}")->fetch(PDO::FETCH_NUM);
                $createSql = (string) ($createRow[1] ?? '');
                if ($createSql === '') {
                    continue;
                }

                fwrite($fh, "DROP TABLE IF EXISTS {$quoted};\n");
                fwrite($fh, $createSql . ";\n\n");

                $stmt = $pdo->query("SELECT * FROM {$quoted}");
                $columns = [];
                for ($i = 0; $i < $stmt->columnCount(); $i++) {
                    $meta = $stmt->getColumnMeta($i);
                    $columns[] = '`' . str_replace('`', '``', (string) ($meta['name'] ?? '')) . '`';
                }
                $columnList = implode(', ', $columns);
                $rows = [];
                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    $values = [];
                    foreach ($row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } elseif (is_int($value) || is_float($value)) {
                            $values[] = (string) $value;
                        } else {
                            $values[] = $pdo->quote((string) $value);
                        }
                    }
                    $rows[] = '(' . implode(', ', $values) . ')';
                    if (count($rows) >= 50) {
                        fwrite($fh, "INSERT INTO {$quoted} ({$columnList}) VALUES\n" . implode(",\n", $rows) . ";\n");
                        $rows = [];
                    }
                }
                if ($rows !== []) {
                    fwrite($fh, "INSERT INTO {$quoted} ({$columnList}) VALUES\n" . implode(",\n", $rows) . ";\n");
                }
                fwrite($fh, "\n");
            }

            fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($fh);
            if ($previousTimeLimit !== false && $previousTimeLimit !== '') {
                @set_time_limit((int) $previousTimeLimit);
            }
        }

        return [
            'filename' => $filename,
            'size' => (int) (filesize($path) ?: 0),
            'created_at' => date('c'),
        ];
    }

    public function list(): array
    {
        $dir = $this->directory();
        $files = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (!preg_match('/^[a-zA-Z0-9_-]+-backup-\d{8}-\d{6}\.sql$/', $name)) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (!is_file($path)) {
                continue;
            }
            $files[] = [
                'filename' => $name,
                'size' => (int) filesize($path),
                'created_at' => date('c', (int) filemtime($path)),
            ];
        }
        usort($files, fn ($a, $b) => strcmp($b['filename'], $a['filename']));
        return $files;
    }

    public function resolve(string $filename): ?string
    {
        $filename = basename(trim($filename));
        if (!preg_match('/^[a-zA-Z0-9_-]+-backup-\d{8}-\d{6}\.sql$/', $filename)) {
            return null;
        }
        $path = $this->directory() . '/' . $filename;
        $real = realpath($path);
        $dirReal = realpath($this->directory());
        if ($real === false || $dirReal === false) {
            return null;
        }
        if (strncmp($real, $dirReal . DIRECTORY_SEPARATOR, strlen($dirReal) + 1) !== 0) {
            return null;
        }
        return $real;
    }
}
