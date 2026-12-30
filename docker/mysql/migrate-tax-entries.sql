-- ---------------------------------------------------------------------------
-- Migrasi: kolom pajak (PPN/PPh) untuk Penjualan & Pembelian langsung.
--
--   sales_entries      : ppn_persen, ppn_bulat, ppn_amount, pph22_persen,
--                        pph22_amount, pph23_persen, pph23_amount
--   purchases_entries  : ppn_persen, ppn_amount, pph23_persen, pph23_amount
--
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();
SET @has_sales := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries'
);
SET @has_purchase := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_entries'
);

-- sales_entries
SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'ppn_persen'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `ppn_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPN Keluaran (%)'' AFTER `transaction_fee`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'ppn_bulat'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `ppn_bulat` tinyint(1) NOT NULL DEFAULT 1 COMMENT ''Bulatkan PPN ke rupiah'' AFTER `ppn_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'ppn_amount'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `ppn_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPN Keluaran'' AFTER `ppn_bulat`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'pph22_persen'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `pph22_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPh 22 dipungut pelanggan (%)'' AFTER `ppn_amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'pph22_amount'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `pph22_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPh 22 dibayar dimuka'' AFTER `pph22_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'pph23_persen'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `pph23_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPh 23 dipotong pelanggan (%)'' AFTER `pph22_amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_sales = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_entries' AND COLUMN_NAME = 'pph23_amount'
  ), 'DO 0',
  'ALTER TABLE `sales_entries` ADD COLUMN `pph23_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPh 23 dibayar dimuka'' AFTER `pph23_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- purchases_entries
SET @sql := IF(@has_purchase = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_entries' AND COLUMN_NAME = 'ppn_persen'
  ), 'DO 0',
  'ALTER TABLE `purchases_entries` ADD COLUMN `ppn_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPN Masukan (%)'' AFTER `total`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_purchase = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_entries' AND COLUMN_NAME = 'ppn_amount'
  ), 'DO 0',
  'ALTER TABLE `purchases_entries` ADD COLUMN `ppn_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPN Masukan'' AFTER `ppn_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_purchase = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_entries' AND COLUMN_NAME = 'pph23_persen'
  ), 'DO 0',
  'ALTER TABLE `purchases_entries` ADD COLUMN `pph23_persen` decimal(9,4) NOT NULL DEFAULT 0.0000 COMMENT ''PPh 23 dipotong dari vendor (%)'' AFTER `ppn_amount`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_purchase = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_entries' AND COLUMN_NAME = 'pph23_amount'
  ), 'DO 0',
  'ALTER TABLE `purchases_entries` ADD COLUMN `pph23_amount` decimal(15,4) NOT NULL DEFAULT 0.0000 COMMENT ''Nilai PPh 23 dipotong'' AFTER `pph23_persen`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi kolom pajak entries selesai' AS result;
