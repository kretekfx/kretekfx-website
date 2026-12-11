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

// Total dihitung ulang dari rincian item — server adalah sumber kebenaran.
// Total kiriman frontend TIDAK dipercaya begitu saja (bug TK-892119:
// total kiriman 4x lipat karena qty menumpuk di keranjang saat klik
// Beli Sekarang berulang). Pengiriman lisensi digital GRATIS (ongkir 0)
// — tidak ada ongkir yang ditambahkan. Diskon voucher (bila ada) dikirim
// frontend terpisah sebagai `discount` dan dijepit ke [0, Σ item].
$itemsTotal = 0;
foreach ($items as $it) {
    if (!is_array($it)) continue;
    $p = (int) ($it['price'] ?? 0);
    $q = (int) ($it['qty'] ?? 1);
    if ($p < 0) $p = 0;
    if ($q < 1) $q = 1;
    $itemsTotal += $p * $q;
}
$discount = (int) ($data['discount'] ?? 0);
if ($discount < 0) $discount = 0;
if ($discount > $itemsTotal) $discount = $itemsTotal;
$serverTotal = $itemsTotal - $discount; // ongkir 0 (produk digital)
if ($serverTotal <= 0) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Total pesanan tidak valid.'], 422);
}
if ($total !== $serverTotal) {
    error_log('KretekFX total mismatch for ' . $code . ': frontend=' . $total . ' server=' . $serverTotal . ' currency=' . $currency . ' discount=' . $discount . ' items=' . json_encode(array_values($items), JSON_UNESCAPED_UNICODE));
    $total = $serverTotal;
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

// Jumlah USDT untuk pesanan crypto: dikirim frontend (total USD keranjang,
// 1 USDT ≈ 1 USD). Server hanya menerima angka wajar; bila tidak ada
// dan mata uangnya USD, pakai total sebagai fallback. Bukan crypto ->
// tetap NULL.
$usdtAmount = null;
if (kfx_is_crypto_payment($payment)) {
    require __DIR__ . '/license-lib.php';
    ensure_orders_usdt_amount_column($pdo);
    $u = $data['usdt_amount'] ?? null;
    if (is_numeric($u)) {
        $u = round((float) $u, 2);
        if ($u > 0 && $u <= 1000000) {
            $usdtAmount = $u;
        }
    }
    if ($usdtAmount === null && $currency === 'USD') {
        $usdtAmount = (float) $total;
    }
}
$insertOrder = function (string $code) use ($pdo, $customerId, $name, $email, $wa, $itemsJson, $total, $currency, $payment, $usdtAmount): void {
    $cols = '(customer_id, code, name, email, whatsapp, items, total, currency, payment, status';
    $ph = '?, ?, ?, ?, ?, ?, ?, ?, ?, ?';
    $vals = [$customerId, $code, $name, $email, clean_wa($wa), $itemsJson, $total, $currency, mb_substr($payment, 0, 60), 'Menunggu Pembayaran'];
    if ($usdtAmount !== null) {
        $cols .= ', usdt_amount';
        $ph .= ', ?';
        $vals[] = $usdtAmount;
    }
    $cols .= ')';
    $st = $pdo->prepare("INSERT INTO orders $cols VALUES ($ph)");
    $st->execute($vals);
};
try {
    $insertOrder($code);
} catch (PDOException $e) {
    // Kode pesanan bentrok (sangat jarang): coba sekali dengan kode baru.
    if (($e->errorInfo[1] ?? 0) === 1062) {
        $code = 'TK-' . random_int(100000, 999999);
        $insertOrder($code);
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
    notify_buyer_order_received($code, $name, $email, $items, $total, $currency, mb_substr($payment, 0, 60), $usdtAmount);
} catch (Throwable $e) {
    error_log('KretekFX notify buyer failed for ' . $code . ': ' . $e->getMessage());
}
json(['ok' => true, 'code' => $code, 'customer_id' => $customerId]);
