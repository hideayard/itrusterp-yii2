-- ---------------------------------------------------------------------------
-- Migrasi: kolom nominal IDR untuk Sales Order & Purchase Order
--
-- Base/reporting currency = IDR. Setiap order menyimpan nilai mata uang asli
-- (kolom amount_* / *_amount) dan padanannya dalam IDR (kolom *_idr),
-- supaya dashboard bisa menjumlahkan semuanya dalam satu mata uang.
--
-- Sifat: IDEMPOTEN.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_orders' AND COLUMN_NAME = 'amount_total_idr') = 0,
  'ALTER TABLE `sales_orders`
     ADD COLUMN `amount_untaxed_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `amount_total`,
     ADD COLUMN `amount_tax_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `amount_untaxed_idr`,
     ADD COLUMN `amount_total_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `amount_tax_idr`',
  'SELECT ''sales_orders idr columns sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_orders' AND COLUMN_NAME = 'total_amount_idr') = 0,
  'ALTER TABLE `purchases_orders`
     ADD COLUMN `untaxed_amount_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `total_amount`,
     ADD COLUMN `tax_amount_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `untaxed_amount_idr`,
     ADD COLUMN `total_amount_idr` decimal(15,4) NOT NULL DEFAULT 0 AFTER `tax_amount_idr`',
  'SELECT ''purchases_orders idr columns sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'migrasi idr columns selesai' AS result;
