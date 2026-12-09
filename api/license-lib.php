<?php
/**
 * Kretek FX — pustaka lisensi produk.
 * Item pesanan dari frontend hanya berisi name/qty/price (tanpa product
 * key), jadi product key diturunkan dari nama produk di sini.
 * Produk yang dikenal: phantomtrading (produk utama), dan produk sampingan
 * shieldguard / clipforge / pixelcraft / codeide (saat ini disembunyikan
 * dari etalase tapi datanya tetap ada). Produk baru yang belum dikenal
 * memakai slug kata pertama namanya — admin bisa melihat key itu di
 * halaman admin dan mengisi lisensinya.
 */
declare(strict_types=1);

/** Turunkan product_key dari satu item pesanan. */
function product_key_for_item(array $item): string
{
    $explicit = strtolower(trim((string) ($item['key'] ?? $item['product_key'] ?? '')));
    if ($explicit !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{0,59}$/', $explicit)) {
        return $explicit;
    }
    $name = mb_strtolower((string) ($item['name'] ?? ''));
    foreach (['phantomtrading', 'shieldguard', 'clipforge', 'pixelcraft', 'codeide'] as $known) {
        if (mb_strpos($name, $known) !== false) {
            return $known;
        }
    }
    // Fallback: slug kata pertama nama produk.
    $first = preg_split('/[^a-z0-9]+/', $name, 2)[0] ?? '';
    $first = $first !== '' ? $first : 'produk';
    return mb_substr($first, 0, 60);
}

/** Label ramah untuk satu product_key (dipakai di email & halaman admin). */
function product_label(string $key): string
{
    $labels = [
        'phantomtrading' => 'PhantomTrading',
        'shieldguard' => 'ShieldGuard',
        'clipforge' => 'ClipForge',
        'pixelcraft' => 'PixelCraft',
        'codeide' => 'CodeIDE Pro',
    ];
    return $labels[$key] ?? ucfirst($key);
}

/** Ambil license_text untuk beberapa product_key: [key => license_text]. */
function license_map(PDO $pdo, array $keys): array
{
    $keys = array_values(array_unique(array_filter($keys)));
    if (!$keys) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($keys), '?'));
    $st = $pdo->prepare("SELECT product_key, license_text FROM product_licenses WHERE product_key IN ($placeholders)");
    $st->execute($keys);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[$row['product_key']] = $row['license_text'];
    }
    return $out;
}

/** Apakah tabel orders sudah punya kolom delivered_at (migrasi baru)? */
function orders_has_delivered_at(PDO $pdo): bool
{
    static $has = null;
    if ($has !== null) {
        return $has;
    }
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'delivered_at'");
        $has = $st->fetch() !== false;
    } catch (Throwable $e) {
        $has = false;
    }
    return $has;
}

/** Apakah tabel orders sudah punya kolom proof_path (bukti pembayaran)? */
function orders_has_proof_path(PDO $pdo): bool
{
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'proof_path'");
        return $st->fetch() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/** Buat tabel riwayat kirim file (license_file_sends) bila belum ada
 * (idempotent). Dipanggil api/admin-send-file.php supaya tidak perlu
 * langkah phpMyAdmin di server. Lihat db/migrate_license_files.sql
 * untuk referensi SQL-nya. */
function ensure_license_file_sends_table(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS license_file_sends (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('KretekFX ensure license_file_sends failed: ' . $e->getMessage());
        throw $e;
    }
}

/** Tambah kolom proof_path ke tabel orders bila belum ada (idempotent).
 * Dipanggil upload-proof.php supaya tidak perlu langkah phpMyAdmin di
 * server. Tanpa AFTER supaya tetap jalan walau kolom delivered_at belum
 * ada (database lama yang belum menjalankan migrate_licenses.sql). */
function ensure_orders_proof_column(PDO $pdo): void
{
    if (orders_has_proof_path($pdo)) {
        return;
    }
    try {
        $pdo->exec('ALTER TABLE orders ADD COLUMN proof_path VARCHAR(255) NULL');
    } catch (Throwable $e) {
        // Kolom mungkin dibuat bersamaan oleh request lain — lanjut bila
        // sekarang sudah ada, baru lempar bila benar-benar gagal.
        if (!orders_has_proof_path($pdo)) {
            throw $e;
        }
    }
}

/** Apakah tabel orders sudah punya kolom deleted_at (Sampah)? */
function orders_has_deleted_at(PDO $pdo): bool
{
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'deleted_at'");
        return $st->fetch() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/** Tambah kolom deleted_at ke tabel orders bila belum ada (idempotent).
 * Dipakai fitur Sampah: hapus pesanan hanya mengisi deleted_at (soft
 * delete); hapus permanen baru menghapus baris. Dipanggil endpoint
 * admin delete/restore/permanent/orders supaya tidak perlu langkah
 * phpMyAdmin di server. Lihat db/migrate_trash.sql untuk referensi
 * SQL-nya. */
function ensure_orders_deleted_at_column(PDO $pdo): void
{
    if (orders_has_deleted_at($pdo)) {
        return;
    }
    try {
        $pdo->exec('ALTER TABLE orders ADD COLUMN deleted_at DATETIME NULL');
    } catch (Throwable $e) {
        // Kolom mungkin dibuat bersamaan oleh request lain — lanjut bila
        // sekarang sudah ada, baru lempar bila benar-benar gagal.
        if (!orders_has_deleted_at($pdo)) {
            throw $e;
        }
    }
}
