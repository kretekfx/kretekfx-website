<?php
/**
 * GET -> daftar lisensi produk tersimpan (product_key, updated_at, ada/tidak).
 * POST {product_key, license_text} -> simpan/ubah lisensi satu produk.
 * Dilindungi token admin (lihat api/admin-auth.php).
 * Lisensi di sini HANYA diisi owner/asisten — jangan pernah menulis
 * lisensi palsu / contoh ke tabel ini.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
admin_require_token();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $st = $pdo->query('SELECT product_key, license_text, updated_at FROM product_licenses ORDER BY product_key ASC');
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['has_license'] = trim((string) $r['license_text']) !== '';
    }
    unset($r);
    json(['ok' => true, 'licenses' => $rows]);
}

$data = body();
$key = strtolower(trim((string) ($data['product_key'] ?? '')));
$text = trim((string) ($data['license_text'] ?? ''));
if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,59}$/', $key)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'product_key tidak valid (huruf kecil, angka, -, _).'], 422);
}
if ($text === '') {
    json(['ok' => false, 'error' => 'input', 'message' => 'Isi lisensi tidak boleh kosong.'], 422);
}
if (mb_strlen($text) > 10000) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Isi lisensi terlalu panjang (maks 10.000 karakter).'], 422);
}
$st = $pdo->prepare('INSERT INTO product_licenses (product_key, license_text) VALUES (?, ?)
    ON DUPLICATE KEY UPDATE license_text = VALUES(license_text)');
$st->execute([$key, $text]);
json(['ok' => true, 'product_key' => $key, 'message' => 'Lisensi tersimpan.']);
