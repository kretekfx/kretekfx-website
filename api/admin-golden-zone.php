<?php
/**
 * Admin "Golden Zone" — status + upload bundle panduan (Kretek FX).
 * Dilindungi token admin (lihat api/admin-auth.php): header
 * X-Admin-Token atau field POST admin_token.
 *
 * GET  -> {ok, ready, files:{pdf:{label,filename,exists,size},
 *          video:{...}}} — status bundle di server.
 * POST multipart: pdf (opsional, maks 20 MB) dan/atau video
 *      (opsional, maks 50 MB) -> simpan/replace file bundle dengan
 *      nama tetap aman di uploads/product-files/golden-zone/
 *      (folder dibuat bila belum ada + .htaccess deny direct access).
 *      Respons sama seperti GET + uploaded:[field,...].
 *
 * File bundle TIDAK disimpan di repo dan tidak bisa diakses publik;
 * file hanya terkirim sebagai lampiran email pembeli saat admin
 * klik "Selesaikan Pesanan" untuk pesanan Golden Zone
 * (lihat api/admin-fulfill-order.php).
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
admin_require_token();

function golden_zone_status_json(array $extra = []): void
{
    $status = golden_zone_bundle_status();
    $files = [];
    foreach ($status['files'] as $field => $f) {
        // Path server tidak dikirim ke browser — cukup nama + status.
        $files[$field] = [
            'label' => $f['label'],
            'filename' => $f['filename'],
            'exists' => $f['exists'],
            'size' => $f['size'],
        ];
    }
    json(array_merge(['ok' => true, 'ready' => $status['ready'], 'files' => $files], $extra));
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'GET') {
    golden_zone_status_json();
}
require_method('POST');

$defs = golden_zone_bundle_defs();
$incoming = [];
foreach ($defs as $field => $def) {
    if (!empty($_FILES[$field]) && is_array($_FILES[$field])
        && (($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) {
        $incoming[$field] = $_FILES[$field];
    }
}
if (!$incoming) {
    json(['ok' => false, 'error' => 'no_file',
        'message' => 'Tidak ada file yang diunggah. Pilih file PDF dan/atau video dulu.'], 422);
}

// Validasi SEMUA file dulu sebelum ada yang disimpan, supaya upload
// setengah jadi tidak mengganti bundle yang sudah siap.
foreach ($incoming as $field => $f) {
    $def = $defs[$field];
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $tooBig = in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
        json(['ok' => false, 'error' => $tooBig ? 'too_big' : 'upload_error',
            'message' => $tooBig
                ? 'File ' . $def['label'] . ' melebihi batas ukuran server.'
                : 'Unggah file ' . $def['label'] . ' gagal. Coba lagi.'], 422);
    }
    $size = (int) ($f['size'] ?? 0);
    if ($size <= 0) {
        json(['ok' => false, 'error' => 'empty_file',
            'message' => 'File ' . $def['label'] . ' kosong, tidak bisa disimpan.'], 422);
    }
    if ($size > $def['max']) {
        json(['ok' => false, 'error' => 'too_big',
            'message' => 'Ukuran ' . $def['label'] . ' maksimal ' . (int) ($def['max'] / 1048576) . ' MB.'], 422);
    }
    $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext !== $def['ext']) {
        json(['ok' => false, 'error' => 'not_allowed',
            'message' => 'File ' . $def['label'] . ' harus berformat .' . $def['ext'] . '.'], 422);
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file((string) $f['tmp_name']);
    if (!in_array($mime, $def['mimes'], true)) {
        json(['ok' => false, 'error' => 'not_allowed',
            'message' => 'Isi file ' . $def['label'] . ' tidak cocok dengan tipenya (' . $mime . '). File ditolak.'], 422);
    }
}

if (!golden_zone_ensure_bundle_dir()) {
    json(['ok' => false, 'error' => 'save_failed',
        'message' => 'Folder bundle tidak bisa dibuat di server. Coba lagi.'], 500);
}
$dir = golden_zone_bundle_dir();
$uploaded = [];
foreach ($incoming as $field => $f) {
    $dest = $dir . '/' . $defs[$field]['filename'];
    if (!move_uploaded_file((string) $f['tmp_name'], $dest)) {
        json(['ok' => false, 'error' => 'save_failed',
            'message' => 'File ' . $defs[$field]['label'] . ' tidak bisa disimpan di server. Coba lagi.'], 500);
    }
    @chmod($dest, 0640);
    $uploaded[] = $field;
}

golden_zone_status_json(['uploaded' => $uploaded,
    'message' => 'Bundle Golden Zone tersimpan di server.']);
