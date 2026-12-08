<?php
/** POST {email, password} -> masuk dengan password. Akun belum verifikasi -> minta OTP. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/otp.php';
require_method('POST');
$data = body();

$email = clean_email($data['email'] ?? '');
$password = (string) ($data['password'] ?? '');
if (!valid_email($email) || $password === '') {
    json(['ok' => false, 'error' => 'input', 'message' => 'Email dan password wajib diisi.'], 422);
}

$st = $pdo->prepare('SELECT * FROM customers WHERE email = ?');
$st->execute([$email]);
$customer = $st->fetch();
// Pesan sengaja sama untuk email salah / password salah (anti-tebak akun).
if (!$customer || !password_verify($password, $customer['password_hash'])) {
    json(['ok' => false, 'error' => 'invalid', 'message' => 'Email atau password salah.'], 401);
}
if (!$customer['email_verified_at']) {
    $result = otp_issue($email, 'register');
    json(['ok' => false, 'error' => 'need_verification',
        'message' => 'Akunmu belum diverifikasi. Kode OTP baru sudah dikirim ke email kamu.',
        'otp_sent' => $result['ok']], 403);
}
login_customer($customer);
json(['ok' => true, 'message' => 'Selamat datang kembali, ' . $customer['name'] . '!', 'customer' => public_customer($customer)]);
