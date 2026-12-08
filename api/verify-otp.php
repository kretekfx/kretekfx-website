<?php
/** POST {email, code, purpose: register|login} -> verifikasi OTP, lalu login. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/otp.php';
require_method('POST');
$data = body();

$email = clean_email($data['email'] ?? '');
$code = (string) ($data['code'] ?? '');
$purpose = ($data['purpose'] ?? 'register') === 'login' ? 'login' : 'register';
if (!valid_email($email) || $code === '') {
    json(['ok' => false, 'error' => 'input', 'message' => 'Email dan kode OTP wajib diisi.'], 422);
}

$st = $pdo->prepare('SELECT * FROM customers WHERE email = ?');
$st->execute([$email]);
$customer = $st->fetch();
if (!$customer) {
    json(['ok' => false, 'error' => 'no_code', 'message' => 'Tidak ada kode aktif. Minta kode baru dulu.'], 404);
}
if ($purpose === 'login' && !$customer['email_verified_at']) {
    $purpose = 'register';
}

$result = otp_check($email, $code, $purpose);
if (!$result['ok']) {
    json(['ok' => false, 'error' => $result['error'], 'message' => $result['message'], 'attempts_left' => $result['attempts_left'] ?? null], 422);
}

if ($purpose === 'register' && !$customer['email_verified_at']) {
    $st = $pdo->prepare('UPDATE customers SET email_verified_at = NOW() WHERE id = ?');
    $st->execute([(int) $customer['id']]);
    $customer['email_verified_at'] = date('Y-m-d H:i:s');
}
login_customer($customer);
json(['ok' => true, 'message' => 'Verifikasi berhasil. Selamat datang, ' . $customer['name'] . '!', 'customer' => public_customer($customer)]);
