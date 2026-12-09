<?php
/**
 * Admin "Kirim File ke Pembeli" — Kretek FX.
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * GET  -> riwayat pengiriman file (50 terakhir, ?limit=, maks 100).
 * POST multipart: codes (JSON array kode pesanan, mis. ["TK-123456", ...])
 *      + file (satu file, maks 10 MB) -> simpan file, lalu kirim sebagai
 *      LAMPIRAN EMAIL ke email pembeli tiap pesanan yang dipilih, dan catat
 *      tiap pengiriman di tabel license_file_sends.
 *
 * Keamanan: file harus dari daftar tipe yang diizinkan (cek ekstensi +
 * MIME asli via finfo); nama file selalu dibuat server, TIDAK PERNAH
 * memakai nama file dari admin — tidak ada path traversal, file tidak
 * pernah dieksekusi. Endpoint ini tidak mengubah alur Tandai Lunas,
 * lisensi teks, upload bukti, atau notifikasi Telegram.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    json(['ok' => false, 'error' => 'method_not_allowed'], 405);
}
admin_require_token();
ensure_license_file_sends_table($pdo);

if ($method === 'GET') {
    $limit = (int) ($_GET['limit'] ?? 50);
    if ($limit < 1) {
        $limit = 50;
    }
    if ($limit > 100) {
        $limit = 100;
    }
    $st = $pdo->query('SELECT id, order_code, buyer_email, buyer_name, original_name, stored_path, size_bytes, mime, sent_at FROM license_file_sends ORDER BY sent_at DESC, id DESC LIMIT ' . $limit);
    json(['ok' => true, 'history' => $st->fetchAll()]);
}

// ---------- POST: kirim file ----------
$codesRaw = (string) ($_POST['codes'] ?? '');
$codes = json_decode($codesRaw, true);
if (!is_array($codes)) {
    // Terima juga format dipisah koma, bila ada yang mengirim begitu.
    $codes = array_values(array_filter(array_map('trim', explode(',', $codesRaw))));
}
$codes = array_values(array_unique(array_map(function ($c) {
    return strtoupper(trim((string) $c));
}, $codes)));
if (!$codes) {
    json(['ok' => false, 'error' => 'no_recipient', 'message' => 'Belum ada pesanan yang dipilih. Centang dulu pesanan yang mau dikirimi file.'], 422);
}
if (count($codes) > 50) {
    json(['ok' => false, 'error' => 'too_many', 'message' => 'Maksimal 50 penerima per pengiriman.'], 422);
}
foreach ($codes as $c) {
    if (!preg_match('/^TK-\d{6}$/', $c)) {
        json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid: ' . $c], 422);
    }
}

if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
    json(['ok' => false, 'error' => 'no_file', 'message' => 'Belum ada file yang dipilih.'], 422);
}
$f = $_FILES['file'];
if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    json(['ok' => false, 'error' => 'upload_error', 'message' => 'Unggah file gagal. Coba lagi.'], 422);
}
$size = (int) ($f['size'] ?? 0);
if ($size <= 0) {
    json(['ok' => false, 'error' => 'empty_file', 'message' => 'File kosong, tidak bisa dikirim.'], 422);
}
if ($size > 10 * 1024 * 1024) {
    json(['ok' => false, 'error' => 'too_big', 'message' => 'Ukuran file maksimal 10 MB.'], 422);
}
$originalName = (string) ($f['name'] ?? 'file');
$ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
// Tipe yang diizinkan (ekstensi -> MIME yang diterima). php/html/js/sh dan
// sejenisnya TIDAK ADA di daftar ini — selalu ditolak.
$allowed = [
    'zip' => ['application/zip', 'application/x-zip-compressed', 'multipart/x-zip', 'application/octet-stream'],
    'pdf' => ['application/pdf'],
    'exe' => ['application/octet-stream', 'application/x-msdownload', 'application/x-dosexec'],
    'msi' => ['application/octet-stream', 'application/x-msdownload', 'application/x-msi'],
    'dmg' => ['application/octet-stream', 'application/x-apple-diskimage'],
    'txt' => ['text/plain'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
    'png' => ['image/png'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
];
if (!isset($allowed[$ext])) {
    json(['ok' => false, 'error' => 'not_allowed', 'message' => 'Tipe file tidak diizinkan. Yang boleh: ZIP, PDF, EXE, MSI, DMG, TXT, DOCX, XLSX, PNG, JPG (maks 10 MB).'], 422);
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file((string) $f['tmp_name']);
if (!in_array($mime, $allowed[$ext], true)) {
    json(['ok' => false, 'error' => 'not_allowed', 'message' => 'Isi file tidak cocok dengan tipenya (' . $mime . '). File ditolak.'], 422);
}

// Cari semua pesanan penerima. Kode yang tidak ditemukan ditolak sekaligus
// supaya admin tahu ada yang salah ketik/terhapus — tidak ada yang
// diam-diam tidak terkirim.
$placeholders = implode(',', array_fill(0, count($codes), '?'));
$st = $pdo->prepare("SELECT code, name, email, items, status FROM orders WHERE code IN ($placeholders)");
$st->execute($codes);
$found = [];
foreach ($st->fetchAll() as $row) {
    $found[$row['code']] = $row;
}
$missing = array_values(array_diff($codes, array_keys($found)));
if ($missing) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan: ' . implode(', ', $missing)], 404);
}

// Simpan file dengan nama buatan server (seperti pola uploads/proofs).
$dir = __DIR__ . '/../uploads/license-files';
if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
    json(['ok' => false, 'error' => 'save_failed', 'message' => 'File tidak bisa disimpan di server. Coba lagi.'], 500);
}
$filename = 'lf-' . bin2hex(random_bytes(8)) . '.' . $ext;
$dest = $dir . '/' . $filename;
if (!move_uploaded_file((string) $f['tmp_name'], $dest)) {
    json(['ok' => false, 'error' => 'save_failed', 'message' => 'File tidak bisa disimpan di server. Coba lagi.'], 500);
}
@chmod($dest, 0644);
$rel = 'uploads/license-files/' . $filename;
// Nama asli dibersihkan untuk dipakai sebagai nama lampiran di email:
// tanpa karakter kontrol/quote dan maksimal 120 karakter.
$safeName = preg_replace('/[\r\n"\\\\]/', '_', $originalName) ?? 'file';
$safeName = mb_substr(trim($safeName), 0, 120);
if ($safeName === '') {
    $safeName = 'file.' . $ext;
}

$sent = [];
$failed = [];
foreach ($codes as $code) {
    $order = $found[$code];
    $items = json_decode($order['items'] ?? '[]', true) ?: [];
    $itemLines = [];
    foreach ($items as $it) {
        $itemLines[] = '- ' . ($it['name'] ?? 'Produk') . ' ×' . (int) ($it['qty'] ?? 1);
    }
    $text = 'Dear ' . $order['name'] . ",\n\n"
        . "Please find attached the file for your order $code.\n\n"
        . "File: $safeName\n"
        . "Products in this order:\n" . implode("\n", $itemLines) . "\n\n"
        . "Please keep this file safe. If it is software, please follow the installation guide included in the file or the one we shared with you earlier.\n\n"
        . "Need help with activation? Simply reply to this email, or reach our team via live chat at kretekfx.com, email kretekfx@gmail.com, or our Telegram community at t.me/KretekFX.\n\n"
        . "Best regards,\nKretek FX Team\n" . ($config['site_url'] ?? 'https://kretekfx.com');
    $html = mail_wrap_html('Order File ' . $code . ' — Kretek FX', mail_text_to_html($text));
    try {
        $ok = send_mail_with_attachment(
            $order['email'],
            'Order File ' . $code . ' — Kretek FX',
            $text,
            $html,
            [['path' => $dest, 'name' => $safeName, 'mime' => $mime]]
        );
    } catch (Throwable $e) {
        error_log('KretekFX send-file mail failed for ' . $code . ': ' . $e->getMessage());
        $ok = false;
    }
    if ($ok) {
        $ins = $pdo->prepare('INSERT INTO license_file_sends (order_code, buyer_email, buyer_name, original_name, stored_path, size_bytes, mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$code, $order['email'], $order['name'], $safeName, $rel, $size, $mime]);
        $sent[] = $code;
    } else {
        $failed[] = ['code' => $code, 'message' => 'Email gagal dikirim ke ' . $order['email']];
    }
}

if (!$sent) {
    // File sudah tersimpan tapi tidak ada email yang terkirim — beri tahu
    // admin supaya bisa mencoba lagi (file tidak perlu diunggah ulang
    // bila endpoint dipanggil lagi? Untuk sekarang: unggah ulang, karena
    // tidak ada mekanisme kirim-ulang file tersimpan).
    json(['ok' => false, 'error' => 'mail_failed', 'message' => 'File tersimpan, tapi email gagal dikirim ke semua penerima. Coba kirim lagi.'], 502);
}

json(['ok' => true, 'file' => $safeName, 'size_bytes' => $size,
    'sent' => $sent, 'failed' => $failed,
    'message' => 'File "' . $safeName . '" terkirim ke ' . count($sent) . ' penerima.'
        . ($failed ? ' Gagal: ' . count($failed) . ' penerima (lihat rincian).' : '')]);
