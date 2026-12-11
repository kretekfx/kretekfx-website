<?php
/**
 * POST multipart: code (TK-xxxxxx) + proof (file gambar).
 * Pembeli mengunggah screenshot bukti pembayaran setelah transfer.
 * -> simpan file di uploads/proofs/, catat path-nya di orders.proof_path,
 *    lalu kirim foto bukti itu ke owner lewat Telegram (bila dikonfigurasi).
 *
 * Keamanan: kode pesanan harus ada di tabel orders; file harus gambar
 * (JPG/PNG/WebP, cek MIME + getimagesize, maks 5 MB); nama file selalu
 * dibuat server (kode + random), TIDAK PERNAH memakai nama file dari
 * pembeli — tidak ada path traversal. Kolom proof_path dibuat otomatis
 * bila belum ada (tanpa phpMyAdmin). Rate limit ringan: maks 3 unggahan
 * per kode per jam. Kegagalan Telegram TIDAK PERNAH menggagalkan respons.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';
require_method('POST');

$code = strtoupper(trim((string) ($_POST['code'] ?? '')));
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'code', 'message' => 'Kode pesanan tidak valid.'], 422);
}

// Hash transaksi crypto (opsional, hanya untuk pesanan USDT BEP20):
// 0x + 64 karakter heksadesimal. Format salah -> tolak.
$txHash = trim((string) ($_POST['tx_hash'] ?? ''));
if ($txHash !== '' && !preg_match('/^0x[0-9a-fA-F]{64}$/', $txHash)) {
    json(['ok' => false, 'error' => 'tx_hash', 'message' => 'Hash transaksi tidak valid.'], 422);
}

// Kolom proof_path dibuat otomatis bila belum ada — tidak perlu langkah
// phpMyAdmin di server (lihat db/migrate_proof.sql untuk referensi).
ensure_orders_proof_column($pdo);
ensure_orders_tx_hash_column($pdo);

// Cari pesanan. Beri jeda singkat bila pesanan baru saja dibuat dari
// halaman sukses (create-order.php dipanggil async dari browser, jadi
// ada jeda kecil sebelum baris pesanan tersimpan).
$order = null;
for ($i = 0; $i < 4; $i++) {
    $st = $pdo->prepare('SELECT id, name, email, total, currency, status, proof_path FROM orders WHERE code = ?');
    $st->execute([$code]);
    $order = $st->fetch();
    if ($order) {
        break;
    }
    sleep(1);
}
if (!$order) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan. Periksa kode pesanan.'], 404);
}

if (empty($_FILES['proof']) || !is_array($_FILES['proof'])) {
    // Hash saja tanpa file (pesanan crypto): simpan hash-nya saja.
    if ($txHash !== '') {
        $st = $pdo->prepare('UPDATE orders SET tx_hash = ? WHERE code = ?');
        $st->execute([$txHash, $code]);
        json(['ok' => true, 'hash_saved' => true]);
    }
    json(['ok' => false, 'error' => 'no_file', 'message' => 'Tidak ada file yang diunggah.'], 422);
}
$f = $_FILES['proof'];
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json(['ok' => false, 'error' => 'upload_error', 'message' => 'Unggah file gagal. Coba lagi.'], 422);
}
if ((int) ($f['size'] ?? 0) > 5 * 1024 * 1024) {
    json(['ok' => false, 'error' => 'too_big', 'message' => 'Ukuran file maksimal 5 MB.'], 422);
}
$ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
$allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
if (!isset($allowed[$ext])) {
    json(['ok' => false, 'error' => 'not_image', 'message' => 'File harus berupa gambar (JPG, PNG, atau WebP).'], 422);
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file((string) $f['tmp_name']);
if ($mime !== $allowed[$ext] || @getimagesize((string) $f['tmp_name']) === false) {
    json(['ok' => false, 'error' => 'not_image', 'message' => 'File harus berupa gambar (JPG, PNG, atau WebP).'], 422);
}

$dir = __DIR__ . '/../uploads/proofs';
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    json(['ok' => false, 'error' => 'save_failed', 'message' => 'File tidak bisa disimpan. Coba lagi.'], 500);
}
// Rate limit ringan: maks 3 unggahan per kode pesanan per jam.
$recent = 0;
foreach (glob($dir . '/' . $code . '-*') ?: [] as $old) {
    if (is_file($old) && (int) filemtime($old) >= time() - 3600) {
        $recent++;
    }
}
if ($recent >= 3) {
    json(['ok' => false, 'error' => 'too_many', 'message' => 'Terlalu banyak unggahan untuk pesanan ini. Coba lagi satu jam lagi.'], 429);
}

$filename = $code . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
$dest = $dir . '/' . $filename;
if (!move_uploaded_file((string) $f['tmp_name'], $dest)) {
    json(['ok' => false, 'error' => 'save_failed', 'message' => 'File tidak bisa disimpan. Coba lagi.'], 500);
}
@chmod($dest, 0644);
$rel = 'uploads/proofs/' . $filename;
if ($txHash !== '') {
    $st = $pdo->prepare('UPDATE orders SET proof_path = ?, tx_hash = ? WHERE code = ?');
    $st->execute([$rel, $txHash, $code]);
} else {
    $st = $pdo->prepare('UPDATE orders SET proof_path = ? WHERE code = ?');
    $st->execute([$rel, $code]);
}

// Kirim foto bukti ke owner lewat Telegram. Gagal kirim hanya dicatat —
// pembeli tetap mendapat jawaban sukses.
try {
    $tgBase = trim((string) ($config['telegram_api_base'] ?? ''));
    notify_telegram_proof($code, (string) $order['name'], (int) $order['total'], (string) $order['currency'], $dest, $config, (string) ($order['email'] ?? ''), $tgBase !== '' ? $tgBase : null);
} catch (Throwable $e) {
    error_log('KretekFX notify proof telegram failed for ' . $code . ': ' . $e->getMessage());
}

json(['ok' => true, 'proof_url' => $rel, 'hash_saved' => $txHash !== '']);
