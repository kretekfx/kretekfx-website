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
