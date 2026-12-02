#!/usr/bin/env bash
# =============================================================================
#  Sinkronisasi soft delete (schema + permission) — aman dijalankan berulang.
#
#  Menjalankan:
#    1) docker/mysql/migrate-soft-delete.sql  -> tambah kolom deleted_at + index
#       pada tabel bisnis yang belum memilikinya.
#    2) scripts/seed-restore-permissions.php  -> buat izin restore/force_delete
#       dan berikan ke role yang sudah punya izin delete.
#
#  Prasyarat: container `itrust-db` dan `itrust-api` berjalan (setup Docker
#  yang sama dengan lokal: docker/mysql/docker-compose.yml + docker-compose.yml).
#
#  Pemakaian (dari root repo aureuserp-yii2):
#      bash scripts/sync-soft-delete.sh
#
#  Opsi env (opsional, default membaca docker/env/db.env):
#      DB_CONTAINER=itrust-db   nama container MySQL
#      API_CONTAINER=itrust-api nama container API/PHP
#      DB_NAME=erp              nama database
#      DB_ROOT_PASSWORD=...     password root MySQL (jika tidak pakai db.env)
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DB_CONTAINER="${DB_CONTAINER:-itrust-db}"
API_CONTAINER="${API_CONTAINER:-itrust-api}"
DB_NAME="${DB_NAME:-erp}"
SQL_FILE="docker/mysql/migrate-soft-delete.sql"

if [ ! -f "$SQL_FILE" ]; then
  echo "! File migrasi tidak ditemukan: $SQL_FILE" >&2
  exit 1
fi

# Ambil password root dari docker/env/db.env bila tidak diset eksplisit.
if [ -z "${DB_ROOT_PASSWORD:-}" ] && [ -f "docker/env/db.env" ]; then
  DB_ROOT_PASSWORD="$(grep -E '^MYSQL_ROOT_PASSWORD=' docker/env/db.env | tail -n1 | cut -d= -f2- | tr -d '\r')"
fi
if [ -z "${DB_ROOT_PASSWORD:-}" ]; then
  echo "! DB_ROOT_PASSWORD tidak diset dan docker/env/db.env tidak ditemukan." >&2
  echo "  Contoh: DB_ROOT_PASSWORD=xxx bash scripts/sync-soft-delete.sh" >&2
  exit 1
fi

echo "==> [1/3] Cek container"
docker inspect -f '{{.State.Running}}' "$DB_CONTAINER" >/dev/null 2>&1 || {
  echo "! Container DB '$DB_CONTAINER' tidak berjalan." >&2; exit 1; }
docker inspect -f '{{.State.Running}}' "$API_CONTAINER" >/dev/null 2>&1 || {
  echo "! Container API '$API_CONTAINER' tidak berjalan." >&2; exit 1; }

echo "==> [2/3] Terapkan migrasi schema soft delete ($SQL_FILE)"
docker exec -i "$DB_CONTAINER" sh -c "MYSQL_PWD=\"\$MYSQL_ROOT_PASSWORD\" mysql -uroot \"\$MYSQL_DATABASE\"" \
  < "$SQL_FILE"
# Catatan: command di atas memakai env dari container (MYSQL_ROOT_PASSWORD/MYSQL_DATABASE).
# Fallback eksplisit bila env container tidak tersedia:
# docker exec -i "$DB_CONTAINER" sh -c "MYSQL_PWD='$DB_ROOT_PASSWORD' mysql -uroot '$DB_NAME'" < "$SQL_FILE"

echo "==> [3/3] Seed izin restore/force_delete (idempoten)"
docker exec "$API_CONTAINER" php scripts/seed-restore-permissions.php --yes

echo
echo "Selesai. Soft delete sudah tersinkron."
echo "Verifikasi cepat:"
echo "  docker exec -i $DB_CONTAINER sh -c 'MYSQL_PWD=\"\$MYSQL_ROOT_PASSWORD\" mysql -uroot \"\$MYSQL_DATABASE\" -e \"SELECT COUNT(*) tabel_punya_deleted_at FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME=\\\"deleted_at\\\";\"'"
