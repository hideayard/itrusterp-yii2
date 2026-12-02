-- ---------------------------------------------------------------------------
-- Migrasi: soft delete untuk semua tabel bisnis.
--
-- Menambah kolom `deleted_at` (NULL = aktif, terisi = terhapus) pada tabel
-- yang belum memilikinya. Idempoten — aman dijalankan berulang.
--
-- Pakai:
--   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
--     < docker/mysql/migrate-soft-delete.sql
-- ---------------------------------------------------------------------------

SET @db := DATABASE();

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_bill_of_material_byproduct_attribute_values' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_bill_of_material_byproduct_attribute_values` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `idx_3baac9656c71_deleted_at` (`deleted_at`)',
  'SELECT ''manufacturing_bill_of_material_byproduct_attribute_values.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_bill_of_material_byproducts' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_bill_of_material_byproducts` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_bill_of_material_byproducts_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_bill_of_material_byproducts.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_bill_of_material_line_attribute_values' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_bill_of_material_line_attribute_values` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `idx_2d1860f3cbcc_deleted_at` (`deleted_at`)',
  'SELECT ''manufacturing_bill_of_material_line_attribute_values.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_bill_of_material_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_bill_of_material_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_bill_of_material_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_bill_of_material_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_consumption_warning_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_consumption_warning_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_consumption_warning_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_consumption_warning_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_consumption_warning_order' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_consumption_warning_order` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_consumption_warning_order_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_consumption_warning_order.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_consumption_warnings' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_consumption_warnings` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_consumption_warnings_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_consumption_warnings.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_operation_attribute_values' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_operation_attribute_values` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_operation_attribute_values_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_operation_attribute_values.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_operation_dependencies' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_operation_dependencies` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_operation_dependencies_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_operation_dependencies.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_backorder_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_backorder_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_backorder_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_backorder_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_backorder_order' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_backorder_order` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_backorder_order_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_backorder_order.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_backorders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_backorders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_backorders_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_backorders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_label_types' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_label_types` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_label_types_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_label_types.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_split_batches' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_split_batches` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_split_batches_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_split_batches.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_split_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_split_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_split_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_split_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_order_splits' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_order_splits` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_order_splits_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_order_splits.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_orders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_orders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_orders_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_orders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_unbuild_orders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_unbuild_orders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_unbuild_orders_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_unbuild_orders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_center_alternatives' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_center_alternatives` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_center_alternatives_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_center_alternatives.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_center_capacities' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_center_capacities` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_center_capacities_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_center_capacities.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_center_loss_types' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_center_loss_types` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_center_loss_types_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_center_loss_types.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_center_productivity_logs' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_center_productivity_logs` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_center_productivity_logs_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_center_productivity_logs.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_center_productivity_losses' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_center_productivity_losses` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_center_productivity_losses_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_center_productivity_losses.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_order_dependencies' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_order_dependencies` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_order_dependencies_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_order_dependencies.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='manufacturing_work_orders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `manufacturing_work_orders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `manufacturing_work_orders_deleted_at_index` (`deleted_at`)',
  'SELECT ''manufacturing_work_orders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='partners_titles' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `partners_titles` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `partners_titles_deleted_at_index` (`deleted_at`)',
  'SELECT ''partners_titles.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='payments_payment_methods' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `payments_payment_methods` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `payments_payment_methods_deleted_at_index` (`deleted_at`)',
  'SELECT ''payments_payment_methods.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='payments_payment_tokens' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `payments_payment_tokens` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `payments_payment_tokens_deleted_at_index` (`deleted_at`)',
  'SELECT ''payments_payment_tokens.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='payments_payment_transactions' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `payments_payment_transactions` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `payments_payment_transactions_deleted_at_index` (`deleted_at`)',
  'SELECT ''payments_payment_transactions.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='plugin_dependencies' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `plugin_dependencies` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `plugin_dependencies_deleted_at_index` (`deleted_at`)',
  'SELECT ''plugin_dependencies.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='plugins' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `plugins` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `plugins_deleted_at_index` (`deleted_at`)',
  'SELECT ''plugins.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_bills' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_bills` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_bills_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_bills.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_cash_movements' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_cash_movements` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_cash_movements_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_cash_movements.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_notes' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_notes` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_notes_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_notes.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_order_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_order_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_order_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_order_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_orders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_orders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_orders_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_orders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_payments' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_payments` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_payments_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_payments.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='pos_sessions' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `pos_sessions` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `pos_sessions_deleted_at_index` (`deleted_at`)',
  'SELECT ''pos_sessions.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='products_attribute_options' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `products_attribute_options` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_attribute_options_deleted_at_index` (`deleted_at`)',
  'SELECT ''products_attribute_options.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='products_categories' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `products_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_categories_deleted_at_index` (`deleted_at`)',
  'SELECT ''products_categories.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='products_packagings' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `products_packagings` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_packagings_deleted_at_index` (`deleted_at`)',
  'SELECT ''products_packagings.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='products_product_attributes' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `products_product_attributes` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_product_attributes_deleted_at_index` (`deleted_at`)',
  'SELECT ''products_product_attributes.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='products_product_combinations' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `products_product_combinations` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `products_product_combinations_deleted_at_index` (`deleted_at`)',
  'SELECT ''products_product_combinations.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='projects_milestones' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `projects_milestones` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `projects_milestones_deleted_at_index` (`deleted_at`)',
  'SELECT ''projects_milestones.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_order_account_moves' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_order_account_moves` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_order_account_moves_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_order_account_moves.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_order_groups' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_order_groups` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_order_groups_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_order_groups.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_order_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_order_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_order_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_order_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_order_operations' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_order_operations` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_order_operations_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_order_operations.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_orders' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_orders` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_orders_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_orders.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='purchases_requisition_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `purchases_requisition_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `purchases_requisition_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''purchases_requisition_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='recruitments_applicant_categories' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `recruitments_applicant_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `recruitments_applicant_categories_deleted_at_index` (`deleted_at`)',
  'SELECT ''recruitments_applicant_categories.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='recruitments_degrees' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `recruitments_degrees` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `recruitments_degrees_deleted_at_index` (`deleted_at`)',
  'SELECT ''recruitments_degrees.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='recruitments_refuse_reasons' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `recruitments_refuse_reasons` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `recruitments_refuse_reasons_deleted_at_index` (`deleted_at`)',
  'SELECT ''recruitments_refuse_reasons.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='recruitments_stages' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `recruitments_stages` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `recruitments_stages_deleted_at_index` (`deleted_at`)',
  'SELECT ''recruitments_stages.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_advance_payment_invoice_order_sales' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_advance_payment_invoice_order_sales` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_advance_payment_invoice_order_sales_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_advance_payment_invoice_order_sales.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_advance_payment_invoices' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_advance_payment_invoices` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_advance_payment_invoices_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_advance_payment_invoices.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_order_invoices' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_order_invoices` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_order_invoices_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_order_invoices.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_order_lines' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_order_lines` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_order_lines_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_order_lines.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_order_options' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_order_options` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_order_options_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_order_options.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_order_template_products' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_order_template_products` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_order_template_products_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_order_template_products.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_order_templates' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_order_templates` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_order_templates_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_order_templates.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_tags' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_tags` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_tags_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_tags.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='sales_team_members' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `sales_team_members` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `sales_team_members_deleted_at_index` (`deleted_at`)',
  'SELECT ''sales_team_members.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='states' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `states` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `states_deleted_at_index` (`deleted_at`)',
  'SELECT ''states.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='table_views' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `table_views` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `table_views_deleted_at_index` (`deleted_at`)',
  'SELECT ''table_views.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='teams' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `teams` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `teams_deleted_at_index` (`deleted_at`)',
  'SELECT ''teams.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='time_off_leave_accrual_levels' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `time_off_leave_accrual_levels` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `time_off_leave_accrual_levels_deleted_at_index` (`deleted_at`)',
  'SELECT ''time_off_leave_accrual_levels.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='time_off_leave_accrual_plans' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `time_off_leave_accrual_plans` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `time_off_leave_accrual_plans_deleted_at_index` (`deleted_at`)',
  'SELECT ''time_off_leave_accrual_plans.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='time_off_leave_allocations' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `time_off_leave_allocations` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `time_off_leave_allocations_deleted_at_index` (`deleted_at`)',
  'SELECT ''time_off_leave_allocations.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='time_off_leave_mandatory_days' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `time_off_leave_mandatory_days` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `time_off_leave_mandatory_days_deleted_at_index` (`deleted_at`)',
  'SELECT ''time_off_leave_mandatory_days.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='time_off_leaves' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `time_off_leaves` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `time_off_leaves_deleted_at_index` (`deleted_at`)',
  'SELECT ''time_off_leaves.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='unit_of_measure_categories' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `unit_of_measure_categories` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `unit_of_measure_categories_deleted_at_index` (`deleted_at`)',
  'SELECT ''unit_of_measure_categories.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='utm_campaigns' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `utm_campaigns` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `utm_campaigns_deleted_at_index` (`deleted_at`)',
  'SELECT ''utm_campaigns.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='utm_mediums' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `utm_mediums` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `utm_mediums_deleted_at_index` (`deleted_at`)',
  'SELECT ''utm_mediums.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='utm_sources' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `utm_sources` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `utm_sources_deleted_at_index` (`deleted_at`)',
  'SELECT ''utm_sources.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=@db AND TABLE_NAME='utm_stages' AND COLUMN_NAME='deleted_at')=0,
  'ALTER TABLE `utm_stages` ADD COLUMN `deleted_at` timestamp NULL DEFAULT NULL, ADD KEY `utm_stages_deleted_at_index` (`deleted_at`)',
  'SELECT ''utm_stages.deleted_at sudah ada'' AS info');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SELECT 'migrasi soft delete selesai (76 tabel)' AS result;
