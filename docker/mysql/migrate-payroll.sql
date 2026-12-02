-- ---------------------------------------------------------------------------
-- Migrasi: modul Payroll (gaji karyawan).
--
-- Membuat:
--   payroll_salary_components   - master komponen gaji (tunjangan/potongan)
--   payroll_employee_salaries   - gaji pokok karyawan (kontrak)
--   payroll_payslips            - slip gaji per periode
--   payroll_payslip_lines       - rincian komponen per slip
--
-- Gaji TIDAK dicatat sebagai Purchase Order: PO untuk pengadaan ke vendor.
--
-- Idempoten — aman dijalankan berulang.
--
-- Pakai (Docker, dari root repo aureuserp-yii2):
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-payroll.sql
-- ---------------------------------------------------------------------------

-- payroll_salary_components
CREATE TABLE IF NOT EXISTS `payroll_salary_components` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `type` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'earning' COMMENT 'earning|deduction',
  `computation` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'fixed' COMMENT 'fixed|percent',
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000' COMMENT 'Nominal tetap',
  `percent` decimal(7,4) NOT NULL DEFAULT '0.0000' COMMENT 'Persen dari gaji pokok (computation=percent)',
  `taxable` tinyint(1) NOT NULL DEFAULT 1,
  `account_id` bigint unsigned DEFAULT NULL COMMENT 'Akun beban/utang terkait',
  `company_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `payroll_salary_components_company_id_index` (`company_id`),
  KEY `payroll_salary_components_account_id_index` (`account_id`),
  KEY `payroll_salary_components_creator_id_index` (`creator_id`),
  KEY `payroll_salary_components_deleted_at_index` (`deleted_at`),
  CONSTRAINT `payroll_salary_components_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_salary_components_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_salary_components_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payroll_employee_salaries
CREATE TABLE IF NOT EXISTS `payroll_employee_salaries` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `employee_id` bigint unsigned NOT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `base_salary` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `payment_frequency` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'monthly' COMMENT 'monthly|biweekly|weekly',
  `effective_date` date DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `payroll_employee_salaries_employee_id_index` (`employee_id`),
  KEY `payroll_employee_salaries_company_id_index` (`company_id`),
  KEY `payroll_employee_salaries_currency_id_index` (`currency_id`),
  KEY `payroll_employee_salaries_deleted_at_index` (`deleted_at`),
  CONSTRAINT `payroll_employee_salaries_employee_id_foreign` FOREIGN KEY (`employee_id`) REFERENCES `employees_employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `payroll_employee_salaries_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_employee_salaries_currency_id_foreign` FOREIGN KEY (`currency_id`) REFERENCES `currencies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_employee_salaries_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payroll_payslips
CREATE TABLE IF NOT EXISTS `payroll_payslips` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `employee_id` bigint unsigned NOT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `period_start` date DEFAULT NULL,
  `period_end` date DEFAULT NULL,
  `payment_date` date DEFAULT NULL,
  `state` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft' COMMENT 'draft|confirmed|paid|cancelled',
  `basic_salary` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `total_earnings` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `total_deductions` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `net_salary` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `notes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `creator_id` bigint unsigned DEFAULT NULL,
  `confirmed_by` bigint unsigned DEFAULT NULL,
  `confirmed_at` datetime DEFAULT NULL,
  `paid_at` datetime DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `payroll_payslips_employee_id_index` (`employee_id`),
  KEY `payroll_payslips_company_id_index` (`company_id`),
  KEY `payroll_payslips_currency_id_index` (`currency_id`),
  KEY `payroll_payslips_state_index` (`state`),
  KEY `payroll_payslips_period_start_index` (`period_start`),
  KEY `payroll_payslips_deleted_at_index` (`deleted_at`),
  CONSTRAINT `payroll_payslips_employee_id_foreign` FOREIGN KEY (`employee_id`) REFERENCES `employees_employees` (`id`) ON DELETE CASCADE,
  CONSTRAINT `payroll_payslips_company_id_foreign` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_payslips_currency_id_foreign` FOREIGN KEY (`currency_id`) REFERENCES `currencies` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_payslips_confirmed_by_foreign` FOREIGN KEY (`confirmed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_payslips_creator_id_foreign` FOREIGN KEY (`creator_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- payroll_payslip_lines
CREATE TABLE IF NOT EXISTS `payroll_payslip_lines` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `payslip_id` bigint unsigned NOT NULL,
  `component_id` bigint unsigned DEFAULT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `type` varchar(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'earning' COMMENT 'earning|deduction',
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `account_id` bigint unsigned DEFAULT NULL,
  `sort` int NOT NULL DEFAULT 0,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `payroll_payslip_lines_payslip_id_index` (`payslip_id`),
  KEY `payroll_payslip_lines_component_id_index` (`component_id`),
  KEY `payroll_payslip_lines_account_id_index` (`account_id`),
  KEY `payroll_payslip_lines_deleted_at_index` (`deleted_at`),
  CONSTRAINT `payroll_payslip_lines_payslip_id_foreign` FOREIGN KEY (`payslip_id`) REFERENCES `payroll_payslips` (`id`) ON DELETE CASCADE,
  CONSTRAINT `payroll_payslip_lines_component_id_foreign` FOREIGN KEY (`component_id`) REFERENCES `payroll_salary_components` (`id`) ON DELETE SET NULL,
  CONSTRAINT `payroll_payslip_lines_account_id_foreign` FOREIGN KEY (`account_id`) REFERENCES `accounts_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed komponen default (hanya jika tabel masih kosong).
INSERT INTO `payroll_salary_components` (`name`, `code`, `type`, `computation`, `amount`, `percent`, `taxable`, `account_id`, `is_active`, `sort`, `created_at`, `updated_at`)
SELECT * FROM (
  SELECT 'Tunjangan Transport' AS name, 'TRANSPORT' AS code, 'earning' AS type, 'fixed' AS computation, 0 AS amount, 0 AS percent, 1 AS taxable, 37 AS account_id, 1 AS is_active, 10 AS sort, NOW() AS created_at, NOW() AS updated_at
  UNION ALL SELECT 'Tunjangan Makan', 'MEAL', 'earning', 'fixed', 0, 0, 1, 37, 1, 20, NOW(), NOW()
  UNION ALL SELECT 'BPJS Karyawan', 'BPJS', 'deduction', 'percent', 0, 2.0000, 0, 20, 1, 30, NOW(), NOW()
  UNION ALL SELECT 'PPh 21', 'PPH21', 'deduction', 'percent', 0, 5.0000, 0, 20, 1, 40, NOW(), NOW()
) AS seed
WHERE NOT EXISTS (SELECT 1 FROM `payroll_salary_components` LIMIT 1);

SELECT 'migrasi payroll selesai' AS result;
