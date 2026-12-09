-- Kretek FX — migrasi riwayat kirim file ke pembeli (tabel license_file_sends).
-- REFERENSI saja: tabel ini dibuat OTOMATIS oleh api/admin-send-file.php
-- saat pengiriman pertama (ensure_license_file_sends_table di
-- api/license-lib.php), jadi file ini tidak wajib dijalankan di server.
-- Bila mau dijalankan manual di phpMyAdmin (tab SQL), aman dijalankan
-- ulang: tabel hanya dibuat bila belum ada.
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).

CREATE TABLE IF NOT EXISTS license_file_sends (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_code VARCHAR(20) NOT NULL,
    buyer_email VARCHAR(190) NOT NULL,
    buyer_name VARCHAR(120) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_path VARCHAR(255) NOT NULL,
    size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
    mime VARCHAR(120) NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_order_code (order_code),
    INDEX idx_sent_at (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
