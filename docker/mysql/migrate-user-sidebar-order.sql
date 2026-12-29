-- ---------------------------------------------------------------------------
-- Migrasi: urutan menu sidebar per pengguna.
--
-- Menambah kolom `user_settings.sidebar_order` (JSON):
--   { "groups": ["key", ...], "items": { "group_key": ["href", ...] } }
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'user_settings' AND COLUMN_NAME = 'sidebar_order'
  ), 'DO 0',
  'ALTER TABLE `user_settings` ADD COLUMN `sidebar_order` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi sidebar order selesai' AS result;
