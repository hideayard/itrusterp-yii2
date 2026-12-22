-- ---------------------------------------------------------------------------
-- Migrasi: Penjualan langsung + kolom tambahan Pengeluaran langsung.
--
--   sales_entries        - transaksi penjualan langsung (tiruan /pemasukan)
--   sales_entry_items    - rincian item penjualan
--   expenses_expenses    - tambah partner_id, employee_name, move_id
--
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `sales_entries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `date` date NOT NULL,
  `partner_id` bigint unsigned DEFAULT NULL,
  `customer_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `due_date` date DEFAULT NULL,
  `gross_sales` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `discount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `shipping` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `transaction_fee` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `marketplace_fee` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `total` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `paid_amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Uang masuk (gross sesuai input)',
  `cash_received` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Kas bersih diterima setelah potongan marketplace',
  `receivable_amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `hpp_total` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `gross_profit` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `cash_account_id` bigint unsigned DEFAULT NULL,
  `receivable_account_id` bigint unsigned DEFAULT NULL,
  `revenue_account_id` bigint unsigned DEFAULT NULL,
  `move_id` bigint unsigned DEFAULT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `sales_entries_name_unique` (`name`),
  KEY `sales_entries_date_index` (`date`),
  KEY `sales_entries_partner_id_index` (`partner_id`),
  KEY `sales_entries_move_id_index` (`move_id`),
  KEY `sales_entries_company_id_index` (`company_id`),
  KEY `sales_entries_creator_id_index` (`creator_id`),
  KEY `sales_entries_deleted_at_index` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sales_entry_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `entry_id` bigint unsigned NOT NULL,
  `product_id` bigint unsigned DEFAULT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `qty` decimal(15,4) NOT NULL DEFAULT '1.0000',
  `price_unit` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `hpp_unit` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `discount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `subtotal` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `hpp_subtotal` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `sort` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sales_entry_items_entry_id_index` (`entry_id`),
  KEY `sales_entry_items_product_id_index` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kolom tambahan expenses_expenses untuk pengeluaran langsung (idempoten).
SET @db := DATABASE();
SET @has_exp := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses'
);

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'partner_id'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `partner_id` bigint unsigned DEFAULT NULL COMMENT ''Vendor/pihak terkait'' AFTER `employee_id`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'employee_name'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `employee_name` varchar(255) DEFAULT NULL COMMENT ''Nama karyawan (pinjaman)'' AFTER `partner_id`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'move_id'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `move_id` bigint unsigned DEFAULT NULL COMMENT ''Jurnal terkait'' AFTER `journal_id`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(@has_exp = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_expenses' AND COLUMN_NAME = 'due_date'
  ), 'DO 0',
  'ALTER TABLE `expenses_expenses` ADD COLUMN `due_date` date DEFAULT NULL COMMENT ''Jatuh tempo hutang'' AFTER `date`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi sales & expense direct selesai' AS result;
