-- Snapshot JSON untuk TV JWS (sinkronisasi pusat).
-- Endpoint: GET/PUT/POST /admin/api/v1/jws-tv/snapshot
CREATE TABLE IF NOT EXISTS `jws_tv_snapshots` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `snapshot_key` VARCHAR(64) NOT NULL,
  `payload` LONGTEXT NOT NULL,
  `version` VARCHAR(64) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_jws_tv_snapshot_key` (`snapshot_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
