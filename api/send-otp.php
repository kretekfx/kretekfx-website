<?php
/** POST {email, purpose: register|login} -> kirim ulang / kirim kode OTP. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/otp.php';
require_method('POST');
$data = body();

$email = clean_email($data['email'] ?? '');
$purpose = ($data['purpose'] ?? 'register') === 'login' ? 'login' : 'register';
if (!valid_email($email)) {
    json(['ok' => false, 'error' => 'email', 'message' => 'Format email tidak valid.'], 422);
}

$st = $pdo->prepare('SELECT id, email_verified_at FROM customers WHERE email = ?');
$st->execute([$email]);
$customer = $st->fetch();
if (!$customer) {
    // Jangan bocorkan apakah email terdaftar: balas seolah-olah terkirim.
    json(['ok' => true, 'message' => 'Kalau email ini terdaftar, kode OTP sudah dikirim.']);
}
if ($purpose === 'login' && !$customer['email_verified_at']) {
    $purpose = 'register'; // akun belum verifikasi -> verifikasi dulu
}

$result = otp_issue($email, $purpose);
if (!$result['ok']) {
    $status = $result['error'] === 'mail_failed' ? 502 : 429;
    json(['ok' => false, 'error' => $result['error'], 'message' => $result['message'] ?? 'Gagal mengirim kode.', 'wait_seconds' => $result['wait_seconds'] ?? null], $status);
}
json(['ok' => true, 'message' => 'Kode OTP dikirim ke email kamu.', 'purpose' => $purpose, 'expires_in' => $result['expires_in']]);
