-- ---------------------------------------------------------------------------
-- Hapus SEMUA data Sales Order & Purchase Order.
--
-- ⚠️  DESTRUKTIF. Backup dulu:
--   docker exec itrust-db sh -c 'MYSQL_PWD=PASSWORD mysqldump -uroot erp' > backup-erp.sql
--
-- JANGAN menempel seluruh isi file ini ke GUI SQL client (DBeaver/phpMyAdmin)
-- yang mengirim multi-statement dalam satu perintah — akan gagal:
--   SQL Error [1064] ... near 'TRUNCATE TABLE `accounts_full_reconciles`' at line 2
--
-- Pakai salah satu:
--
--   A) PHP (disarankan, satu statement per query):
--        php scripts/reset-orders.php            # lihat rencana
--        php scripts/reset-orders.php --yes      # eksekusi
--
--   B) mysql CLI dari terminal (bukan GUI):
--        docker exec -i itrust-db sh -c 'MYSQL_PWD=PASSWORD mysql -uroot erp' \
--          < docker/mysql/reset-orders.sql
--
-- Yang TIDAK dihapus: partners, products, accounts, journals, currencies (master).
-- Data POS (pos_orders) tidak tersentuh; jurnal di accounts_account_moves dipakai
-- bersama — bila POS sudah memakai jurnal, jalankan:
--        php scripts/reset-orders.php --yes --keep-moves
-- ---------------------------------------------------------------------------

SET FOREIGN_KEY_CHECKS = 0;

TRUNCATE TABLE `accounts_partial_reconciles`;
TRUNCATE TABLE `accounts_full_reconciles`;
TRUNCATE TABLE `accounts_accounts_move_payment`;
TRUNCATE TABLE `accounts_account_payments`;

TRUNCATE TABLE `accounts_account_move_lines`;

TRUNCATE TABLE `sales_order_line_invoices`;
TRUNCATE TABLE `sales_order_line_taxes`;
TRUNCATE TABLE `sales_order_invoices`;
TRUNCATE TABLE `sales_order_tags`;
TRUNCATE TABLE `sales_order_options`;
TRUNCATE TABLE `sales_advance_payment_invoice_order_sales`;

TRUNCATE TABLE `purchases_order_line_taxes`;
TRUNCATE TABLE `purchases_order_line_moves`;
TRUNCATE TABLE `purchases_order_account_moves`;
TRUNCATE TABLE `purchases_order_operations`;

TRUNCATE TABLE `sales_order_lines`;
TRUNCATE TABLE `purchases_order_lines`;

TRUNCATE TABLE `sales_orders`;
TRUNCATE TABLE `purchases_orders`;

-- Hapus baris ini bila ingin MEMPERTAHANKAN jurnal (lihat --keep-moves).
TRUNCATE TABLE `accounts_account_moves`;

SET FOREIGN_KEY_CHECKS = 1;

SELECT 'reset sales & purchase order selesai' AS result;
