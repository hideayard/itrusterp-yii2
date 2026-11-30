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
#   docker exec -i itrust-db sh -c 'MYSQL_PWD=<root_password> mysql -uroot erp' \
#     < docker/mysql/migrate-payment-status.sql
#
# Lihat juga: ../../README.md (bagian migrasi skema).
