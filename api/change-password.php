<?php
/** POST {current_password, new_password, confirm_password} -> ganti kata sandi akun yang sedang login.
 * Kata sandi lama wajib diverifikasi dulu; kata sandi baru min 8 karakter, disimpan ter-hash. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_method('POST');
$customer = current_customer();
if (!$customer) {
    json(['ok' => false, 'error' => 'unauthorized', 'message' => 'Masuk dulu untuk mengganti kata sandi.'], 401);
}
$data = body();

$current = (string) ($data['current_password'] ?? '');
$new = (string) ($data['new_password'] ?? '');
$confirm = (string) ($data['confirm_password'] ?? '');

$st = $pdo->prepare('SELECT password_hash FROM customers WHERE id = ?');
$st->execute([(int) $customer['id']]);
$row = $st->fetch();
if (!$row || !password_verify($current, $row['password_hash'])) {
    json(['ok' => false, 'error' => 'current_password', 'message' => 'Kata sandi lama salah.'], 401);
}
if (mb_strlen($new) < 8) {
    json(['ok' => false, 'error' => 'new_password', 'message' => 'Kata sandi baru minimal 8 karakter.'], 422);
}
if ($new !== $confirm) {
    json(['ok' => false, 'error' => 'confirm_password', 'message' => 'Konfirmasi kata sandi baru tidak cocok.'], 422);
}

$st = $pdo->prepare('UPDATE customers SET password_hash = ? WHERE id = ?');
$st->execute([password_hash($new, PASSWORD_DEFAULT), (int) $customer['id']]);

json(['ok' => true, 'message' => 'Kata sandi berhasil diubah.']);
