-- ---------------------------------------------------------------------------
-- Migrasi: kolom status pembayaran untuk Sales Order & Purchase Order
--
-- Kenapa perlu: docker/mysql/init/erp.sql hanya dijalankan saat volume MySQL
-- masih KOSONG. Pada instalasi yang sudah berjalan, tabel sudah ada tanpa
-- kolom ini -> API mengembalikan "Server Error." saat menyimpan order karena
-- kolom `payment_status` tidak ditemukan.
--
-- Sifat: IDEMPOTEN. Aman dijalankan berulang.
--
-- Cara pakai (dari host, Docker MySQL di port 3307):
--   docker exec -i itrust-db mysql -uroot -p<password> erp < docker/mysql/migrate-payment-status.sql
--
-- Atau tanpa mengetik password di command (pakai MYSQL_PWD):
--   docker exec -e MYSQL_PWD=<password> -i itrust-db mysql -uroot erp < docker/mysql/migrate-payment-status.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'sales_orders' AND COLUMN_NAME = 'payment_status') = 0,
  'ALTER TABLE `sales_orders` ADD COLUMN `payment_status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''not_paid'' COMMENT ''Payment Status'' AFTER `invoice_status`',
  'SELECT ''sales_orders.payment_status sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'purchases_orders' AND COLUMN_NAME = 'payment_status') = 0,
  'ALTER TABLE `purchases_orders` ADD COLUMN `payment_status` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''not_paid'' AFTER `invoice_status`',
  'SELECT ''purchases_orders.payment_status sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'migrasi payment_status selesai' AS result;
