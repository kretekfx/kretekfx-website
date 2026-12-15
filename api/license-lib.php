<?php
/**
 * Kretek FX — pustaka lisensi produk.
 * Item pesanan dari frontend hanya berisi name/qty/price (tanpa product
 * key), jadi product key diturunkan dari nama produk di sini.
 * Produk yang dikenal: phantomtrading (produk utama), dan produk sampingan
 * shieldguard / clipforge / pixelcraft / codeide / golden-zone (saat ini disembunyikan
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
    if (mb_strpos($name, 'golden zone') !== false) {
        return 'golden-zone';
    }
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
        'golden-zone' => 'Golden Zone',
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

/** Kunci produk nyata untuk testimoni baru: hanya PhantomTrading dan
 * Golden Zone. Dipakai validasi filter ?product= dan pilihan produk
 * di form admin. Label produk lama di product_label() tetap ada
 * supaya pesanan/testimoni lama tidak rusak. */
function testi_product_keys(): array
{
    return ['phantomtrading', 'golden-zone'];
}

/** Apakah kolom tertentu sudah ada di tabel testimonials? */
function testimonials_has_column(PDO $pdo, string $col): bool
{
    try {
        // JANGAN pakai "SHOW COLUMNS ... LIKE ?" dengan placeholder:
        // MariaDB live (12.3.4) menolak placeholder di SHOW (error 1064
        // "near '?'" — terbukti via api/diag-testimonials.php 11 Des 2026).
        // Akibatnya fungsi ini selalu false, lalu
        // ensure_testimonials_columns() mencoba ADD COLUMN yang sudah ada
        // (error 1060) dan SEMUA endpoint testimoni jadi HTTP 500.
        // INFORMATION_SCHEMA menerima placeholder normal.
        $st = $pdo->prepare("SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'testimonials' AND COLUMN_NAME = ?");
        $st->execute([$col]);
        $row = $st->fetch();
        return $row !== false && (int) ($row['n'] ?? 0) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** Tambah kolom baru tabel testimonials bila belum ada (idempotent,
 * untuk database yang tabelnya dibuat dari skema lama). Tanpa AFTER
 * supaya tetap jalan walau urutan kolom berbeda. */
function ensure_testimonials_columns(PDO $pdo): void
{
    $adds = [
        'product' => "ALTER TABLE testimonials ADD COLUMN product VARCHAR(60) NOT NULL DEFAULT 'phantomtrading'",
        'product_type' => "ALTER TABLE testimonials ADD COLUMN product_type VARCHAR(120) NULL",
        'helpful_count' => "ALTER TABLE testimonials ADD COLUMN helpful_count INT UNSIGNED NOT NULL DEFAULT 0",
    ];
    foreach ($adds as $col => $sql) {
        if (testimonials_has_column($pdo, $col)) {
            continue;
        }
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            if (!testimonials_has_column($pdo, $col)) {
                throw $e;
            }
        }
    }
}

/** Buat tabel screenshot testimoni (testimonial_images) bila belum
 * ada (idempotent). Satu testimoni boleh punya BANYAK screenshot
 * (maks 5 saat tambah, divalidasi endpoint admin). File disimpan di
 * uploads/testimonials/ dengan nama buatan server. */
function ensure_testimonial_images_table(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS testimonial_images (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            testimonial_id BIGINT UNSIGNED NOT NULL,
            path VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ti_testimonial (testimonial_id),
            FOREIGN KEY (testimonial_id) REFERENCES testimonials(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('KretekFX ensure testimonial_images failed: ' . $e->getMessage());
        throw $e;
    }
}

/** Buat tabel komentar customer pada testimoni
 * (testimonial_comments) bila belum ada (idempotent). Komentar
 * dari customer TIDAK langsung tampil: status awal 'pending',
 * baru tampil di homepage setelah disetujui admin. */
function ensure_testimonial_comments_table(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS testimonial_comments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            testimonial_id BIGINT UNSIGNED NOT NULL,
            name VARCHAR(50) NOT NULL,
            text TEXT NOT NULL,
            status ENUM('pending','approved') NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_tc_testimonial (testimonial_id, status, created_at),
            FOREIGN KEY (testimonial_id) REFERENCES testimonials(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('KretekFX ensure testimonial_comments failed: ' . $e->getMessage());
        throw $e;
    }
}

/** Daftar screenshot satu testimoni (urut tambah). $withId false =
 *  daftar path saja (dipakai endpoint publik); true = daftar
 *  {id, path} (dipakai admin, supaya tiap gambar bisa dihapus
 *  satu-satu lewat tombol ×). */
function testimonial_images_for(PDO $pdo, int $testimonialId, bool $withId = false): array
{
    try {
        $st = $pdo->prepare('SELECT id, path FROM testimonial_images WHERE testimonial_id = ? ORDER BY id ASC');
        $st->execute([$testimonialId]);
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[] = $withId
                ? ['id' => (int) $row['id'], 'path' => (string) $row['path']]
                : (string) $row['path'];
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

/** Daftar komentar satu testimoni. $status null = semua status
 * (untuk admin); 'approved' = hanya yang tampil di homepage. */
function testimonial_comments_for(PDO $pdo, int $testimonialId, ?string $status = null): array
{
    try {
        if ($status === null) {
            $st = $pdo->prepare('SELECT id, name, text, status, created_at FROM testimonial_comments WHERE testimonial_id = ? ORDER BY created_at ASC, id ASC');
            $st->execute([$testimonialId]);
        } else {
            $st = $pdo->prepare("SELECT id, name, text, status, created_at FROM testimonial_comments WHERE testimonial_id = ? AND status = ? ORDER BY created_at ASC, id ASC");
            $st->execute([$testimonialId, $status]);
        }
        $rows = $st->fetchAll();
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
        }
        unset($r);
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

/** Buat tabel testimoni (testimonials) bila belum ada (idempotent).
 * Dipanggil endpoint testimoni (list / admin) supaya tidak
 * perlu langkah phpMyAdmin di server. Lihat
 * db/migrate_testimonials.sql untuk referensi SQL-nya.
 * TABEL SELALU MULAI KOSONG — tidak pernah diisi testimoni contoh
 * atau karangan; hanya testimoni yang ditulis admin dari kata-kata
 * asli pembeli yang masuk, dan hanya yang berstatus 'approved'
 * yang tampil di homepage. order_code BOLEH NULL (testimoni tanpa
 * kode pesanan); bila diisi, UNIQUE menjamin satu testimoni per order.
 * Kolom product/product_type memilih produk + jenis produk yang
 * dinilai; helpful_count untuk angka "Membantu" (mulai 0, belum ada
 * tombol like). Tabel pendamping (screenshot + komentar) ikut
 * dibuat di sini supaya satu panggilan cukup. */
function ensure_testimonials_table(PDO $pdo): void
{
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS testimonials (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('KretekFX ensure testimonials failed: ' . $e->getMessage());
        throw $e;
    }
    ensure_testimonials_columns($pdo);
    ensure_testimonial_images_table($pdo);
    ensure_testimonial_comments_table($pdo);
}

/** Samarkan nama pembeli untuk tampilan publik: nama depan + inisial
 * nama belakang ("Devi Alpian" -> "Devi A."). Nama lengkap, email,
 * dan nomor WA TIDAK PERNAH tampil di homepage. */
function testi_mask_name(string $name): string
{
    $parts = preg_split('/\s+/', trim($name));
    $parts = array_values(array_filter($parts, function ($p) { return $p !== ''; }));
    if (!$parts) {
        return 'Pembeli';
    }
    $first = $parts[0];
    if (count($parts) < 2) {
        return $first;
    }
    $lastInitial = mb_substr($parts[count($parts) - 1], 0, 1);
    return $first . ' ' . $lastInitial . '.';
}

/** Samarkan kode pesanan untuk tampilan publik: hanya 2 digit
 * terakhir yang tampil ("TK-655009" -> "TK-••••09"). */
function testi_mask_code(string $code): string
{
    $code = trim($code);
    if (mb_strlen($code) <= 2) {
        return 'TK-••••••';
    }
    $prefix = mb_substr($code, 0, 2);
    $tail = mb_substr($code, -2);
    return $prefix . '-••••' . $tail;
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

/** Apakah tabel orders sudah punya kolom tx_hash (hash transaksi crypto)? */
function orders_has_tx_hash(PDO $pdo): bool
{
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'tx_hash'");
        return $st->fetch() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/** Tambah kolom tx_hash ke tabel orders bila belum ada (idempotent).
 * Dipanggil upload-proof.php saat pembeli mengirim hash transaksi
 * USDT (BEP20). Hash 0x + 64 hex = 66 karakter. */
function ensure_orders_tx_hash_column(PDO $pdo): void
{
    if (orders_has_tx_hash($pdo)) {
        return;
    }
    try {
        $pdo->exec('ALTER TABLE orders ADD COLUMN tx_hash VARCHAR(66) NULL');
    } catch (Throwable $e) {
        if (!orders_has_tx_hash($pdo)) {
            throw $e;
        }
    }
}

/** Apakah tabel orders sudah punya kolom usdt_amount (jumlah USDT pesanan crypto)? */
function orders_has_usdt_amount(PDO $pdo): bool
{
    try {
        $st = $pdo->query("SHOW COLUMNS FROM orders LIKE 'usdt_amount'");
        return $st->fetch() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/** Tambah kolom usdt_amount ke tabel orders bila belum ada (idempotent).
 * Dipanggil create-order.php untuk pesanan USDT (BEP20): jumlah USDT
 * yang harus dikirim pembeli (total USD, 1 USDT ≈ 1 USD). */
function ensure_orders_usdt_amount_column(PDO $pdo): void
{
    if (orders_has_usdt_amount($pdo)) {
        return;
    }
    try {
        $pdo->exec('ALTER TABLE orders ADD COLUMN usdt_amount DECIMAL(12,2) NULL');
    } catch (Throwable $e) {
        if (!orders_has_usdt_amount($pdo)) {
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

/** Folder bundle Golden Zone di server (PDF panduan + video tutorial).
 * File TIDAK ada di repo dan tidak boleh diakses publik langsung —
 * hanya dikirim sebagai lampiran email saat admin menyelesaikan
 * pesanan Golden Zone. Folder dilindungi .htaccess deny (Apache/
 * LiteSpeed) + index.html kosong. */
function golden_zone_bundle_dir(): string
{
    return __DIR__ . '/../uploads/product-files/golden-zone';
}

/** Definisi file bundle Golden Zone: field upload -> nama tetap di
 * server + nama tampil di email + batas ukuran + MIME yang diterima. */
function golden_zone_bundle_defs(): array
{
    return [
        'pdf' => [
            'label' => 'Ebook / Panduan PDF',
            'filename' => 'Ebook_Trading_MT5_One_Shoot.pdf',
            'mime' => 'application/pdf',
            'mimes' => ['application/pdf'],
            'ext' => 'pdf',
            'max' => 20 * 1024 * 1024,
        ],
        'video' => [
            'label' => 'Video Tutorial Setup',
            'filename' => 'Golden-Zone-Video-Tutorial.mp4',
            'mime' => 'video/mp4',
            'mimes' => ['video/mp4', 'application/mp4'],
            'ext' => 'mp4',
            'max' => 50 * 1024 * 1024,
        ],
    ];
}

/** Pastikan folder bundle ada + terlindungi dari akses publik. */
function golden_zone_ensure_bundle_dir(): bool
{
    $dir = golden_zone_bundle_dir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return false;
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\nOptions -Indexes\n");
    }
    $idx = $dir . '/index.html';
    if (!is_file($idx)) {
        @file_put_contents($idx, '');
    }
    return true;
}

/** Status bundle Golden Zone untuk admin + fulfilment.
 * ready = KEDUA file ada dan tidak kosong. files: per field
 * {label, filename, exists, size, mime, path, rel}. */
function golden_zone_bundle_status(): array
{
    $dir = golden_zone_bundle_dir();
    $files = [];
    $ready = true;
    foreach (golden_zone_bundle_defs() as $field => $def) {
        $path = $dir . '/' . $def['filename'];
        $exists = is_file($path) && filesize($path) > 0;
        if (!$exists) {
            $ready = false;
        }
        $files[$field] = [
            'label' => $def['label'],
            'filename' => $def['filename'],
            'exists' => $exists,
            'size' => $exists ? (int) filesize($path) : 0,
            'mime' => $def['mime'],
            'path' => $path,
            'rel' => 'uploads/product-files/golden-zone/' . $def['filename'],
        ];
    }
    return ['ready' => $ready, 'files' => $files];
}
