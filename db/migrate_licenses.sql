-- Kretek FX — migrasi untuk database yang SUDAH ADA (sudah punya tabel
-- customers, otps, orders dari schema.sql lama).
-- Jalankan SEKALI di hPanel > Database > phpMyAdmin (tab SQL) pada database
-- toko. Aman dijalankan ulang: tabel dibuat hanya bila belum ada, kolom
-- delivered_at ditambahkan hanya bila belum ada.
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).

CREATE TABLE IF NOT EXISTS product_licenses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_key VARCHAR(60) NOT NULL UNIQUE,
    license_text TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_licenses_key (product_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tambah kolom delivered_at ke orders (waktu pesanan ditandai Lunas).
SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND COLUMN_NAME = 'delivered_at'
);
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE orders ADD COLUMN delivered_at DATETIME NULL AFTER status',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
