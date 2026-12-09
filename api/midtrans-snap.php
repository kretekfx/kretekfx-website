<?php
/**
 * POST {code} -> minta Snap token Midtrans untuk satu pesanan.
 *
 * KERANGKA (dorman): selama 'midtrans_server_key' di config.php server
 * masih kosong, endpoint ini menolak bersih ("Midtrans belum
 * dikonfigurasi") dan TIDAK PERNAH memanggil API Midtrans.
 *
 * Alur (bila sudah aktif):
 *  1. Customer harus login; hanya pemilik pesanan (customer_id atau
 *     email cocok, pola yang sama seperti api/cancel-order.php) yang
 *     boleh membayar pesanan itu.
 *  2. Total + item diambil dari DATABASE — jumlah dari client tidak
 *     pernah dipercaya.
 *  3. order_id Midtrans = kode pesanan toko (TK-xxxxxx); gross_amount
 *     = total IDR di database.
 *  4. Kembalikan {snap_token, redirect_url} untuk dibuka frontend
 *     dengan Snap.js (lihat midtrans_snap_js_url()).
 *
 * Frontend (checkout) belum dihubungkan di fase kerangka ini —
 * transfer manual tetap satu-satunya cara bayar yang aktif.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';
require __DIR__ . '/midtrans-lib.php';
require_method('POST');

// DORMAN: tanpa server key, tolak bersih tanpa memanggil Midtrans.
if (!midtrans_is_configured($config)) {
    json(['ok' => false, 'error' => 'midtrans_not_configured',
        'message' => 'Midtrans belum dikonfigurasi — isi midtrans_server_key di config.php server.'], 503);
}

$customer = current_customer();
if (!$customer) {
    json(['ok' => false, 'error' => 'unauthorized', 'message' => 'Masuk dulu untuk membayar pesanan.'], 401);
}
$data = body();
$code = strtoupper(trim((string) ($data['code'] ?? '')));
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid.'], 422);
}

// Hanya pemilik pesanan yang boleh membayar (customer_id atau email cocok).
$st = $pdo->prepare('SELECT * FROM orders WHERE code = ? AND (customer_id = ? OR email = ?)');
$st->execute([$code, (int) $customer['id'], $customer['email']]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}
if ($order['status'] !== 'Menunggu Pembayaran') {
    json(['ok' => false, 'error' => 'not_payable',
        'message' => 'Pesanan ini sudah ' . $order['status'] . ' dan tidak bisa dibayar lagi.'], 422);
}
if (strtoupper((string) $order['currency']) !== 'IDR') {
    json(['ok' => false, 'error' => 'currency', 'message' => 'Midtrans hanya menerima pembayaran dalam IDR.'], 422);
}

$items = json_decode($order['items'] ?? '[]', true) ?: [];
$payload = midtrans_build_snap_payload($order, $items);
$result = midtrans_request_snap_token($config, $payload);
if (!$result['ok']) {
    error_log('KretekFX midtrans snap gagal untuk ' . $code . ': ' . $result['error']);
    json(['ok' => false, 'error' => 'midtrans_error',
        'message' => 'Midtrans gagal membuat token pembayaran. Coba lagi sebentar lagi.'], 502);
}
json(['ok' => true, 'code' => $code, 'order_id' => $code,
    'gross_amount' => (int) $order['total'], 'currency' => 'IDR',
    'is_production' => midtrans_is_production($config),
    'snap_token' => $result['token'], 'redirect_url' => $result['redirect_url']]);
