-- ---------------------------------------------------------------------------
-- Migrasi: perencanaan vs realisasi pada modul Expenses.
--
-- Alur:
--   * `amount`                  = jumlah PERENCANAAN (rencana biaya).
--   * `actual_amount`           = jumlah REALISASI (biaya sebenarnya).
--   * Saat disetujui (approved), dana accounting dicadangkan sebesar
--     perencanaan (`fund_committed_amount`); bila kurang, sisa menjadi
--     permintaan dana kas (`fund_request_id`).
--   * Saat dibayar (paid) dengan realisasi, selisih perencanaan − realisasi
--     dikembalikan ke dana accounting (`returned_amount`).
--
-- Idempoten dan aman dijalankan sebelum `migrate-expenses.sql` (bila tabel
-- belum ada, semua langkah dilewati — tabel dibuat lengkap oleh migrasi itu).
--
-- Catatan sintaks: pada ALTER TABLE, klausa COMMENT harus SEBELUM AFTER
-- (`... COMMENT 'x' AFTER col`). Urutan sebaliknya gagal dengan error 1064.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-expense-planning.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @has_table := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses'
);

-- Setiap ALTER hanya dijalankan bila tabel ada DAN kolomnya belum ada.
SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'actual_amount'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `actual_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Realisasi biaya (0 = belum diisi)'' AFTER `amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'fund_committed_amount'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `fund_committed_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Dana accounting yang dicadangkan saat disetujui'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'returned_amount'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `returned_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Sisa perencanaan yang dikembalikan ke dana accounting'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'fund_request_id'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `fund_request_id` bigint unsigned DEFAULT NULL COMMENT ''Permintaan dana kas bila accounting kurang (funds_requests)'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'settled_at'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `settled_at` datetime DEFAULT NULL COMMENT ''Waktu realisasi diselesaikan (sisa dikembalikan)'''
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi expense planning selesai' AS result;
