-- ---------------------------------------------------------------------------
-- Migrasi: lengkapi daftar plugin untuk modul iTrustERP yang belum punya baris.
--
-- Halaman Pengaturan (/settings) mengelola aktif/nonaktif modul lewat tabel
-- `plugins` (`is_active`). Modul berikut belum punya baris plugin sehingga
-- tidak bisa dinonaktifkan dari sana. `INSERT IGNORE` aman dijalankan ulang
-- (kolom `name` unik).
-- ---------------------------------------------------------------------------

INSERT IGNORE INTO `plugins`
  (`name`, `author`, `summary`, `description`, `latest_version`, `license`, `is_active`, `is_installed`, `sort`, `created_at`, `updated_at`)
VALUES
  ('expenses',      'Aureus ERP', 'Modul expenses iTrustERP',      'Pengeluaran & reimbursement karyawan', '1.0.0', 'MIT', 1, 1, 21, NOW(), NOW()),
  ('payroll',       'Aureus ERP', 'Modul payroll iTrustERP',       'Penggajian karyawan',                  '1.0.0', 'MIT', 1, 1, 22, NOW(), NOW()),
  ('funds',         'Aureus ERP', 'Modul funds iTrustERP',         'Dana accounting & dana kas',           '1.0.0', 'MIT', 1, 1, 23, NOW(), NOW()),
  ('assets',        'Aureus ERP', 'Modul assets iTrustERP',        'Aset perusahaan',                      '1.0.0', 'MIT', 1, 1, 24, NOW(), NOW()),
  ('chatter',       'Aureus ERP', 'Modul chatter iTrustERP',       'Diskusi & aktivitas',                  '1.0.0', 'MIT', 1, 1, 25, NOW(), NOW()),
  ('system',        'Aureus ERP', 'Modul system iTrustERP',        'Pengaturan sistem (plugin, table view)', '1.0.0', 'MIT', 1, 1, 26, NOW(), NOW()),
  ('master',        'Aureus ERP', 'Modul master iTrustERP',        'Master data (mata uang, negara, satuan)', '1.0.0', 'MIT', 1, 1, 27, NOW(), NOW());

SELECT 'migrasi module plugins selesai' AS result;
