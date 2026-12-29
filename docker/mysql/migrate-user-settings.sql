-- ---------------------------------------------------------------------------
-- Migrasi: pengaturan per pengguna (tema & modul yang disembunyikan).
--
-- Tabel `user_settings` menyimpan preferensi UI milik satu user:
--   theme           - ocean | default (Ruby Red) | forest
--   hidden_modules  - JSON array kunci modul yang disembunyikan di sidebar
--   sidebar_order   - JSON urutan & visibilitas sub menu sidebar (lihat migrate-user-sidebar-order.sql)
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-user-settings.sql
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `user_settings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` bigint unsigned NOT NULL,
  `theme` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ocean',
  `hidden_modules` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `sidebar_order` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_settings_user_id_unique` (`user_id`),
  CONSTRAINT `user_settings_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'migrasi user settings selesai' AS result;
