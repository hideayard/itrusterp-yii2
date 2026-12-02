-- ---------------------------------------------------------------------------
-- Hapus data Sales Order & Purchase Order memakai DELETE (bukan TRUNCATE).
--
-- Kenapa DELETE: hampir semua FK ke sales_orders / purchases_orders bersifat
-- ON DELETE CASCADE, jadi menghapus header otomatis membersihkan baris, invoice,
-- tag, dan opsinya. TRUNCATE tidak menjalankan CASCADE sehingga harus mematikan
-- FOREIGN_KEY_CHECKS — dan itulah yang membuatnya gagal bila ditempel ke GUI
-- SQL client (error 1064 / "Cannot truncate a table referenced in a FK").
--
-- URUTAN PENTING: hapus dulu yang MERUJUK, baru yang DIRUJUK.
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------- TAHAP 1
-- Lepaskan referensi NO ACTION yang akan MEMBLOKIR penghapusan order.
-- Tabel inventori tetap ada; hanya tautannya yang dikosongkan.
UPDATE `inventories_moves`              SET `sale_order_line_id` = NULL     WHERE `sale_order_line_id` IS NOT NULL;
UPDATE `inventories_moves`              SET `purchase_order_line_id` = NULL WHERE `purchase_order_line_id` IS NOT NULL;
UPDATE `inventories_operations`         SET `sale_order_id` = NULL          WHERE `sale_order_id` IS NOT NULL;
UPDATE `inventories_procurement_groups` SET `sale_order_id` = NULL          WHERE `sale_order_id` IS NOT NULL;

-- ---------------------------------------------------------------- TAHAP 2
-- Rekonsiliasi MERUJUK move_lines & moves, jadi harus dihapus lebih dulu.
DELETE FROM `accounts_partial_reconciles`;
DELETE FROM `accounts_full_reconciles`;

-- ---------------------------------------------------------------- TAHAP 3
-- Pivot pembayaran (CASCADE dari moves/payments, tapi hapus eksplisit agar jelas).
DELETE FROM `accounts_accounts_move_payment`;

-- ---------------------------------------------------------------- TAHAP 4
-- Header order. Turunan ini ikut terhapus otomatis (ON DELETE CASCADE):
--   sales_order_lines, sales_order_invoices, sales_order_tags, sales_order_options,
--   sales_advance_payment_invoice_order_sales, sales_order_line_taxes
DELETE FROM `sales_orders`;

--   purchases_order_lines, purchases_order_account_moves, purchases_order_operations,
--   purchases_order_line_taxes, purchases_order_line_moves
DELETE FROM `purchases_orders`;

-- ---------------------------------------------------------------- TAHAP 5
-- Jurnal. accounts_account_move_lines.move_id = CASCADE → baris ikut terhapus.
DELETE FROM `accounts_account_moves`;

-- ---------------------------------------------------------------- TAHAP 6
-- Pembayaran (terakhir, karena moves/lines merujuk payment_id dengan SET NULL).
DELETE FROM `accounts_account_payments`;

SELECT 'hapus sales & purchase order selesai' AS result;
