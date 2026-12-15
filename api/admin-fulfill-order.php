<?php
/**
 * Admin "Selesaikan Pesanan" — SATU klik per kartu pesanan (Kretek FX).
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * POST multipart: code (TK-######) + product_key (opsional) + file (opsional)
 *  -> tandai pesanan LUNAS (bila belum; idempotent bila sudah Lunas) dan
 *     kirim SATU email ke pembeli berisi lisensi produk yang dipilih
 *     (+ file sebagai lampiran bila ada).
 *
 * Aturan:
 *  - Token dicek DULU (sebelum method), seperti endpoint admin lain:
 *    tanpa token -> 401 unauthorized.
 *  - File divalidasi + disimpan DULU (sebelum status diubah / email
 *    dikirim), supaya file yang tidak valid tidak meninggalkan pesanan
 *    yang sudah terlanjur Lunas. Validasi sama seperti
 *    api/admin-send-file.php (maks 10 MB; tipe ZIP/PDF/EXE/MSI/DMG/TXT/
 *    DOCX/XLSX/PNG/JPG; cek ekstensi + MIME asli via finfo; nama file
 *    selalu dibuat server, TIDAK PERNAH memakai nama dari admin).
 *  - Email lisensi memakai logika yang SAMA seperti api/admin-mark-paid.php
 *    (subjek + sapaan Inggris per produk, fallback jujur bila lisensi
 *    belum tersimpan + notifikasi owner), tapi dibatasi ke produk yang
 *    dipilih admin di kartu (bila cocok dengan item pesanan); bila
 *    product_key kosong/tidak cocok, semua item pesanan dipakai.
 *  - Setiap email yang BERHASIL terkirim dicatat ke license_file_sends
 *    (riwayat admin): bila ada file, dicatat nama/path/ukurannya;
 *    bila tanpa file, dicatat sebagai "email lisensi, tanpa file".
 *    Email yang GAGAL tidak dicatat.
 *  - Gagal kirim email TIDAK membatalkan status Lunas — respons
 *    mengembalikan emailed=false supaya admin bisa klik kirim ulang.
 * Endpoint ini tidak mengubah api/admin-mark-paid.php dan
 * api/admin-send-file.php — keduanya tetap ada sebagai cadangan.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
admin_require_token();
require_method('POST');
ensure_license_file_sends_table($pdo);

$code = strtoupper(trim((string) ($_POST['code'] ?? '')));
$productKey = strtolower(trim((string) ($_POST['product_key'] ?? '')));
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid.'], 422);
}
if ($productKey !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]{0,59}$/', $productKey)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode produk tidak valid.'], 422);
}

$st = $pdo->prepare('SELECT * FROM orders WHERE code = ?');
$st->execute([$code]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}

// Pesanan yang sudah dibatalkan pembeli tidak boleh diselesaikan —
// lisensi tidak boleh terkirim untuk pesanan yang dibatalkan.
if ($order['status'] === 'Dibatalkan') {
    json(['ok' => false, 'error' => 'cancelled', 'message' => 'Pesanan ini sudah dibatalkan pembeli dan tidak bisa diselesaikan.'], 422);
}
if (!empty($order['deleted_at'])) {
    json(['ok' => false, 'error' => 'trashed', 'message' => 'Pesanan ini ada di Sampah. Pulihkan dulu sebelum diselesaikan.'], 422);
}

// ---------- Validasi + simpan file DULU ----------
$attachment = null;
if (!empty($_FILES['file']) && is_array($_FILES['file']) && (($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) {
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
    // Tipe yang diizinkan (ekstensi -> MIME yang diterima). php/html/js/sh
    // dan sejenisnya TIDAK ADA di daftar ini — selalu ditolak.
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
    $safeName = preg_replace('/[\r\n"\\\\]/', '_', $originalName) ?? 'file';
    $safeName = mb_substr(trim($safeName), 0, 120);
    if ($safeName === '') {
        $safeName = 'file.' . $ext;
    }
    $attachment = ['path' => $dest, 'name' => $safeName, 'mime' => $mime, 'size' => $size, 'rel' => 'uploads/license-files/' . $filename];
}

// ---------- Tandai Lunas (bila belum) ----------
$alreadyPaid = $order['status'] === 'Lunas';
if (!$alreadyPaid) {
    if (orders_has_delivered_at($pdo)) {
        $st = $pdo->prepare("UPDATE orders SET status = 'Lunas', delivered_at = NOW() WHERE code = ?");
    } else {
        $st = $pdo->prepare("UPDATE orders SET status = 'Lunas' WHERE code = ?");
    }
    $st->execute([$code]);
}
$deliveredAt = null;
if (orders_has_delivered_at($pdo)) {
    $st = $pdo->prepare('SELECT delivered_at FROM orders WHERE code = ?');
    $st->execute([$code]);
    $deliveredAt = $st->fetchColumn() ?: null;
}

// ---------- Email lisensi (logika sama seperti admin-mark-paid.php) ----------
$items = json_decode($order['items'] ?? '[]', true) ?: [];
$fulfilItems = $items;
if ($productKey !== '') {
    $matched = array_values(array_filter($items, function ($it) use ($productKey) {
        return product_key_for_item($it) === $productKey;
    }));
    if ($matched) {
        $fulfilItems = $matched;
    }
}
$keys = [];
foreach ($fulfilItems as $it) {
    $keys[] = product_key_for_item($it);
}
$licenses = license_map($pdo, $keys);

// Bundle Golden Zone: bila produk terpilih termasuk Golden Zone dan
// bundle (PDF panduan + video tutorial) siap di server, kedua file
// otomatis dilampirkan ke email pembeli. Bundle hanya terkirim dari
// klik admin ini (pembayaran sudah terkonfirmasi manual).
$bundle = golden_zone_bundle_status();
$bundleFiles = [];
if (in_array('golden-zone', $keys, true)) {
    foreach ($bundle['files'] as $bf) {
        if ($bf['exists']) {
            $bundleFiles[] = $bf;
        }
    }
}
$bundleAttached = count($bundleFiles) === count($bundle['files']) && $bundleFiles !== [];

// Subjek + sapaan email menyesuaikan produk yang dibeli (sama seperti
// admin-mark-paid.php): satu produk -> sebut namanya; beberapa produk
// berbeda -> jamak generik; items kosong -> generik lama.
$distinctLabels = [];
foreach ($fulfilItems as $it) {
    $lbl = product_label(product_key_for_item($it));
    if ($lbl !== '' && !in_array($lbl, $distinctLabels, true)) {
        $distinctLabels[] = $lbl;
    }
}
if (count($distinctLabels) === 1) {
    $emailSubject = 'Your ' . $distinctLabels[0] . ' is now active — order ' . $code;
    $thanksLine = 'We have received your payment for order ' . $code . '. Thank you for purchasing ' . $distinctLabels[0] . ' from Kretek FX!';
} elseif (count($distinctLabels) > 1) {
    $emailSubject = 'Your Kretek FX products are now active — order ' . $code;
    $thanksLine = 'We have received your payment for order ' . $code . '. Thank you for shopping with Kretek FX!';
} else {
    $emailSubject = 'Your Kretek FX product is now active — order ' . $code;
    $thanksLine = 'We have received your payment for order ' . $code . '. Thank you for shopping with Kretek FX!';
}

// Susun email ke pembeli.
$sentParts = [];
$missing = [];
$bodyLines = [];
$bodyLines[] = 'Dear ' . $order['name'] . ',';
$bodyLines[] = '';
$bodyLines[] = $thanksLine;
$bodyLines[] = '';
$bodyLines[] = 'Your order includes:';
foreach ($fulfilItems as $it) {
    $key = product_key_for_item($it);
    $label = product_label($key);
    $qty = (int) ($it['qty'] ?? 1);
    $bodyLines[] = '';
    $bodyLines[] = '— ' . $label . ' ×' . $qty;
    if (isset($licenses[$key]) && trim($licenses[$key]) !== '') {
        $bodyLines[] = $licenses[$key];
        $sentParts[] = $key;
    } elseif ($key === 'golden-zone' && $bundleAttached) {
        $bodyLines[] = 'Your Golden Zone guide is attached to this email: the step-by-step PDF guide (Ebook_Trading_MT5_One_Shoot.pdf) and the setup video tutorial (Golden-Zone-Video-Tutorial.mp4). Follow the guide to apply the setup on your MT5 chart.';
        $sentParts[] = $key;
    } else {
        $bodyLines[] = 'Your license/download link for this product will be sent separately by our team. Please keep this email for your records — we will be in touch shortly.';
        $missing[] = $key;
    }
}
if ($bundleFiles) {
    $bodyLines[] = '';
    $bodyLines[] = 'Attached Golden Zone files: ' . implode(', ', array_column($bundleFiles, 'filename')) . '.';
}
if ($attachment) {
    $bodyLines[] = '';
    $bodyLines[] = 'Please find attached the file for this order: ' . $attachment['name'] . '.';
}
$bodyLines[] = '';
$bodyLines[] = 'Total paid: ' . number_format((int) $order['total'], 0, ',', '.') . ' ' . $order['currency'];
$bodyLines[] = '';
$bodyLines[] = 'Need help with activation? Simply reply to this email, or reach our team via live chat at kretekfx.com, email kretekfx@gmail.com, or our Telegram community at t.me/KretekFX.';
$bodyLines[] = '';
$bodyLines[] = 'Best regards,';
$bodyLines[] = 'Kretek FX Team';
$bodyLines[] = ($config['site_url'] ?? 'https://kretekfx.com');

$emailBody = implode("\n", $bodyLines);
$emailHtml = mail_wrap_html(
    $emailSubject,
    mail_text_to_html($emailBody)
);
$attachments = [];
foreach ($bundleFiles as $bf) {
    $attachments[] = ['path' => $bf['path'], 'name' => $bf['filename'], 'mime' => $bf['mime']];
}
if ($attachment) {
    $attachments[] = ['path' => $attachment['path'], 'name' => $attachment['name'], 'mime' => $attachment['mime']];
}
try {
    $emailSent = send_mail_with_attachment(
        $order['email'],
        $emailSubject,
        $emailBody,
        $emailHtml,
        $attachments
    );
} catch (Throwable $e) {
    error_log('KretekFX fulfill-order mail failed for ' . $code . ': ' . $e->getMessage());
    $emailSent = false;
}

// Catat ke riwayat bila email BERHASIL terkirim — termasuk kiriman
// tanpa file (riwayat admin harus mencatat SEMUA pengiriman, bukan
// cuma yang ada lampiran). Email yang gagal tidak dicatat. Penulisan
// riwayat dibungkus try/catch: ini hanya log — kegagalannya tidak
// boleh menggagalkan fulfil yang emailnya sudah terkirim.
$fileAttached = false;
if ($emailSent) {
    try {
        foreach ($bundleFiles as $bf) {
            $ins = $pdo->prepare('INSERT INTO license_file_sends (order_code, buyer_email, buyer_name, original_name, stored_path, size_bytes, mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([$code, $order['email'], $order['name'], $bf['filename'], $bf['rel'], $bf['size'], $bf['mime']]);
            $fileAttached = true;
        }
        if ($attachment) {
            $ins = $pdo->prepare('INSERT INTO license_file_sends (order_code, buyer_email, buyer_name, original_name, stored_path, size_bytes, mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([$code, $order['email'], $order['name'], $attachment['name'], $attachment['rel'], $attachment['size'], $attachment['mime']]);
            $fileAttached = true;
        } elseif (!$bundleFiles) {
            $noFileName = count($distinctLabels) ? implode(', ', $distinctLabels) . ' (email lisensi, tanpa file)' : 'Email lisensi (tanpa file)';
            $noFileName = mb_substr($noFileName, 0, 255);
            $ins = $pdo->prepare('INSERT INTO license_file_sends (order_code, buyer_email, buyer_name, original_name, stored_path, size_bytes, mime) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $ins->execute([$code, $order['email'], $order['name'], $noFileName, '', 0, '']);
        }
    } catch (Throwable $e) {
        error_log('KretekFX fulfill-order history insert failed for ' . $code . ': ' . $e->getMessage());
    }
}

// Bila ada lisensi yang belum tersimpan, kabari owner supaya tidak terlewat.
if ($missing) {
    $to = trim((string) ($config['notify_email'] ?? ''));
    if ($to !== '' && valid_email($to)) {
        $missingLabels = array_map('product_label', array_unique($missing));
        $subject = 'Perhatian: pesanan ' . $code . ' lunas tapi lisensi belum ada';
        $text = "Pesanan $code (pembeli {$order['name']}, {$order['email']}) sudah diselesaikan dan email sudah dikirim ke pembeli.\n\n"
            . "TAPI lisensi untuk produk berikut BELUM tersimpan di tabel product_licenses:\n"
            . '- ' . implode("\n- ", $missingLabels) . "\n\n"
            . "Pembeli sudah diberitahu di emailnya bahwa lisensi akan dikirim menyusul.\n"
            . "Kirim lisensinya sebagai file lampiran dari kartu pesanan $code di halaman admin-orders.html, lalu klik \"Kirim Ulang Lisensi & File\".\n";
        try {
            send_mail($to, $subject, $text,
                mail_wrap_html('Perhatian: lisensi belum ada — pesanan ' . $code, mail_text_to_html($text),
                    'Email ini dikirim otomatis, mohon tidak dibalas bila hanya berisi kode.'));
        } catch (Throwable $e) {
            error_log('KretekFX missing-license notify failed for ' . $code . ': ' . $e->getMessage());
        }
    }
}

if ($emailSent) {
    $message = $alreadyPaid
        ? 'Email lisensi dikirim ulang ke pembeli' . ($fileAttached ? ' beserta lampiran file.' : '.')
        : 'Pesanan ditandai Lunas dan email lisensi dikirim ke pembeli' . ($fileAttached ? ' beserta lampiran file.' : '.');
} else {
    $message = $alreadyPaid
        ? 'Email lisensi gagal dikirim — klik "Kirim Ulang Lisensi & File" untuk mencoba lagi.'
        : 'Pesanan ditandai Lunas, TAPI email lisensi gagal dikirim — klik "Kirim Ulang Lisensi & File" untuk mencoba lagi.';
}

json(['ok' => true, 'code' => $code, 'status' => 'Lunas', 'delivered_at' => $deliveredAt,
    'already_paid' => $alreadyPaid, 'emailed' => $emailSent, 'file_attached' => $fileAttached,
    'bundle_attached' => $emailSent && $bundleAttached,
    'bundle_files' => $emailSent ? array_column($bundleFiles, 'filename') : [],
    'sent_licenses' => array_values(array_unique($sentParts)),
    'missing_licenses' => array_values(array_unique($missing)),
    'message' => $message]);
