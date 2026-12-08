-- Kretek FX — migrasi bukti pembayaran (kolom proof_path di tabel orders).
-- REFERENSI saja: kolom ini dibuat OTOMATIS oleh api/upload-proof.php
-- saat bukti pertama diunggah, jadi file ini tidak wajib dijalankan di
-- server. Bila mau dijalankan manual di phpMyAdmin (tab SQL), aman
-- dijalankan ulang: kolom hanya ditambahkan bila belum ada.
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).

SET @col_exists = (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'orders'
      AND COLUMN_NAME = 'proof_path'
);
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE orders ADD COLUMN proof_path VARCHAR(255) NULL',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
