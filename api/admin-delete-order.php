<?php
/**
 * POST {code} -> pindahkan pesanan ke Sampah (SOFT delete).
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * Langkah hapus ke-1 (tidak permanen): hanya mengisi kolom deleted_at
 * dengan waktu sekarang. Baris pesanan, riwayat kirim file, dan file
 * bukti pembayaran TIDAK dihapus di langkah ini — pesanan masih bisa
 * dipulihkan dari menu Sampah (api/admin-restore-order.php).
 * Pesanan yang sudah di Sampah -> error already_trashed.
 * Hapus permanen ada di api/admin-delete-permanent.php (hanya untuk
 * pesanan yang sedang di Sampah).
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

$st = $pdo->prepare('SELECT deleted_at FROM orders WHERE code = ?');
$st->execute([$code]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'order_not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}
if ($order['deleted_at'] !== null) {
    json(['ok' => false, 'error' => 'already_trashed', 'message' => 'Pesanan sudah ada di Sampah.'], 409);
}

$st = $pdo->prepare('UPDATE orders SET deleted_at = NOW() WHERE code = ? AND deleted_at IS NULL');
$st->execute([$code]);
if ($st->rowCount() === 0) {
    json(['ok' => false, 'error' => 'already_trashed', 'message' => 'Pesanan sudah ada di Sampah.'], 409);
}

json(['ok' => true, 'trashed' => $code, 'message' => 'Pesanan ' . $code . ' dipindahkan ke Sampah.']);
