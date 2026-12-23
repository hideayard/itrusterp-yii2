-- ---------------------------------------------------------------------------
-- Migrasi: master data Customer, Vendor, dan Proyek (tiru menu Database /proyek).
--
--   partners_partners.nitku        - NITKU (opsional, dipakai bukti potong PPh)
--   projects_projects.code         - Kode proyek
--   projects_projects.contract_value - Nilai kontrak
--   projects_projects.budget_amount  - Anggaran biaya
--
-- Juga menandai partner lama yang sudah punya transaksi sebagai customer/vendor
-- agar muncul di halaman Database. Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partners_partners' AND COLUMN_NAME = 'nitku'
  ), 'DO 0',
  'ALTER TABLE `partners_partners` ADD COLUMN `nitku` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `tax_id`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partners_partners' AND COLUMN_NAME = 'contact_text'
  ), 'DO 0',
  'ALTER TABLE `partners_partners` ADD COLUMN `contact_text` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `nitku`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects_projects' AND COLUMN_NAME = 'code'
  ), 'DO 0',
  'ALTER TABLE `projects_projects` ADD COLUMN `code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL AFTER `name`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects_projects' AND COLUMN_NAME = 'contract_value'
  ), 'DO 0',
  'ALTER TABLE `projects_projects` ADD COLUMN `contract_value` decimal(15,4) NOT NULL DEFAULT ''0.0000'' AFTER `code`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects_projects' AND COLUMN_NAME = 'budget_amount'
  ), 'DO 0',
  'ALTER TABLE `projects_projects` ADD COLUMN `budget_amount` decimal(15,4) NOT NULL DEFAULT ''0.0000'' AFTER `contract_value`'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Pastikan kolom deleted_at ada pada tabel yang dipakai service/importer ERP.
-- Database server lama kadang belum memilikinya (mis. accounts_accounts).
SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'accounts_accounts' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `accounts_accounts` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `accounts_accounts_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'partners_partners' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `partners_partners` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `partners_partners_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'projects_projects' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `projects_projects` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `projects_projects_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'products_products' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `products_products` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_products_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'products_categories' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `products_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_categories_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'assets_categories' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `assets_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `assets_categories_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'inventories_locations' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `inventories_locations` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `inventories_locations_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'inventories_product_quantities' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `inventories_product_quantities` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `inventories_product_quantities_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'expenses_categories' AND COLUMN_NAME = 'deleted_at'
  ), 'DO 0',
  'ALTER TABLE `expenses_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `expenses_categories_deleted_at_index` (`deleted_at`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill klasifikasi partner dari riwayat transaksi lama.
UPDATE `partners_partners` p
SET p.customer_rank = 1
WHERE (p.customer_rank IS NULL OR p.customer_rank = 0)
  AND p.deleted_at IS NULL
  AND EXISTS (
    SELECT 1 FROM `accounts_account_moves` m
    WHERE m.partner_id = p.id
      AND m.move_type = 'out_invoice'
      AND m.state = 'posted'
      AND m.deleted_at IS NULL
  );

UPDATE `partners_partners` p
SET p.supplier_rank = 1
WHERE (p.supplier_rank IS NULL OR p.supplier_rank = 0)
  AND p.deleted_at IS NULL
  AND EXISTS (
    SELECT 1 FROM `accounts_account_moves` m
    WHERE m.partner_id = p.id
      AND m.move_type = 'in_invoice'
      AND m.state = 'posted'
      AND m.deleted_at IS NULL
  );

SELECT 'migrasi database master selesai' AS result;
