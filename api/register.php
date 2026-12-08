<?php
/** POST {name, email, whatsapp, password} -> buat akun + kirim OTP verifikasi email. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/otp.php';
require_method('POST');
$data = body();

$name = trim($data['name'] ?? '');
$email = clean_email($data['email'] ?? '');
$wa = $data['whatsapp'] ?? '';
$password = (string) ($data['password'] ?? '');

if ($name === '' || mb_strlen($name) > 120) {
    json(['ok' => false, 'error' => 'name', 'message' => 'Nama lengkap wajib diisi (maks 120 karakter).'], 422);
}
if (!valid_email($email)) {
    json(['ok' => false, 'error' => 'email', 'message' => 'Format email tidak valid.'], 422);
}
if (!valid_wa($wa)) {
    json(['ok' => false, 'error' => 'whatsapp', 'message' => 'Nomor WhatsApp tidak valid. Pakai format 08xxxxxxxxxx.'], 422);
}
if (mb_strlen($password) < 8) {
    json(['ok' => false, 'error' => 'password', 'message' => 'Password minimal 8 karakter.'], 422);
}

$st = $pdo->prepare('SELECT id, email_verified_at FROM customers WHERE email = ?');
$st->execute([$email]);
$existing = $st->fetch();
if ($existing && $existing['email_verified_at']) {
    json(['ok' => false, 'error' => 'email_taken', 'message' => 'Email ini sudah terdaftar. Silakan masuk.'], 409);
}
if ($existing) {
    // Akun pernah dibuat tapi belum verifikasi: perbarui data + kirim OTP lagi.
    $st = $pdo->prepare('UPDATE customers SET name = ?, whatsapp = ?, password_hash = ? WHERE id = ?');
    $st->execute([$name, clean_wa($wa), password_hash($password, PASSWORD_DEFAULT), (int) $existing['id']]);
} else {
    $st = $pdo->prepare('INSERT INTO customers (name, email, whatsapp, password_hash) VALUES (?, ?, ?, ?)');
    $st->execute([$name, $email, clean_wa($wa), password_hash($password, PASSWORD_DEFAULT)]);
}

$result = otp_issue($email, 'register');
if (!$result['ok']) {
    json(['ok' => false, 'error' => $result['error'], 'message' => $result['message'] ?? 'Gagal mengirim kode.'], 429);
}
json(['ok' => true, 'message' => 'Akun dibuat. Kode OTP dikirim ke email kamu.', 'expires_in' => $result['expires_in']]);
