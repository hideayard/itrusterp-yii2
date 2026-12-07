-- ---------------------------------------------------------------------------
-- Migrasi: modul Dana (dana accounting & dana kas).
--
-- Aturan bisnis:
--   * Pengeluaran memakai dana accounting lebih dulu sampai habis.
--   * Bila saldo accounting tidak cukup, sisa kebutuhan diajukan sebagai
--     permintaan dana kas yang harus disetujui (state draft/submitted/...).
--   * Setiap pemasukan wajib memenuhi dana kas lebih dulu (sampai
--     `target_balance` kas terpenuhi); sisanya baru masuk ke dana accounting.
--
-- Tabel:
--   funds_accounts      - dua kantong dana (accounting | kas) + saldo
--   funds_transactions  - buku besar mutasi dana
--   funds_requests      - permintaan pemakaian dana kas (dengan approval)
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-funds.sql
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `funds_accounts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL
      COMMENT 'accounting|kas',
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `balance` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `target_balance` decimal(15,4) NOT NULL DEFAULT '0.0000'
      COMMENT 'Dana kas yang wajib dipenuhi lebih dulu dari setiap pemasukan',
  `account_id` bigint unsigned DEFAULT NULL COMMENT 'Akun GL terkait (accounts_accounts)',
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `funds_accounts_code_unique` (`code`),
  KEY `funds_accounts_company_id_index` (`company_id`),
  KEY `funds_accounts_creator_id_index` (`creator_id`),
  KEY `funds_accounts_deleted_at_index` (`deleted_at`),
  CONSTRAINT `funds_accounts_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_accounts_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_accounts_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `funds_transactions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fund_account_id` bigint unsigned DEFAULT NULL,
  `direction` varchar(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'in'
      COMMENT 'in|out',
  `category` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'adjustment'
      COMMENT 'income|expense|kas_request|adjustment',
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `balance_after` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `date` date DEFAULT NULL,
  `description` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_type` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `source_id` bigint unsigned DEFAULT NULL,
  `request_id` bigint unsigned DEFAULT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `funds_transactions_fund_account_id_index` (`fund_account_id`),
  KEY `funds_transactions_direction_index` (`direction`),
  KEY `funds_transactions_category_index` (`category`),
  KEY `funds_transactions_date_index` (`date`),
  KEY `funds_transactions_company_id_index` (`company_id`),
  KEY `funds_transactions_deleted_at_index` (`deleted_at`),
  CONSTRAINT `funds_transactions_fund_account_id_foreign` FOREIGN KEY (`fund_account_id`) REFERENCES `funds_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_transactions_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_transactions_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `funds_requests` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `title` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `reason` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `fund_account_id` bigint unsigned DEFAULT NULL COMMENT 'Dana yang diminta (default: kas)',
  `state` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft'
      COMMENT 'draft|submitted|approved|rejected|paid|cancelled',
  `date` date DEFAULT NULL,
  `requested_by` bigint unsigned DEFAULT NULL,
  `approved_by` bigint unsigned DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `funds_requests_fund_account_id_index` (`fund_account_id`),
  KEY `funds_requests_state_index` (`state`),
  KEY `funds_requests_date_index` (`date`),
  KEY `funds_requests_requested_by_index` (`requested_by`),
  KEY `funds_requests_approved_by_index` (`approved_by`),
  KEY `funds_requests_company_id_index` (`company_id`),
  KEY `funds_requests_deleted_at_index` (`deleted_at`),
  CONSTRAINT `funds_requests_fund_account_id_foreign` FOREIGN KEY (`fund_account_id`) REFERENCES `funds_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_requests_requested_by_foreign` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_requests_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_requests_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `funds_requests_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed dua kantong dana (hanya bila belum ada). Target kas default Rp 1.000.000;
-- ubah lewat menu Dana (atau /manage/fund-account) sesuai kebutuhan kantor.
INSERT INTO `funds_accounts` (`code`, `name`, `balance`, `target_balance`, `is_active`, `created_at`, `updated_at`)
SELECT * FROM (
  SELECT 'accounting' AS code, 'Dana Accounting' AS name, 0 AS balance, 0 AS target_balance, 1 AS is_active, NOW() AS created_at, NOW() AS updated_at
  UNION ALL SELECT 'kas', 'Dana Kas', 0, 1000000, 1, NOW(), NOW()
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `funds_accounts` LIMIT 1);

SELECT 'migrasi funds selesai' AS result;
