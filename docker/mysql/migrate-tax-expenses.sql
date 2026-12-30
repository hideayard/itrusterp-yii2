-- ---------------------------------------------------------------------------
-- Migrasi: kolom pajak & tautan penjualan untuk Pengeluaran langsung.
--
--   expenses_expenses : ppn_persen, ppn_amount, pph23_persen, pph23_amount,
--                       sale_entry_id (biaya langsung untuk satu penjualan)
--
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();
SET @has_exp := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses'
);

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'ppn_persen'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `ppn_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPN Masukan (%)'' AFTER `amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'ppn_amount'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `ppn_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPN Masukan'' AFTER `ppn_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'pph23_persen'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `pph23_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPh 23 dipotong dari vendor (%)'' AFTER `ppn_amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'pph23_amount'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `pph23_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPh 23 dipotong'' AFTER `pph23_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'sale_entry_id'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `sale_entry_id` bigint unsigned DEFAULT NULL COMMENT ''Biaya langsung untuk penjualan (sales_entries.id)'' AFTER `pph23_amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND INDEX_NAME = 'expenses_expenses_sale_entry_id_index'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD KEY `expenses_expenses_sale_entry_id_index` (`sale_entry_id`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi kolom pajak & tautan penjualan expenses selesai' AS result;
