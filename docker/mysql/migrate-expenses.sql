-- ---------------------------------------------------------------------------
-- Migrasi: modul Expenses (pengeluaran / reimbursement karyawan).
--
-- Membuat tabel:
--   expenses_categories  - kategori pengeluaran (opsional akun default)
--   expenses_expenses    - transaksi pengeluaran
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-expenses.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

-- expenses_categories
CREATE TABLE IF NOT EXISTS `expenses_categories` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `account_id` bigint unsigned DEFAULT NULL COMMENT 'Akun beban default (accounts_accounts)',
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `expenses_categories_company_id_index` (`company_id`),
  KEY `expenses_categories_account_id_index` (`account_id`),
  KEY `expenses_categories_creator_id_index` (`creator_id`),
  KEY `expenses_categories_deleted_at_index` (`deleted_at`),
  CONSTRAINT `expenses_categories_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_categories_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_categories_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- expenses_expenses
CREATE TABLE IF NOT EXISTS `expenses_expenses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `category_id` bigint unsigned DEFAULT NULL,
  `employee_id` bigint unsigned DEFAULT NULL COMMENT 'Karyawan yang mengajukan/menerima pengeluaran',
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `account_id` bigint unsigned DEFAULT NULL COMMENT 'Akun beban (accounts_accounts)',
  `journal_id` bigint unsigned DEFAULT NULL COMMENT 'Jurnal pembayaran (opsional)',
  `payment_mode` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'own_account' COMMENT 'own_account|company_account',
  `type` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'employee' COMMENT 'employee|asset_repair',
  `state` varchar(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft' COMMENT 'draft|submitted|approved|rejected|paid|cancelled',
  `date` date DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `approved_by` bigint unsigned DEFAULT NULL,
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Perencanaan (rencana biaya)',
  `actual_amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Realisasi biaya (0 = belum diisi)',
  `fund_committed_amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Dana accounting yang dicadangkan saat disetujui',
  `returned_amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Sisa perencanaan yang dikembalikan ke dana accounting',
  `fund_request_id` bigint unsigned DEFAULT NULL COMMENT 'Permintaan dana kas bila accounting kurang (funds_requests)',
  `settled_at` datetime DEFAULT NULL COMMENT 'Waktu realisasi diselesaikan (sisa dikembalikan)',
  `receipt_reference` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `expenses_expenses_category_id_index` (`category_id`),
  KEY `expenses_expenses_employee_id_index` (`employee_id`),
  KEY `expenses_expenses_company_id_index` (`company_id`),
  KEY `expenses_expenses_currency_id_index` (`currency_id`),
  KEY `expenses_expenses_account_id_index` (`account_id`),
  KEY `expenses_expenses_journal_id_index` (`journal_id`),
  KEY `expenses_expenses_approved_by_index` (`approved_by`),
  KEY `expenses_expenses_creator_id_index` (`creator_id`),
  KEY `expenses_expenses_state_index` (`state`),
  KEY `expenses_expenses_type_index` (`type`),
  KEY `expenses_expenses_date_index` (`date`),
  KEY `expenses_expenses_deleted_at_index` (`deleted_at`),
  CONSTRAINT `expenses_expenses_category_id_foreign` FOREIGN KEY (`category_id`) REFERENCES `expenses_categories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_employee_id_foreign` FOREIGN KEY (`employee_id`) REFERENCES `employees_employees` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_currency_id_foreign` FOREIGN KEY (`currency_id`) REFERENCES `currencies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_journal_id_foreign` FOREIGN KEY (`journal_id`) REFERENCES `accounts_journals` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_approved_by_foreign` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `expenses_expenses_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed kategori default (hanya jika tabel masih kosong).
INSERT INTO `expenses_categories` (`name`, `code`, `description`, `account_id`, `is_active`, `created_at`, `updated_at`)
SELECT * FROM (
  SELECT 'Reimbursement Karyawan' AS name, 'REIMB' AS code, 'Penggantian biaya yang dibayar karyawan' AS description, 33 AS account_id, 1 AS is_active, NOW() AS created_at, NOW() AS updated_at
  UNION ALL SELECT 'Transportasi', 'TRANS', 'Biaya transportasi/perjalanan dinas', 42, 1, NOW(), NOW()
  UNION ALL SELECT 'Konsumsi', 'MEAL', 'Biaya makan/minum operasional', 33, 1, NOW(), NOW()
  UNION ALL SELECT 'Perlengkapan Kantor', 'SUPPL', 'Perlengkapan/ATK kantor', 33, 1, NOW(), NOW()
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `expenses_categories` LIMIT 1);

SELECT 'migrasi expenses selesai' AS result;
