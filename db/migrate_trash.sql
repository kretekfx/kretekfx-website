-- Kretek FX — migrasi menu Sampah (soft delete pesanan).
-- REFERENSI saja: kolom deleted_at dibuat OTOMATIS oleh
-- ensure_orders_deleted_at_column() di api/license-lib.php saat endpoint
-- admin (delete/restore/permanent/orders) pertama kali dipanggil, jadi
-- file ini tidak wajib dijalankan di server. Bila mau dijalankan manual
-- di phpMyAdmin (tab SQL): jalankan SATU kali saja (ALTER biasa akan
-- error bila kolom sudah ada).
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).
-- Perilaku: hapus pesanan hanya mengisi deleted_at (soft delete,
-- bisa dipulihkan dari menu Sampah); hapus permanen baru menghapus
-- baris pesanan + riwayat kirim file + file bukti bayar.

ALTER TABLE orders ADD COLUMN deleted_at DATETIME NULL;
