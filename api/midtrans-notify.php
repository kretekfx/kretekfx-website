<?php
/**
 * POST (webhook Midtrans) -> terima notifikasi pembayaran.
 *
 * Dipanggil server Midtrans (bukan browser) setiap status pembayaran
 * berubah. Daftarkan URL endpoint ini di dashboard Midtrans
 * (Settings > Configuration > Payment Notification URL):
 * https://kretekfx.com/api/midtrans-notify.php
 *
 * KERANGKA (dorman): selama 'midtrans_server_key' di config.php server
 * masih kosong, endpoint ini menolak bersih dan tidak mengubah apa pun.
 *
 * Urutan penanganan (sesuai docs.midtrans.com):
 *  1. Verifikasi signature_key DULU (SHA512 order_id + status_code +
 *     gross_amount + serverKey). Tidak cocok -> HTTP 403, jangan ubah
 *     apa pun. Keamanan endpoint ini HANYA dari signature ini.
 *  2. Cocokkan gross_amount dengan total order di database.
 *     Tidak cocok -> tolak, jangan ubah apa pun.
 *  3. settlement, atau capture + fraud_status accept (dan status_code
 *     200) -> jalankan rutinitas Lunas yang SAMA seperti
 *     api/admin-mark-paid.php (tandai Lunas + kirim email lisensi +
 *     notif owner). Idempotent: notifikasi ganda untuk order yang
 *     sudah Lunas tidak mengirim ulang email.
 *  4. Status lain (pending/deny/cancel/expire/failure, capture
 *     challenge/deny) -> HANYA dicatat; status order TIDAK diubah
 *     di fase kerangka ini.
 *  5. Semua notifikasi dicatat ke log audit (midtrans_log()).
 *     Bila penanda Lunas gagal karena alasan teknis, balas HTTP 500
 *     supaya Midtrans mengirim ulang notifikasinya.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/midtrans-lib.php';
require_method('POST');

$raw = file_get_contents('php://input');
$notif = json_decode($raw ?: '', true);
if (!is_array($notif) || empty($notif['order_id'])) {
    midtrans_log(['event' => 'invalid_payload', 'raw' => mb_substr((string) $raw, 0, 500)]);
    json(['ok' => false, 'error' => 'input', 'message' => 'Payload notifikasi tidak valid.'], 400);
}

$orderId = strtoupper(trim((string) $notif['order_id']));
$serverKey = (string) ($config['midtrans_server_key'] ?? '');

// DORMAN: tanpa server key, tidak ada signature yang bisa diverifikasi.
if ($serverKey === '') {
    midtrans_log(['event' => 'not_configured', 'order_id' => $orderId]);
    json(['ok' => false, 'error' => 'midtrans_not_configured',
        'message' => 'Midtrans belum dikonfigurasi.'], 503);
}

// 1. Verifikasi signature DULU — tidak cocok = bukan dari Midtrans.
if (!midtrans_verify_signature($notif, $serverKey)) {
    midtrans_log(['event' => 'bad_signature', 'order_id' => $orderId,
        'transaction_status' => (string) ($notif['transaction_status'] ?? ''),
        'gross_amount' => (string) ($notif['gross_amount'] ?? '')]);
    json(['ok' => false, 'error' => 'bad_signature', 'message' => 'Signature notifikasi tidak cocok.'], 403);
}

// 2. Cari order + tentukan aksi (murni, tanpa efek samping).
$st = $pdo->prepare('SELECT * FROM orders WHERE code = ?');
$st->execute([$orderId]);
$order = $st->fetch() ?: null;
$decision = midtrans_decide_action($notif, $order);

if ($decision['action'] === 'reject_unknown_order') {
    midtrans_log(['event' => 'unknown_order', 'order_id' => $orderId]);
    json(['ok' => false, 'error' => 'not_found', 'message' => 'Pesanan tidak ditemukan.'], 404);
}
if ($decision['action'] === 'reject_amount') {
    midtrans_log(['event' => 'amount_mismatch', 'order_id' => $orderId,
        'expected_total' => (int) $order['total'],
        'gross_amount' => (string) ($notif['gross_amount'] ?? '')]);
    json(['ok' => false, 'error' => 'amount_mismatch', 'message' => 'Jumlah pembayaran tidak cocok dengan total pesanan.'], 422);
}
if ($decision['action'] === 'log_only') {
    midtrans_log(['event' => 'logged_only', 'order_id' => $orderId,
        'transaction_status' => (string) ($notif['transaction_status'] ?? ''),
        'fraud_status' => (string) ($notif['fraud_status'] ?? ''),
        'reason' => $decision['reason']]);
    json(['ok' => true, 'order_id' => $orderId, 'action' => 'logged_only',
        'message' => 'Notifikasi dicatat; status pesanan tidak diubah.']);
}

// 3. Lunas: jalankan rutinitas yang sama seperti admin-mark-paid.
$paid = midtrans_mark_paid($config, $orderId);
if ($paid['cancelled']) {
    midtrans_log(['event' => 'order_cancelled', 'order_id' => $orderId]);
    json(['ok' => true, 'order_id' => $orderId, 'action' => 'order_cancelled',
        'message' => 'Pesanan sudah dibatalkan; tidak ditandai Lunas.']);
}
if (!$paid['ok']) {
    midtrans_log(['event' => 'mark_paid_failed', 'order_id' => $orderId,
        'error' => (string) $paid['error']]);
    // HTTP 500 supaya Midtrans mengirim ulang notifikasi nanti.
    json(['ok' => false, 'error' => 'mark_paid_failed',
        'message' => 'Gagal menandai Lunas; notifikasi akan dikirim ulang Midtrans.'], 500);
}
midtrans_log(['event' => 'marked_paid', 'order_id' => $orderId,
    'already_paid' => $paid['already_paid'],
    'transaction_status' => (string) ($notif['transaction_status'] ?? '')]);
json(['ok' => true, 'order_id' => $orderId,
    'action' => $paid['already_paid'] ? 'already_paid' : 'marked_paid',
    'message' => 'Pesanan ditandai Lunas dan email lisensi dikirim.']);
