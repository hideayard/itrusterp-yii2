-- ---------------------------------------------------------------------------
-- Migrasi: penanda produk POS (`products_products.available_in_pos`).
--
-- Produk dengan available_in_pos = 1 khusus untuk kasir POS.
-- Produk non-POS (0) dipakai untuk sistem perusahaan (pembelian, penjualan,
-- persediaan, dll). Migrasi ini menormalkan data lama: hanya produk yang
-- sebelumnya terhubung ke kategori POS yang ditandai POS.
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'products_products' AND COLUMN_NAME = 'available_in_pos'
  ), 'DO 0',
  'ALTER TABLE `products_products` ADD COLUMN `available_in_pos` tinyint(1) NOT NULL DEFAULT 0, ADD KEY `products_products_available_in_pos_index` (`available_in_pos`)'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_pos_pivot := (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'pos_category_products'
);

SET @sql := IF(@has_pos_pivot > 0,
  'UPDATE `products_products` p SET `available_in_pos` = IF(EXISTS(SELECT 1 FROM `pos_category_products` cp WHERE cp.product_id = p.id), 1, 0)',
  'UPDATE `products_products` SET `available_in_pos` = 0 WHERE `available_in_pos` IS NULL'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi POS product flag selesai' AS result;
