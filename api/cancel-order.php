<?php
/** POST {code} -> batalkan pesanan milik akun yang sedang login.
 * Hanya pesanan "Menunggu Pembayaran" yang bisa dibatalkan customer.
 * Pesanan Lunas / sudah Dibatalkan ditolak; pesanan milik customer lain
 * tidak terlihat sama sekali (not_found), jadi tidak bisa dibatalkan.
 * Pesanan yang dibatalkan tetap tersimpan sebagai riwayat (status
 * "Dibatalkan"), bukan dihapus. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_method('POST');
$customer = current_customer();
if (!$customer) {
    json(['ok' => false, 'error' => 'unauthorized', 'message' => 'Masuk dulu untuk membatalkan pesanan.'], 401);
}
$data = body();
$code = strtoupper(trim((string) ($data['code'] ?? '')));
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid.'], 422);
}
$st = $pdo->prepare('SELECT code, status FROM orders WHERE code = ? AND (customer_id = ? OR email = ?)');
$st->execute([$code, (int) $customer['id'], $customer['email']]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}
if ($order['status'] === 'Lunas') {
    json(['ok' => false, 'error' => 'already_paid', 'message' => 'Pesanan ini sudah lunas dan tidak bisa dibatalkan. Hubungi admin bila ada masalah.'], 422);
}
if ($order['status'] === 'Dibatalkan') {
    json(['ok' => false, 'error' => 'already_cancelled', 'message' => 'Pesanan ini sudah dibatalkan sebelumnya.'], 422);
}
if ($order['status'] !== 'Menunggu Pembayaran') {
    json(['ok' => false, 'error' => 'not_cancellable', 'message' => 'Pesanan ini tidak bisa dibatalkan.'], 422);
}
// UPDATE bersyarat status — bila dua permintaan batal datang bersamaan,
// hanya satu yang berhasil (rowCount 1), yang lain ditolak sebagai sudah batal.
$st = $pdo->prepare("UPDATE orders SET status = 'Dibatalkan' WHERE code = ? AND status = 'Menunggu Pembayaran'");
$st->execute([$code]);
if ($st->rowCount() === 0) {
    json(['ok' => false, 'error' => 'already_cancelled', 'message' => 'Pesanan ini sudah dibatalkan sebelumnya.'], 422);
}
json(['ok' => true, 'code' => $code, 'status' => 'Dibatalkan', 'message' => 'Pesanan ' . $code . ' berhasil dibatalkan.']);
