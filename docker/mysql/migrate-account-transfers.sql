-- ---------------------------------------------------------------------------
-- Migrasi: modul Transfer Rekening (pindah dana antar akun kas/bank).
--
--   account_transfers - riwayat transfer + tautan jurnal (move_id)
--
-- Idempoten — aman dijalankan berulang.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `account_transfers` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `reference` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `date` date NOT NULL,
  `from_account_id` bigint unsigned NOT NULL,
  `to_account_id` bigint unsigned NOT NULL,
  `amount` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `admin_fee` decimal(15,4) NOT NULL DEFAULT '0.0000',
  `admin_account_id` bigint unsigned DEFAULT NULL,
  `description` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci,
  `move_id` bigint unsigned DEFAULT NULL,
  `company_id` bigint unsigned DEFAULT NULL,
  `currency_id` bigint unsigned DEFAULT NULL,
  `creator_id` bigint unsigned DEFAULT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `account_transfers_reference_unique` (`reference`),
  KEY `account_transfers_date_index` (`date`),
  KEY `account_transfers_from_account_id_index` (`from_account_id`),
  KEY `account_transfers_to_account_id_index` (`to_account_id`),
  KEY `account_transfers_move_id_index` (`move_id`),
  KEY `account_transfers_company_id_index` (`company_id`),
  KEY `account_transfers_deleted_at_index` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT 'migrasi account transfers selesai' AS result;
