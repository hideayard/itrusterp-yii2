-- ---------------------------------------------------------------------------
-- Migrasi: jenis pengeluaran (harian/reimbursement vs perbaikan aset).
--
-- Kolom `type` membedakan:
--   employee      - pengeluaran harian / reimbursement karyawan (default)
--   asset_repair  - perbaikan aset perusahaan (modal, bukan biaya harian)
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-expense-type.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @has_table := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses'
);

SET @sql := IF(@has_table = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'type'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `type` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''employee'' COMMENT ''employee|asset_repair'' AFTER `payment_mode`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_index := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND INDEX_NAME = 'expenses_expenses_type_index'
);

SET @sql := IF(@has_table = 0 OR @has_index > 0, 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD KEY `expenses_expenses_type_index` (`type`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi expense type selesai' AS result;
