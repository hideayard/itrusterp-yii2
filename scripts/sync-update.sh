#!/usr/bin/env bash
# =============================================================================
#  Sinkronisasi update iTrustERP (kode Yii + skema database) — aman diulang.
#
#  Dijalankan di server SETELAH `git pull` (atau upload kode baru), saat
#  container `itrust-db` dan `itrust-api` sudah berjalan.
#
#  Yang dikerjakan, berurutan:
#    1) Cek container hidup.
#    2) Rebuild + restart container API (agar kode PHP baru dipakai).
#    3) Terapkan semua migrasi SQL di docker/mysql/ (idempoten).
#    4) Seed izin resource + izin restore/force_delete (idempoten).
#    5) Bersihkan cache runtime Yii.
#    6) Cek kesehatan API.
#    7) Opsional: sync database SQLite Finansial ke ERP (Customer/Vendor/Produk/
#       transaksi/saldo awal) lewat scripts/import-finansial.php di container.
#
#  Pemakaian (dari root repo aureuserp-yii2):
#      bash scripts/sync-update.sh
#      bash scripts/sync-update.sh --no-build     # hanya DB + permission
#      bash scripts/sync-update.sh --no-migrate   # hanya rebuild kode
#      bash scripts/sync-update.sh --finansial=/path/ke/finansial.db
#      bash scripts/sync-update.sh --finansial-only --finansial=/path/ke/finansial.db
#      FINANSIAL_DB=/path/ke/finansial.db bash scripts/sync-update.sh
#
#  Opsi env:
#      DB_CONTAINER=itrust-db    nama container MySQL
#      API_CONTAINER=itrust-api  nama container API/PHP
#      API_URL=http://localhost:8888/
#      FINANSIAL_DB=/path/file  jika diisi, otomatis sync Finansial (tanpa flag)
#      FINANSIAL_IMPORT_ARGS="--no-opening"  arg tambahan importer
#                                            (mis. --no-opening / --no-transactions)
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

DB_CONTAINER="${DB_CONTAINER:-itrust-db}"
API_CONTAINER="${API_CONTAINER:-itrust-api}"
API_URL="${API_URL:-http://localhost:8888/}"

# `php` di HOST sering tidak terpasang (server hanya punya PHP di container).
# Semua skrip PHP di bawah dijalankan lewat container API, jadi jangan memakai
# `php` host sama sekali.
php_api() {
  docker exec "$API_CONTAINER" php "$@"
}

# Kredensial & nama database dibaca dari env container MySQL (docker/env/db.env),
# supaya tidak perlu mengetik password di sini.
db_sql() {
  docker exec -i "$DB_CONTAINER" sh -c \
    'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot "$MYSQL_DATABASE"'
}

DO_BUILD=1
DO_MIGRATE=1
FINANSIAL_DB="${FINANSIAL_DB:-}"
FINANSIAL_IMPORT_ARGS="${FINANSIAL_IMPORT_ARGS:-}"
DO_FINANSIAL=0
if [ -n "$FINANSIAL_DB" ]; then DO_FINANSIAL=1; fi
for arg in "$@"; do
  case "$arg" in
    --no-build) DO_BUILD=0 ;;
    --no-migrate) DO_MIGRATE=0 ;;
    --finansial=*) FINANSIAL_DB="${arg#*=}"; DO_FINANSIAL=1 ;;
    --finansial-only) DO_BUILD=0; DO_MIGRATE=0; DO_FINANSIAL=1 ;;
    --no-finansial) DO_FINANSIAL=0 ;;
    --finansial-args=*) FINANSIAL_IMPORT_ARGS="${arg#*=}" ;;
    -h|--help)
      sed -n '2,40p' "$0" | sed 's/^# \{0,1\}//'
      exit 0
      ;;
    *) echo "! Argumen tidak dikenal: $arg" >&2; exit 1 ;;
  esac
done

if [ "$DO_FINANSIAL" = "1" ] && [ -z "$FINANSIAL_DB" ]; then
  echo "! --finansial butuh path file SQLite, contoh: --finansial=/path/ke/finansial.db" >&2
  exit 1
fi
if [ "$DO_FINANSIAL" = "1" ] && [ ! -f "$FINANSIAL_DB" ]; then
  echo "! File SQLite Finansial tidak ditemukan: $FINANSIAL_DB" >&2
  exit 1
fi

TOTAL_STEPS=6
if [ "$DO_FINANSIAL" = "1" ]; then TOTAL_STEPS=7; fi
STEP_NO=0
step() {
  STEP_NO=$((STEP_NO + 1))
  printf '\n==> [%d/%d] %s\n' "$STEP_NO" "$TOTAL_STEPS" "$1"
}

# ---------------------------------------------------------------- 1) container
step "Cek container"
for c in "$DB_CONTAINER" "$API_CONTAINER"; do
  if [ "$(docker inspect -f '{{.State.Running}}' "$c" 2>/dev/null || echo false)" != "true" ]; then
    echo "! Container '$c' tidak berjalan. Jalankan dulu: bash scripts/docker-up.sh" >&2
    exit 1
  fi
  echo "  ok: $c"
done

# ------------------------------------------------------------------- 2) rebuild
if [ "$DO_BUILD" = "1" ]; then
  step "Rebuild & restart container API"
  docker compose up -d --build
else
  step "Rebuild dilewati (--no-build)"
fi

# ------------------------------------------------------------------- 3) migrasi
if [ "$DO_MIGRATE" = "1" ]; then
  step "Terapkan migrasi SQL (docker/mysql/*.sql)"
  shopt -s nullglob
  migrations=(docker/mysql/migrate-*.sql)
  shopt -u nullglob

  if [ ${#migrations[@]} -eq 0 ]; then
    echo "  (tidak ada migrasi)"
  fi

  for file in "${migrations[@]}"; do
    printf '  → %s\n' "$file"
    # Urutan abjad otomatis — semua idempoten dan saling aman:
    #   account-transfers, assets, currency-idr, database-master,
    #   expense-planning, expense-type, expenses, funds,
    #   journal-soft-delete, jws-tv, module-plugins, opening-assets,
    #   payment-status, payroll, pos-product-flag, purchase-entries,
    #   sales-expense-direct, soft-delete, tax-entries, tax-expenses,
    #   user-settings, user-sidebar-order.
    # migrate-expense-planning/type, tax-entries, dan tax-expenses
    # melewati diri sendiri bila tabel dasarnya belum ada (jadi urutan ini aman).
    db_sql < "$file"
  done
else
  step "Migrasi dilewati (--no-migrate)"
fi

# --------------------------------------------------------------- 4) permission
if [ "$DO_MIGRATE" = "1" ]; then
  step "Seed izin resource + restore/force_delete"
  php_api scripts/seed-resource-permissions.php --yes
  php_api scripts/seed-restore-permissions.php --yes
else
  step "Seed izin dilewati (--no-migrate)"
fi

# -------------------------------------------------------------------- 5) cache
step "Bersihkan cache runtime"
docker exec "$API_CONTAINER" sh -c 'rm -rf runtime/cache/* 2>/dev/null || true; echo "  cache dibersihkan"'

# -------------------------------------------------------------------- 6) health
step "Cek kesehatan API"
if command -v curl >/dev/null 2>&1; then
  body="$(curl -fsS --max-time 10 "$API_URL" || true)"
  if [ -z "$body" ]; then
    echo "! API belum merespons di $API_URL" >&2
    echo "  Lihat log: docker logs $API_CONTAINER --tail 50" >&2
    exit 1
  fi
  echo "  ok: ${body:0:160}"
else
  echo "  (curl tidak tersedia — lewati cek kesehatan)"
fi

# ---------------------------------------------------------------- 7) finansial
if [ "$DO_FINANSIAL" = "1" ]; then
  step "Sync database Finansial -> ERP"
  CONTAINER_DB="/tmp/finansial-sync.db"
  docker cp "$FINANSIAL_DB" "$API_CONTAINER:$CONTAINER_DB" >/dev/null
  import_args=("--file=$CONTAINER_DB" "--yes")
  if [ -n "$FINANSIAL_IMPORT_ARGS" ]; then
    read -r -a extra_args <<< "$FINANSIAL_IMPORT_ARGS"
    import_args+=("${extra_args[@]}")
  fi
  php_api scripts/import-finansial.php "${import_args[@]}"
  docker exec "$API_CONTAINER" rm -f "$CONTAINER_DB" >/dev/null 2>&1 || true
fi

echo
echo "Selesai. Update Yii + database sudah tersinkron."
echo "Log API bila perlu: docker logs $API_CONTAINER --tail 50"
