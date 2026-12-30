-- ---------------------------------------------------------------------------
-- Migrasi: hubungkan aset tetap yang dibuat dari wizard Setup Saldo Awal
-- dengan jurnal pembuka (`accounts_account_moves`).
--
-- Menambah kolom `assets_assets.opening_move_id` + index. Idempoten.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @has_assets_table := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assets_assets'
);

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assets_assets' AND COLUMN_NAME = 'opening_move_id'
);

SET @sql := IF(@has_assets_table = 0, 'DO 0',
  IF(@has_col > 0, 'DO 0',
    'ALTER TABLE `assets_assets` ADD COLUMN `opening_move_id` bigint unsigned NULL, ADD KEY `assets_assets_opening_move_id_index` (`opening_move_id`)'
  )
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi opening assets selesai' AS result;
