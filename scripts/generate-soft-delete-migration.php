<?php
/**
 * Menghasilkan migrasi SQL: tambah kolom `deleted_at` ke semua tabel bisnis
 * yang belum memilikinya. Idempoten (aman dijalankan berulang).
 *
 * Pemakaian:
 *   php scripts/generate-soft-delete-migration.php > docker/mysql/migrate-soft-delete.sql
 */

$host = getenv('AUREUS_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('AUREUS_DB_PORT') ?: 3307);
$dbName = getenv('AUREUS_DB') ?: 'erp';
$user = getenv('AUREUS_DB_USER') ?: 'root';
$pass = getenv('AUREUS_DB_PASSWORD') ?: 'root_password';

/** Tabel infrastruktur: tidak perlu soft delete. */
$exclude = [
    // framework / queue / cache / sesi
    'migrations', 'jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks',
    'sessions', 'password_reset_tokens', 'personal_access_tokens', 'notifications',
    'exports', 'imports', 'failed_import_rows', 'email_logs', 'settings', 'sequences',
    // auth / RBAC (dikelola terpisah)
    'permissions', 'roles', 'model_has_permissions', 'model_has_roles', 'role_has_permissions',
    'user_invitations', 'user_team', 'user_allowed_companies',
    // pivot / relasi murni
    'accounts_account_account_tags', 'accounts_account_companies', 'accounts_account_journals',
    'accounts_accounts_move_line_taxes', 'accounts_accounts_move_payment',
    'accounts_accounts_move_reversal_move', 'accounts_accounts_move_reversal_new_move',
    'accounts_fiscal_position_accounts', 'accounts_fiscal_position_taxes',
    'accounts_journal_accounts', 'accounts_product_supplier_taxes', 'accounts_product_taxes',
    'accounts_tax_partition_lines', 'accounts_tax_taxes',
    'accounts_account_payment_register_move_lines',
    'inventories_category_routes', 'inventories_move_destinations', 'inventories_route_moves',
    'inventories_route_packagings', 'inventories_route_warehouses',
    'inventories_package_destinations', 'inventories_product_routes',
    'inventories_putaway_rule_package_types', 'inventories_scrap_tags',
    'maintenance_team_users', 'manufacturing_work_center_tag',
    'partners_partner_company_properties', 'partners_partner_tag',
    'pos_category_products', 'pos_config_categories', 'pos_config_fiscal_positions',
    'pos_config_floors', 'pos_config_payment_methods', 'pos_config_price_lists',
    'pos_config_printers', 'pos_config_bills', 'pos_order_line_attribute_values',
    'pos_order_line_lots', 'pos_order_line_taxes', 'pos_printer_categories',
    'products_category_company_accounts', 'products_product_attribute_values',
    'products_product_company_accounts', 'products_product_price_lists',
    'products_product_suppliers', 'products_product_tag', 'products_price_rule_items',
    'projects_project_tag', 'projects_task_tag', 'projects_task_users',
    'projects_user_project_favorites', 'quick_navigation_favorites',
    'recruitments_applicant_applicant_categories', 'recruitments_applicant_interviewers',
    'recruitments_candidate_applicant_categories', 'recruitments_candidate_skills',
    'recruitments_job_position_interviewers', 'recruitments_stages_jobs',
    'sales_order_line_invoices', 'sales_order_line_taxes', 'sales_order_tags',
    'purchases_order_line_moves', 'purchases_order_line_taxes',
    'table_view_favorites', 'time_off_user_leave_types', 'employees_employee_categories',
    'activity_type_suggestions', 'calendar_attendances', 'job_position_skills',
];

try {
    $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
} catch (\Throwable $e) {
    fwrite(STDERR, "Gagal konek: " . $e->getMessage() . "\n");
    exit(1);
}

$tables = $pdo->query(
    "SELECT TABLE_NAME FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
     ORDER BY TABLE_NAME"
)->fetchAll(PDO::FETCH_COLUMN);

$missing = [];
foreach ($tables as $table) {
    if (in_array($table, $exclude, true)) {
        continue;
    }
    $has = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $pdo->quote($table) .
        " AND COLUMN_NAME = 'deleted_at'"
    )->fetchColumn();

    if ($has === 0) {
        $missing[] = $table;
    }
}

$out = [];
$out[] = '-- ---------------------------------------------------------------------------';
$out[] = '-- Migrasi: soft delete untuk semua tabel bisnis.';
$out[] = '--';
$out[] = '-- Menambah kolom `deleted_at` (NULL = aktif, terisi = terhapus) pada tabel';
$out[] = '-- yang belum memilikinya. Idempoten — aman dijalankan berulang.';
$out[] = '--';
$out[] = '-- Pakai:';
$out[] = "--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \\";
$out[] = '--     < docker/mysql/migrate-soft-delete.sql';
$out[] = '-- ---------------------------------------------------------------------------';
$out[] = '';
$out[] = 'SET @db := DATABASE();';
$out[] = '';

foreach ($missing as $table) {
    $q = $pdo->quote($table);
    // Nama index maksimal 64 karakter → pakai hash pendek bila perlu.
    $indexName = $table . '_deleted_at_index';
    if (strlen($indexName) > 64) {
        $indexName = 'idx_' . substr(sha1($table), 0, 12) . '_deleted_at';
    }
    $out[] = "SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME={$q} AND COLUMN_NAME='deleted_at')=0,";
    $out[] = "  'ALTER TABLE `{$table}` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `{$indexName}` (`deleted_at`)',";
    $out[] = "  'SELECT ''{$table}.deleted_at sudah ada'' AS info');";
    $out[] = 'PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;';
    $out[] = '';
}

$out[] = "SELECT 'migrasi soft delete selesai (" . count($missing) . " tabel)' AS result;";

echo implode("\n", $out) . "\n";
fwrite(STDERR, 'Tabel yang ditambah kolom: ' . count($missing) . "\n");
