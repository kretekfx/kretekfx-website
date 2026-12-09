<?php
/**
 * POST {code?, name, email, whatsapp, items[], total, payment}
 * -> simpan pesanan checkout ke database. Pesanan tamu tetap bisa:
 * customer_id NULL bila tidak login. Bila login (atau email cocok dengan
 * akun terverifikasi), pesanan dikaitkan ke akun itu.
 * Dipanggil frontend setelah halaman sukses tampil; gagal simpan TIDAK
 * membatalkan pesanan yang sudah tampil di layar pembeli.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_method('POST');
$data = body();

$name = trim($data['name'] ?? '');
$email = clean_email($data['email'] ?? '');
$wa = $data['whatsapp'] ?? '';
$items = $data['items'] ?? [];
$total = (int) ($data['total'] ?? 0);
$payment = trim((string) ($data['payment'] ?? ''));
$currency = strtoupper(trim((string) ($data['currency'] ?? 'IDR')));
if (!preg_match('/^[A-Z]{3}$/', $currency)) $currency = 'IDR';
$code = strtoupper(trim((string) ($data['code'] ?? '')));

if ($name === '' || !valid_email($email) || !valid_wa($wa) || !is_array($items) || !$items || $total <= 0 || $payment === '') {
    json(['ok' => false, 'error' => 'input', 'message' => 'Data pesanan tidak lengkap.'], 422);
}
if ($code === '' || !preg_match('/^TK-\d{6}$/', $code)) {
    $code = 'TK-' . random_int(100000, 999999);
}

$customer = current_customer();
$customerId = $customer ? (int) $customer['id'] : null;
if (!$customerId) {
    $st = $pdo->prepare('SELECT id FROM customers WHERE email = ? AND email_verified_at IS NOT NULL');
    $st->execute([$email]);
    $row = $st->fetch();
    $customerId = $row ? (int) $row['id'] : null;
}

$itemsJson = json_encode(array_values($items), JSON_UNESCAPED_UNICODE);
try {
    $st = $pdo->prepare('INSERT INTO orders (customer_id, code, name, email, whatsapp, items, total, currency, payment, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $st->execute([$customerId, $code, $name, $email, clean_wa($wa), $itemsJson, $total, $currency, mb_substr($payment, 0, 60), 'Menunggu Pembayaran']);
} catch (PDOException $e) {
    // Kode pesanan bentrok (sangat jarang): coba sekali dengan kode baru.
    if (($e->errorInfo[1] ?? 0) === 1062) {
        $code = 'TK-' . random_int(100000, 999999);
        $st = $pdo->prepare('INSERT INTO orders (customer_id, code, name, email, whatsapp, items, total, currency, payment, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->execute([$customerId, $code, $name, $email, clean_wa($wa), $itemsJson, $total, $currency, mb_substr($payment, 0, 60), 'Menunggu Pembayaran']);
    } else {
        throw $e;
    }
}
// Kabari owner ada pesanan baru. Gagal kirim email TIDAK boleh
// menggagalkan pesanan — pembeli tetap mendapat jawaban sukses.
try {
    notify_owner_new_order($code, $name, $email, clean_wa($wa), $items, $total, $currency, mb_substr($payment, 0, 60));
} catch (Throwable $e) {
    error_log('KretekFX notify owner failed for ' . $code . ': ' . $e->getMessage());
}
// Notifikasi Telegram instan ke owner (bila dikonfigurasi di config.php).
// Gagal kirim juga tidak boleh menggagalkan pesanan.
try {
    $tgBase = trim((string) ($config['telegram_api_base'] ?? ''));
    notify_telegram_new_order($code, $name, $items, $total, $currency, mb_substr($payment, 0, 60), $config, $email, clean_wa($wa), $tgBase !== '' ? $tgBase : null);
} catch (Throwable $e) {
    error_log('KretekFX notify telegram failed for ' . $code . ': ' . $e->getMessage());
}
// Email konfirmasi ke pembeli (kode pesanan, rekening, cara bayar).
// Sama: gagal kirim tidak boleh menggagalkan pesanan.
try {
    notify_buyer_order_received($code, $name, $email, $items, $total, $currency, mb_substr($payment, 0, 60));
} catch (Throwable $e) {
    error_log('KretekFX notify buyer failed for ' . $code . ': ' . $e->getMessage());
}
json(['ok' => true, 'code' => $code, 'customer_id' => $customerId]);
