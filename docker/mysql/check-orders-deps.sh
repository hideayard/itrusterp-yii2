#!/usr/bin/env bash
# ---------------------------------------------------------------------------
#  Cek dependensi sebelum menghapus Sales Order & Purchase Order.
#
#  Pemakaian (dari root repo aureuserp-yii2):
#      DB_PASS=password_anda bash docker/mysql/check-orders-deps.sh
#
#  Hanya MEMBACA — tidak mengubah apa pun.
# ---------------------------------------------------------------------------
set -euo pipefail

CONTAINER="${DB_CONTAINER:-itrust-db}"
DB="${DB_NAME:-erp}"
PASS="${DB_PASS:-root_password}"
USER="${DB_USER:-root}"

q() { docker exec -i "$CONTAINER" env MYSQL_PWD="$PASS" mysql -u"$USER" -N -B "$DB" -e "$1"; }

echo "== Jumlah baris =="
for t in sales_orders sales_order_lines sales_order_invoices sales_order_line_invoices \
         sales_order_line_taxes sales_order_tags sales_order_options \
         purchases_orders purchases_order_lines purchases_order_account_moves \
         purchases_order_line_taxes purchases_order_operations \
         accounts_account_moves accounts_account_move_lines \
         accounts_account_payments accounts_accounts_move_payment \
         accounts_partial_reconciles accounts_full_reconciles; do
  n=$(q "SELECT COUNT(*) FROM \`$t\`" 2>/dev/null || echo "n/a")
  printf "  %-38s %s\n" "$t" "$n"
done

echo
echo "== Jurnal (accounts_account_moves) per tipe =="
q "SELECT CONCAT('  ', move_type, ' / ', state, ': ', COUNT(*)) FROM accounts_account_moves GROUP BY move_type, state" || true

echo
echo "== Peringatan: data yang AKAN hilang bila truncate =="

# POS berbagi accounts_account_moves? (kolom account_move_id)
pos=$(q "SELECT COUNT(*) FROM pos_orders WHERE account_move_id IS NOT NULL" 2>/dev/null || echo 0)
if [ "$pos" != "0" ]; then
  echo "  ! POS: $pos baris pos_orders menunjuk accounts_account_moves"
  echo "    -> TRUNCATE accounts_account_moves akan merusak referensi POS."
  echo "    -> Komentari baris TRUNCATE accounts_account_moves di reset-orders.sql."
else
  echo "  ok POS tidak merujuk accounts_account_moves"
fi

# Inventories menunjuk order?
inv=$(q "SELECT
    (SELECT COUNT(*) FROM inventories_operations WHERE sale_order_id IS NOT NULL)
  + (SELECT COUNT(*) FROM inventories_moves WHERE sale_order_line_id IS NOT NULL)
  + (SELECT COUNT(*) FROM inventories_moves WHERE purchase_order_line_id IS NOT NULL)" 2>/dev/null || echo 0)
if [ "$inv" != "0" ]; then
  echo "  ! Inventories: $inv baris merujuk order/lines (FK akan dilepas saat truncate)"
else
  echo "  ok tidak ada inventori yang merujuk order"
fi

# SO/PO yang sudah punya invoice/bill posted
posted=$(q "SELECT COUNT(*) FROM accounts_account_moves WHERE move_type IN ('out_invoice','in_invoice') AND state='posted'" 2>/dev/null || echo 0)
echo "  i  invoice/bill berstatus posted: $posted (jurnalnya akan hilang)"

echo
echo "== Rekomendasi =="
echo "  1. Backup:  docker exec $CONTAINER sh -c 'MYSQL_PWD=$PASS mysqldump -uroot $DB' > backup-erp.sql"
echo "  2. Jalankan: docker exec -i $CONTAINER sh -c 'MYSQL_PWD=$PASS mysql -uroot $DB' < docker/mysql/reset-orders.sql"
