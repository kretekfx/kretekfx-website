-- Kretek FX — migrasi tabel testimoni pelanggan.
-- REFERENSI saja: tabel testimonials + tabel pendamping dibuat
-- OTOMATIS oleh ensure_testimonials_table() di api/license-lib.php
-- saat endpoint testimoni (list / admin) pertama kali dipanggil,
-- jadi file ini tidak wajib dijalankan di server. Bila mau dijalankan
-- manual di phpMyAdmin (tab SQL): jalankan SATU kali saja.
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).
-- Perilaku: testimoni DITULIS ADMIN dari kata-kata asli pembeli
-- (chat/order), langsung berstatus 'approved' dan tampil di
-- homepage.
-- Sejak 11 Des 2026 form admin HANYA mengumpulkan produk + teks +
-- screenshot. Kolom customer_name, rating, order_code, dan
-- product_type TETAP ADA di skema (jangan dihapus — data lama dan
-- endpoint lama mungkin masih membacanya) tapi TIDAK lagi dipakai
-- form/tampilan; baris baru diisi nilai default (nama '', rating 0,
-- kode NULL, varian NULL).
-- TIDAK ADA testimoni contoh/palsu — tabel ini selalu mulai kosong.

CREATE TABLE IF NOT EXISTS testimonials (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    order_code VARCHAR(20) NULL DEFAULT NULL UNIQUE,
    customer_name VARCHAR(120) NOT NULL,
    rating TINYINT UNSIGNED NOT NULL,
    text TEXT NOT NULL,
    product VARCHAR(60) NOT NULL DEFAULT 'phantomtrading',
    product_type VARCHAR(120) NULL,
    helpful_count INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_testimonials_status_created (status, created_at),
    INDEX idx_testimonials_product (product, status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS testimonial_images (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    testimonial_id BIGINT UNSIGNED NOT NULL,
    path VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ti_testimonial (testimonial_id),
    FOREIGN KEY (testimonial_id) REFERENCES testimonials(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS testimonial_comments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    testimonial_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(50) NOT NULL,
    text TEXT NOT NULL,
    status ENUM('pending','approved') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tc_testimonial (testimonial_id, status, created_at),
    FOREIGN KEY (testimonial_id) REFERENCES testimonials(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
