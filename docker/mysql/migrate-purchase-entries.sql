-- ---------------------------------------------------------------------------
-- Migrasi: modul Pembelian langsung (Input Pembelian, tiru alur /pembelian).
--
-- Membuat:
--   purchases_entries       - transaksi pembelian langsung
--   purchases_entry_items   - rincian produk / persediaan non-SKU
--   assets_assets.useful_life_months - umur ekonomis per aset (opsional)
--
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `purchases_entries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `date` date NOT NULL,
  `category` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bahan_baku' COMMENT 'bahan_baku|aset_tetap',
  `partner_id` bigint unsigned DEFAULT NULL,
  `vendor_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reference` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'No invoice supplier',
  `tax_invoice_no` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'No faktur pajak (referensi)',
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `total` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `paid_amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `payable_amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `cash_mode` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'single' COMMENT 'single|multi',
  `payable_account_id` bigint unsigned DEFAULT NULL,
  `creditor_name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `non_sku_description` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `non_sku_value` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `asset_id` bigint unsigned DEFAULT NULL,
  `asset_category_id` bigint unsigned DEFAULT NULL,
  `asset_account_id` bigint unsigned DEFAULT NULL,
  `inventory_account_id` bigint unsigned DEFAULT NULL,
  `move_id` bigint unsigned DEFAULT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `purchases_entries_name_unique` (`name`),
  KEY `purchases_entries_date_index` (`date`),
  KEY `purchases_entries_partner_id_index` (`partner_id`),
  KEY `purchases_entries_move_id_index` (`move_id`),
  KEY `purchases_entries_company_id_index` (`company_id`),
  KEY `purchases_entries_creator_id_index` (`creator_id`),
  KEY `purchases_entries_deleted_at_index` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchases_entry_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `entry_id` bigint unsigned NOT NULL,
  `kind` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'product' COMMENT 'product|non_sku',
  `product_id` bigint unsigned DEFAULT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `unit` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `qty` decimal(15,4) NOT NULL DEFAULT '1.0000',
  `price_unit` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `subtotal` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `sort` int NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `purchases_entry_items_entry_id_index` (`entry_id`),
  KEY `purchases_entry_items_product_id_index` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Umur ekonomis per aset (opsional; jika 0 pakai milik kategori).
SET @db := DATABASE();
SET @has_assets := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assets_assets'
);
SET @sql := IF(@has_assets = 0 OR EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assets_assets' AND COLUMN_NAME = 'useful_life_months'
  ), 'DO 0',
  'ALTER TABLE `assets_assets` ADD COLUMN `useful_life_months` int unsigned NOT NULL DEFAULT 0 COMMENT ''Umur ekonomis (bulan), 0 = pakai kategori'' AFTER `accumulated_depreciation`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi purchase entries selesai' AS result;
