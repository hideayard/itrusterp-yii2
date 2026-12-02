# Taruh dump database di folder ini (mis. erp.sql) untuk diimpor OTOMATIS
# saat container MySQL pertama kali diinisialisasi (data masih kosong).
#
#   cp erp.sql docker/mysql/init/01-erp.sql
#   docker compose -f docker/mysql/docker-compose.yml down
#   docker volume rm itrust-mysql_db_data      # hati-hati: data lama terhapus
#   docker compose -f docker/mysql/docker-compose.yml up -d
#
# Urutan impor mengikuti nama berkas (01-..., 02-...). Berkas *.sh juga dijalankan.
#
# PENTING — database yang SUDAH berjalan TIDAK ikut berubah saat erp.sql diedit.
# Folder ini hanya dijalankan pada volume kosong. Untuk database yang sudah ada,
# terapkan perubahan skema lewat migrasi:
#
#   docker exec -i itrust-db sh -c 'MYSQL_PWD=password_anda mysql -uroot erp' \
#     < docker/mysql/migrate-payment-status.sql
#
# Catatan: `MYSQL_PWD=password_anda` adalah nilai ASLI dari docker/env/db.env
# (MYSQL_ROOT_PASSWORD). Jangan menulis kurung siku <...> — shell akan
# menganggapnya sebagai redirect file dan gagal "No such file or directory".
#
# Lihat juga: ../../README.md (bagian migrasi skema).
