<?php
/**
 * POST {code, resend?} -> tandai pesanan LUNAS dan kirim lisensi ke pembeli.
 * Dilindungi token admin (lihat api/admin-auth.php).
 *
 * Alur:
 *  1. Cari pesanan berdasarkan kode. Pesanan tamu (customer_id NULL) tetap
 *     bisa — email pembeli ada di tabel orders.
 *  2. Bila status sudah 'Lunas' dan tanpa resend=true -> idempotent:
 *     TIDAK mengirim ulang email, hanya mengembalikan status yang sudah ada.
 *  3. Bila belum lunas (atau resend=true): set status 'Lunas' +
 *     delivered_at, lalu email pembeli berisi lisensi tiap produk dari
 *     tabel product_licenses. Produk yang lisensinya belum tersimpan
 *     ditulis jelas di email pembeli ("akan dikirim menyusul oleh admin")
 *     DAN dilaporkan ke owner lewat email, supaya tidak ada pesanan yang
 *     diam-diam setengah terkirim.
 * Gagal kirim email ke pembeli tidak membatalkan status Lunas — respons
 * mengembalikan email_sent=false supaya admin bisa klik "Kirim ulang".
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
require_method('POST');
admin_require_token();

$data = body();
$code = strtoupper(trim((string) ($data['code'] ?? '')));
$resend = !empty($data['resend']);
if (!preg_match('/^TK-\d{6}$/', $code)) {
    json(['ok' => false, 'error' => 'input', 'message' => 'Kode pesanan tidak valid.'], 422);
}

$st = $pdo->prepare('SELECT * FROM orders WHERE code = ?');
$st->execute([$code]);
$order = $st->fetch();
if (!$order) {
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}

// Pesanan yang sudah dibatalkan pembeli tidak boleh ditandai Lunas —
// lisensi tidak boleh terkirim untuk pesanan yang dibatalkan.
if ($order['status'] === 'Dibatalkan') {
    json(['ok' => false, 'error' => 'cancelled', 'message' => 'Pesanan ini sudah dibatalkan pembeli dan tidak bisa ditandai Lunas.'], 422);
}

$alreadyPaid = $order['status'] === 'Lunas';
if ($alreadyPaid && !$resend) {
    json(['ok' => true, 'code' => $code, 'already_paid' => true, 'resent' => false,
        'message' => 'Pesanan sudah Lunas sebelumnya — email lisensi tidak dikirim ulang.']);
}

// Tandai lunas (atau perbarui waktu kirim bila resend).
if (orders_has_delivered_at($pdo)) {
    $st = $pdo->prepare("UPDATE orders SET status = 'Lunas', delivered_at = NOW() WHERE code = ?");
} else {
    $st = $pdo->prepare("UPDATE orders SET status = 'Lunas' WHERE code = ?");
}
$st->execute([$code]);

$items = json_decode($order['items'] ?? '[]', true) ?: [];
$keys = [];
foreach ($items as $it) {
    $keys[] = product_key_for_item($it);
}
$licenses = license_map($pdo, $keys);

// Subjek + sapaan email menyesuaikan produk yang dibeli (permintaan user
// 9 Des 2026): satu produk -> sebut namanya; beberapa produk berbeda ->
// jamak generik; items kosong -> generik lama.
$distinctLabels = [];
foreach ($items as $it) {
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
foreach ($items as $it) {
    $key = product_key_for_item($it);
    $label = product_label($key);
    $qty = (int) ($it['qty'] ?? 1);
    $bodyLines[] = '';
    $bodyLines[] = '— ' . $label . ' ×' . $qty;
    if (isset($licenses[$key]) && trim($licenses[$key]) !== '') {
        $bodyLines[] = $licenses[$key];
        $sentParts[] = $key;
    } else {
        $bodyLines[] = 'Your license/download link for this product will be sent separately by our team. Please keep this email for your records — we will be in touch shortly.';
        $missing[] = $key;
    }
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
$emailSent = send_mail(
    $order['email'],
    $emailSubject,
    $emailBody,
    $emailHtml
);

// Bila ada lisensi yang belum tersimpan, kabari owner supaya tidak terlewat.
if ($missing) {
    $to = trim((string) ($config['notify_email'] ?? ''));
    if ($to !== '' && valid_email($to)) {
        $missingLabels = array_map('product_label', array_unique($missing));
        $subject = 'Perhatian: pesanan ' . $code . ' lunas tapi lisensi belum ada';
        $text = "Pesanan $code (pembeli {$order['name']}, {$order['email']}) sudah ditandai Lunas dan email sudah dikirim ke pembeli.\n\n"
            . "TAPI lisensi untuk produk berikut BELUM tersimpan di tabel product_licenses:\n"
            . '- ' . implode("\n- ", $missingLabels) . "\n\n"
            . "Pembeli sudah diberitahu di emailnya bahwa lisensi akan dikirim menyusul.\n"
            . "Segera isi lisensinya di halaman admin-orders.html, lalu klik \"Kirim ulang\" pada pesanan $code.\n";
        try {
            send_mail($to, $subject, $text,
                mail_wrap_html('Perhatian: lisensi belum ada — pesanan ' . $code, mail_text_to_html($text),
                    'Email ini dikirim otomatis, mohon tidak dibalas bila hanya berisi kode.'));
        } catch (Throwable $e) {
            error_log('KretekFX missing-license notify failed for ' . $code . ': ' . $e->getMessage());
        }
    }
}

json(['ok' => true, 'code' => $code, 'already_paid' => $alreadyPaid, 'resent' => $resend,
    'email_sent' => $emailSent, 'sent_licenses' => array_values(array_unique($sentParts)),
    'missing_licenses' => array_values(array_unique($missing)),
    'message' => $emailSent
        ? 'Pesanan ditandai Lunas dan email lisensi dikirim ke pembeli.'
        : 'Pesanan ditandai Lunas, TAPI email lisensi gagal dikirim — klik "Kirim ulang" untuk mencoba lagi.']);
