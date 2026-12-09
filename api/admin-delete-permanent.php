<?php
/**
 * POST {code} -> hapus pesanan secara PERMANEN (tidak bisa dibatalkan).
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * Langkah hapus ke-2: HANYA untuk pesanan yang sedang di Sampah
 * (deleted_at terisi). Pesanan yang belum di Sampah -> error
 * not_trashed (pindahkan dulu ke Sampah, baru hapus permanen dari
 * sana) — mencegah hapus permanen tidak sengaja dalam satu klik.
 *
 * Ikut terhapus:
 *  1. Baris pesanan di tabel orders.
 *  2. Riwayat kirim file ke pesanan itu (license_file_sends, kolom order_code).
 *  3. File bukti pembayaran di disk bila proof_path ada — HANYA file di
 *     dalam uploads/proofs/ (dicek prefix + basename; path traversal
 *     ditolak). Bila file sudah tidak ada, tetap sukses.
 * TIDAK disentuh: product_licenses (per produk) dan customers.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
require_method('POST');
admin_require_token();

ensure_orders_deleted_at_column($pdo);

$data = body();
$code = strtoupper(trim((string) ($data['code'] ?? '')));
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid.'], 422);
}

$st = $pdo->prepare('SELECT * FROM orders WHERE code = ?');
$st->execute([$code]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'order_not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}
if ($order['deleted_at'] === null) {
    json(['ok' => false, 'error' => 'not_trashed', 'message' => 'Pesanan belum ada di Sampah. Pindahkan dulu ke Sampah sebelum dihapus permanen.'], 409);
}
$proof = (string) ($order['proof_path'] ?? '');

// Riwayat kirim file ke pesanan ini (tabel dibuat idempotent bila belum ada).
ensure_license_file_sends_table($pdo);
$st = $pdo->prepare('DELETE FROM license_file_sends WHERE order_code = ?');
$st->execute([$code]);

$st = $pdo->prepare('DELETE FROM orders WHERE code = ?');
$st->execute([$code]);

// Hapus file bukti bayar — hanya bila path-nya benar-benar di dalam
// uploads/proofs/. Nama file harus polos (tanpa / atau ..) supaya tidak
// pernah unlink di luar folder itu.
if ($proof !== '') {
    $prefix = 'uploads/proofs/';
    if (strpos($proof, $prefix) === 0) {
        $name = substr($proof, strlen($prefix));
        if ($name !== '' && basename($name) === $name) {
            $abs = __DIR__ . '/../uploads/proofs/' . $name;
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
    }
}

json(['ok' => true, 'deleted' => $code, 'message' => 'Pesanan ' . $code . ' sudah dihapus permanen.']);
