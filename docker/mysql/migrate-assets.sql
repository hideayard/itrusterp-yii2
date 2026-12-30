-- ---------------------------------------------------------------------------
-- Migrasi: modul Asset (aset perusahaan).
--
-- Membuat tabel:
--   assets_categories  - kategori aset (bergerak / tidak bergerak)
--   assets_assets      - daftar aset perusahaan
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-assets.sql
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `assets_categories` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `mobility` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'bergerak'
      COMMENT 'bergerak|tidak_bergerak',
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `account_asset_id` bigint unsigned DEFAULT NULL COMMENT 'Akun aset (accounts_accounts)',
  `account_depreciation_id` bigint unsigned DEFAULT NULL COMMENT 'Akun akumulasi penyusutan (accounts_accounts)',
  `useful_life_months` int unsigned NOT NULL DEFAULT 0 COMMENT 'Umur ekonomis dalam bulan (0 = tidak disusutkan)',
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `assets_categories_company_id_index` (`company_id`),
  KEY `assets_categories_creator_id_index` (`creator_id`),
  KEY `assets_categories_mobility_index` (`mobility`),
  KEY `assets_categories_deleted_at_index` (`deleted_at`),
  CONSTRAINT `assets_categories_account_asset_id_foreign` FOREIGN KEY (`account_asset_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_categories_account_depreciation_id_foreign` FOREIGN KEY (`account_depreciation_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_categories_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_categories_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `assets_assets` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `serial_number` varchar(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `category_id` bigint unsigned DEFAULT NULL,
  `partner_id` bigint unsigned DEFAULT NULL COMMENT 'Vendor/supplier perolehan',
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `state` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft'
      COMMENT 'draft|in_use|disposed',
  `location` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `acquisition_date` date DEFAULT NULL,
  `acquisition_cost` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `salvage_value` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `accumulated_depreciation` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `opening_move_id` bigint unsigned DEFAULT NULL COMMENT 'Jurnal pembuka Setup Saldo Awal',
  `disposed_at` date DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `assets_assets_category_id_index` (`category_id`),
  KEY `assets_assets_partner_id_index` (`partner_id`),
  KEY `assets_assets_company_id_index` (`company_id`),
  KEY `assets_assets_currency_id_index` (`currency_id`),
  KEY `assets_assets_state_index` (`state`),
  KEY `assets_assets_acquisition_date_index` (`acquisition_date`),
  KEY `assets_assets_creator_id_index` (`creator_id`),
  KEY `assets_assets_deleted_at_index` (`deleted_at`),
  KEY `assets_assets_opening_move_id_index` (`opening_move_id`),
  CONSTRAINT `assets_assets_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `assets_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_assets_partner_id_foreign` FOREIGN KEY (`partner_id`) REFERENCES `partners_partners` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_assets_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_assets_currency_id_foreign` FOREIGN KEY (`currency_id`) REFERENCES `currencies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `assets_assets_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed kategori default: satu contoh tiap kategori (hanya bila tabel masih kosong).
INSERT INTO `assets_categories` (`name`, `code`, `mobility`, `description`, `useful_life_months`, `is_active`, `created_at`, `updated_at`)
SELECT * FROM (
  SELECT 'Peralatan Kantor' AS name, 'OFFICE-EQ' AS code, 'bergerak' AS mobility,
         'Komputer, printer, perabot yang mudah dipindahkan' AS description, 48 AS useful_life_months, 1 AS is_active,
         NOW() AS created_at, NOW() AS updated_at
  UNION ALL SELECT 'Kendaraan', 'VEHICLE', 'bergerak', 'Mobil, motor, dan alat angkut operasional', 96, 1, NOW(), NOW()
  UNION ALL SELECT 'Bangunan', 'BUILDING', 'tidak_bergerak', 'Gedung, gudang, dan bangunan kantor', 240, 1, NOW(), NOW()
  UNION ALL SELECT 'Tanah', 'LAND', 'tidak_bergerak', 'Lahan tanpa penyusutan', 0, 1, NOW(), NOW()
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `assets_categories` LIMIT 1);

SELECT 'migrasi assets selesai' AS result;
