<?php
/**
 * POST {code} -> pulihkan pesanan dari Sampah (kosongkan deleted_at).
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * Hanya pesanan yang sedang di Sampah yang bisa dipulihkan; pesanan
 * yang tidak di Sampah -> error not_trashed.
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
if ($order['deleted_at'] === null) {
    json(['ok' => false, 'error' => 'not_trashed', 'message' => 'Pesanan tidak ada di Sampah.'], 409);
}

$st = $pdo->prepare('UPDATE orders SET deleted_at = NULL WHERE code = ? AND deleted_at IS NOT NULL');
$st->execute([$code]);
if ($st->rowCount() === 0) {
    json(['ok' => false, 'error' => 'not_trashed', 'message' => 'Pesanan tidak ada di Sampah.'], 409);
}

json(['ok' => true, 'restored' => $code, 'message' => 'Pesanan ' . $code . ' sudah dipulihkan dari Sampah.']);
