-- ---------------------------------------------------------------------------
-- Migrasi: kolom `deleted_at` untuk tabel jurnal Accounting.
--
-- Kenapa perlu: modul Cashflow & dashboard Accounting membaca
-- `accounts_account_move_lines` / `accounts_account_moves`. Pada dump lama kedua
-- tabel sudah punya `deleted_at`, tetapi kolom itu TIDAK pernah dibuat oleh
-- migrasi — instalasi yang dibangun dari migrasi saja bisa tidak memilikinya,
-- dan query apa pun yang menyentuh kolom tersebut gagal
-- ("Unknown column 'deleted_at' in 'where clause'").
--
-- Migrasi ini memastikan kolomnya ada (tanpa mengubah data yang sudah berjalan).
-- Sifat: IDEMPOTEN.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'accounts_account_move_lines' AND COLUMN_NAME = 'deleted_at') = 0,
  'ALTER TABLE `accounts_account_move_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `accounts_account_move_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''accounts_account_move_lines.deleted_at sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'accounts_account_moves' AND COLUMN_NAME = 'deleted_at') = 0,
  'ALTER TABLE `accounts_account_moves` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `accounts_account_moves_deleted_at_index` (`deleted_at`)',
  'SELECT ''accounts_account_moves.deleted_at sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Tabel pemetaan jurnal→akun & jurnal dipakai fitur akuntansi; amankan juga.
SET @sql := IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'accounts_journals' AND COLUMN_NAME = 'deleted_at') = 0,
  'ALTER TABLE `accounts_journals` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `accounts_journals_deleted_at_index` (`deleted_at`)',
  'SELECT ''accounts_journals.deleted_at sudah ada'' AS info'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT 'migrasi kolom jurnal selesai' AS result;
