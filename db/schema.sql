-- Kretek FX — skema database auth pelanggan + pesanan
-- Jalankan di hPanel > Database > phpMyAdmin (tab SQL), atau impor file ini.
-- Dibuat untuk MySQL 8 / MariaDB di Hostinger (utf8mb4).

CREATE TABLE IF NOT EXISTS customers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    whatsapp VARCHAR(20) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    email_verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS otps (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(190) NOT NULL,
    code_hash VARCHAR(255) NOT NULL,
    purpose ENUM('register','login') NOT NULL DEFAULT 'register',
    expires_at DATETIME NOT NULL,
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_otps_email_purpose (email, purpose, created_at),
    INDEX idx_otps_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    customer_id INT UNSIGNED NULL,
    code VARCHAR(20) NOT NULL UNIQUE,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(190) NOT NULL,
    whatsapp VARCHAR(20) NOT NULL,
    items JSON NOT NULL,
    total INT UNSIGNED NOT NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'IDR',
    payment VARCHAR(60) NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'Menunggu Pembayaran',
    delivered_at DATETIME NULL,
    proof_path VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_orders_customer (customer_id),
    INDEX idx_orders_email (email),
    INDEX idx_orders_code (code),
    CONSTRAINT fk_orders_customer
        FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lisensi produk (diisi owner/asisten lewat halaman admin). Satu baris
-- per produk; license_text berisi kode lisensi / link download / panduan
-- instalasi produk itu. TIDAK PERNAH diisi lisensi palsu/contoh.
CREATE TABLE IF NOT EXISTS product_licenses (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_key VARCHAR(60) NOT NULL UNIQUE,
    license_text TEXT NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_licenses_key (product_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
