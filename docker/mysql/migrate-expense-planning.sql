-- ---------------------------------------------------------------------------
-- Migrasi: perencanaan vs realisasi pada modul Expenses.
--
-- Alur baru:
--   * `amount`                  = jumlah PERENCANAAN (rencana biaya).
--   * `actual_amount`           = jumlah REALISASI (biaya sebenarnya).
--   * Saat expense disetujui (approved), dana accounting dicadangkan sebesar
--     perencanaan (`fund_committed_amount`); bila saldo accounting kurang,
--     sisa otomatis menjadi permintaan dana kas (`fund_request_id`).
--   * Saat dibayar (paid) dengan realisasi, selisih perencanaan − realisasi
--     dikembalikan ke dana accounting (`returned_amount`). Bila realisasi lebih
--     besar, kelebihannya memakai dana accounting lagi (atau dana kas).
--   * Batal/ditolak/kembali ke draft setelah dicadangkan → dana dikembalikan.
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-expense-planning.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := (
  SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'actual_amount'),
    'SELECT 1',
    'ALTER TABLE `expenses_expenses` ADD COLUMN `actual_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 AFTER `amount` COMMENT ''Realisasi biaya (0 = belum diisi)'''
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'fund_committed_amount'),
    'SELECT 1',
    'ALTER TABLE `expenses_expenses` ADD COLUMN `fund_committed_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Dana yang sudah dicadangkan saat disetujui'''
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'returned_amount'),
    'SELECT 1',
    'ALTER TABLE `expenses_expenses` ADD COLUMN `returned_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Sisa perencanaan yang dikembalikan ke dana accounting'''
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'fund_request_id'),
    'SELECT 1',
    'ALTER TABLE `expenses_expenses` ADD COLUMN `fund_request_id` bigint unsigned DEFAULT NULL COMMENT ''Permintaan dana kas bila accounting kurang (funds_requests)'''
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (
  SELECT IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'settled_at'),
    'SELECT 1',
    'ALTER TABLE `expenses_expenses` ADD COLUMN `settled_at` datetime DEFAULT NULL COMMENT ''Waktu realisasi diselesaikan (sisa dikembalikan)'''
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi expense planning selesai' AS result;
