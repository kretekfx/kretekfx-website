<?php
/** POST {name, whatsapp} -> ubah nama + nomor WA akun yang sedang login.
 * Hanya data milik sesi sendiri yang bisa diubah (id dari session, bukan dari input).
 * Email TIDAK bisa diubah — identitas akun. */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_method('POST');
$customer = current_customer();
if (!$customer) {
    json(['ok' => false, 'error' => 'unauthorized', 'message' => 'Masuk dulu untuk mengubah profil.'], 401);
}
$data = body();

$name = trim($data['name'] ?? '');
$wa = $data['whatsapp'] ?? '';

if ($name === '' || mb_strlen($name) > 120) {
    json(['ok' => false, 'error' => 'name', 'message' => 'Nama lengkap wajib diisi (maks 120 karakter).'], 422);
}
if (!valid_wa($wa)) {
    json(['ok' => false, 'error' => 'whatsapp', 'message' => 'Nomor WhatsApp tidak valid. Pakai format 08xxxxxxxxxx.'], 422);
}

$st = $pdo->prepare('UPDATE customers SET name = ?, whatsapp = ? WHERE id = ?');
$st->execute([$name, clean_wa($wa), (int) $customer['id']]);

$updated = current_customer();
json(['ok' => true, 'message' => 'Data akun berhasil disimpan.', 'customer' => public_customer($updated)]);
