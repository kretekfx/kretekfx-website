<?php
/**
 * Kretek FX — pustaka kerangka Midtrans (DORMAN / skeleton).
 *
 * Backend saja, tanpa mengaktifkan apa pun di toko live. Selama
 * 'midtrans_server_key' di config.php server masih kosong, semua
 * endpoint Midtrans menolak bersih ("Midtrans belum dikonfigurasi")
 * dan TIDAK PERNAH memanggil API Midtrans. Transfer manual tetap
 * satu-satunya cara bayar yang aktif.
 *
 * File terkait:
 *  - api/midtrans-snap.php    : POST {code} -> Snap token (customer login)
 *  - api/midtrans-notify.php  : webhook notifikasi pembayaran Midtrans
 *  - api/MIDTRANS_SKELETON.md : dokumen aktivasi lengkap (di working copy;
 *    tidak ikut ter-push karena push_store.py hanya mengunggah
 *    .php/.sql/.example — ringkasan aktivasi ada di bawah ini)
 *
 * AKTIVASI NANTI (ringkas):
 *  1. Daftar di midtrans.com, ambil kunci di dashboard
 *     Settings > Access Keys (tab Sandbox dulu, Production bila live).
 *  2. Isi di api/config.php SERVER (jangan di repo):
 *     'midtrans_server_key' => 'ISI_SERVER_KEY_MIDTRANS_DI_SINI',
 *     'midtrans_client_key' => 'ISI_CLIENT_KEY_MIDTRANS_DI_SINI',
 *     'midtrans_is_production' => false,   // true bila production
 *  3. Daftarkan Notification URL di dashboard Midtrans
 *     (Settings > Configuration):
 *     https://kretekfx.com/api/midtrans-notify.php
 *  4. Hubungkan tombol bayar di checkout ke api/midtrans-snap.php +
 *     Snap.js (URL ada di midtrans_snap_js_url() di bawah).
 *  5. Tes sandbox: bayar dengan kartu tes 4811 1111 1111 1114
 *     (CVV 123, expiry bebas di masa depan, OTP 112233); VA/QRIS/
 *     e-wallet lewat simulator di dashboard Midtrans. Cek pesanan
 *     jadi Lunas sendiri + email lisensi masuk, dan cek log
 *     midtrans-notify.log.
 *  6. Bila semua tes lolos, ganti ke kunci Production.
 *
 * Referensi (docs.midtrans.com, dicek 2026-12-09):
 *  - Snap transaction API: POST {sandbox: app.sandbox.midtrans.com,
 *    production: app.midtrans.com}/snap/v1/transactions, Basic Auth
 *    = base64(ServerKey + ":").
 *  - Notifikasi: POST JSON; signature_key =
 *    SHA512(order_id + status_code + gross_amount + serverKey).
 *  - transaction_status: capture (kartu; cek fraud_status),
 *    settlement (lunas), pending, deny, cancel, expire, failure.
 *  - Selalu balas 200 dengan cepat; notifikasi bisa datang ganda
 *    atau tidak berurutan — handler ini idempotent per order_id.
 *
 * KEAMANAN:
 *  - Server Key TIDAK PERNAH keluar dari server (tidak ke browser,
 *    tidak ke repo, tidak ke log). Client Key aman di browser.
 *  - "Lunas" hanya ditulis oleh notifikasi terverifikasi (signature
 *    cocok + jumlah cocok) — tidak pernah dari callback browser.
 *  - Rutinitas Lunas dipakai ULANG lewat panggilan HTTP internal ke
 *    api/admin-mark-paid.php (fungsi midtrans_mark_paid) — logika
 *    kirim lisensi TIDAK diduplikasi di sini.
 */
declare(strict_types=1);

/** Midtrans dianggap terkonfigurasi bila server key sudah diisi. */
function midtrans_is_configured(array $config): bool
{
    return trim((string) ($config['midtrans_server_key'] ?? '')) !== '';
}

/** true = production, false = sandbox. */
function midtrans_is_production(array $config): bool
{
    return !empty($config['midtrans_is_production']);
}

/** URL Snap transaction API sesuai environment (docs.midtrans.com). */
function midtrans_snap_url(array $config): string
{
    return midtrans_is_production($config)
        ? 'https://app.midtrans.com/snap/v1/transactions'
        : 'https://app.sandbox.midtrans.com/snap/v1/transactions';
}

/** URL Snap.js untuk checkout (dipakai nanti saat aktivasi frontend). */
function midtrans_snap_js_url(array $config): string
{
    return midtrans_is_production($config)
        ? 'https://app.midtrans.com/snap/snap.js'
        : 'https://app.sandbox.midtrans.com/snap/snap.js';
}

/** signature_key notifikasi =
 * SHA512(order_id + status_code + gross_amount + serverKey).
 * PENTING: gross_amount dipakai persis seperti yang dikirim Midtrans
 * (string apa adanya), jangan diformat ulang. */
function midtrans_signature(string $orderId, string $statusCode, string $grossAmount, string $serverKey): string
{
    return hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
}

/** Verifikasi signature_key satu notifikasi. Salah/ kosong = tolak. */
function midtrans_verify_signature(array $notif, string $serverKey): bool
{
    $given = (string) ($notif['signature_key'] ?? '');
    if ($given === '' || $serverKey === '') {
        return false;
    }
    $expected = midtrans_signature(
        (string) ($notif['order_id'] ?? ''),
        (string) ($notif['status_code'] ?? ''),
        (string) ($notif['gross_amount'] ?? ''),
        $serverKey
    );
    return hash_equals(strtolower($expected), strtolower($given));
}

/** Tentukan aksi untuk satu notifikasi Midtrans (setelah signature
 * terverifikasi). MURNI — tidak menulis apa pun, supaya gampang dites.
 * Kembalikan ['action' => ..., 'reason' => ...]:
 *  - 'mark_paid'            : settlement, atau capture + fraud accept
 *                             (dan status_code 200) -> jalankan Lunas
 *  - 'log_only'             : status lain (pending/deny/cancel/expire/
 *                             failure, capture challenge/deny) -> hanya
 *                             dicatat, status order TIDAK diubah
 *  - 'reject_amount'        : gross_amount tidak cocok dengan total order
 *  - 'reject_unknown_order' : order_id tidak ada di database */
function midtrans_decide_action(array $notif, ?array $order): array
{
    $status = (string) ($notif['transaction_status'] ?? '');
    $fraud = (string) ($notif['fraud_status'] ?? '');
    $statusCode = (string) ($notif['status_code'] ?? '');
    if ($order === null) {
        return ['action' => 'reject_unknown_order', 'reason' => 'order_id tidak ditemukan di database'];
    }
    if ((int) ($notif['gross_amount'] ?? 0) !== (int) $order['total']) {
        return ['action' => 'reject_amount', 'reason' => 'gross_amount tidak cocok dengan total order'];
    }
    $paid = $statusCode === '200'
        && ($status === 'settlement' || ($status === 'capture' && $fraud === 'accept'));
    if ($paid) {
        return ['action' => 'mark_paid', 'reason' => 'pembayaran lunas (' . $status . ')'];
    }
    return ['action' => 'log_only', 'reason' => 'status ' . $status . ' — hanya dicatat, order tidak diubah'];
}

/** Susun body Snap transaction dari satu order database.
 * order_id = kode pesanan toko (TK-xxxxxx); gross_amount = total IDR.
 * item_details diambil dari items order; bila jumlah harga item tidak
 * sama dengan total order, dikirim satu baris generik supaya jumlahnya
 * selalu cocok dengan gross_amount (Midtrans menolak bila tidak cocok).
 * Butuh product_key_for_item() dari license-lib.php — panggil hanya
 * dari endpoint yang sudah require license-lib.php. */
function midtrans_build_snap_payload(array $order, array $items): array
{
    $code = (string) $order['code'];
    $total = (int) $order['total'];
    $details = [];
    $sum = 0;
    foreach ($items as $it) {
        $price = (int) ($it['price'] ?? 0);
        $qty = (int) ($it['qty'] ?? 1);
        if ($price <= 0 || $qty <= 0) {
            continue;
        }
        $sum += $price * $qty;
        $details[] = [
            'id' => product_key_for_item($it),
            'price' => $price,
            'quantity' => $qty,
            'name' => mb_substr((string) ($it['name'] ?? 'Produk'), 0, 50),
        ];
    }
    if ($details === [] || $sum !== $total) {
        // Fallback satu baris supaya total selalu cocok dengan gross_amount.
        $details = [[
            'id' => 'pesanan',
            'price' => $total,
            'quantity' => 1,
            'name' => 'Pesanan Kretek FX ' . $code,
        ]];
    }
    return [
        'transaction_details' => ['order_id' => $code, 'gross_amount' => $total],
        'item_details' => $details,
        'customer_details' => [
            'first_name' => mb_substr((string) $order['name'], 0, 50),
            'email' => (string) $order['email'],
            'phone' => (string) $order['whatsapp'],
        ],
    ];
}

/** Minta Snap token ke Midtrans (SATU-SATUNYA tempat yang memanggil API
 * Midtrans). Kembalikan ['ok'=>bool, 'token'=>?string,
 * 'redirect_url'=>?string, 'error'=>?string, 'http_code'=>int].
 * JANGAN panggil fungsi ini bila midtrans_is_configured() false. */
function midtrans_request_snap_token(array $config, array $payload): array
{
    $serverKey = (string) ($config['midtrans_server_key'] ?? '');
    $url = midtrans_snap_url($config);
    $auth = base64_encode($serverKey . ':');
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: Basic ' . $auth,
    ];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['ok' => false, 'token' => null, 'redirect_url' => null,
                'error' => 'curl: ' . $curlErr, 'http_code' => 0];
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 20,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $httpCode = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int) $m[1];
        }
        if ($resp === false) {
            return ['ok' => false, 'token' => null, 'redirect_url' => null,
                'error' => 'HTTP request ke Midtrans gagal', 'http_code' => $httpCode];
        }
    }
    $data = json_decode((string) $resp, true);
    if (!is_array($data) || empty($data['token'])) {
        $msg = is_array($data)
            ? (string) ($data['error_messages'][0] ?? $data['message'] ?? 'respons Midtrans tidak dikenal')
            : 'respons Midtrans bukan JSON';
        return ['ok' => false, 'token' => null, 'redirect_url' => null,
            'error' => 'Midtrans HTTP ' . $httpCode . ': ' . $msg, 'http_code' => $httpCode];
    }
    return ['ok' => true, 'token' => (string) $data['token'],
        'redirect_url' => (string) ($data['redirect_url'] ?? ''),
        'error' => null, 'http_code' => $httpCode];
}

/** Jalankan rutinitas Lunas yang SAMA seperti api/admin-mark-paid.php
 * (tandai Lunas + kirim email lisensi + notif owner bila lisensi belum
 * ada) lewat panggilan HTTP internal ke endpoint itu sendiri — logika
 * kirim lisensi TIDAK diduplikasi di sini. Token admin diambil dari
 * config server dan tidak pernah keluar dari server. Idempotent:
 * pesanan yang sudah Lunas dikembalikan already_paid=true tanpa
 * mengirim ulang email (perilaku admin-mark-paid.php).
 * Kembalikan ['ok'=>bool, 'already_paid'=>bool, 'cancelled'=>bool,
 * 'error'=>?string]. 'cancelled' = pesanan sudah Dibatalkan (tidak
 * bisa Lunas — jangan retry). Bila panggilan internal gagal (mis.
 * loopback diblokir), ok=false dan caller harus membalas HTTP 500
 * supaya Midtrans mengirim ulang notifikasinya. */
function midtrans_mark_paid(array $config, string $code): array
{
    $fail = static function (string $err): array {
        return ['ok' => false, 'already_paid' => false, 'cancelled' => false, 'error' => $err];
    };
    $siteUrl = rtrim((string) ($config['site_url'] ?? 'https://kretekfx.com'), '/');
    $url = $siteUrl . '/api/admin-mark-paid.php';
    $token = (string) ($config['admin_token'] ?? '');
    if ($token === '') {
        return $fail('admin_token belum diatur di config.php');
    }
    $body = json_encode(['code' => $code, 'resend' => false], JSON_UNESCAPED_UNICODE);
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-Admin-Token: ' . $token];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return $fail('panggilan internal admin-mark-paid gagal (curl: ' . $curlErr . ')');
        }
    } else {
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => 25,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $httpCode = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $httpCode = (int) $m[1];
        }
        if ($resp === false) {
            return $fail('panggilan internal admin-mark-paid gagal (HTTP ' . $httpCode . ')');
        }
    }
    $data = json_decode((string) $resp, true);
    if (!is_array($data)) {
        return $fail('respons admin-mark-paid bukan JSON (HTTP ' . $httpCode . ')');
    }
    if (!empty($data['ok'])) {
        return ['ok' => true, 'already_paid' => !empty($data['already_paid']),
            'cancelled' => false, 'error' => null];
    }
    if (($data['error'] ?? '') === 'cancelled') {
        return ['ok' => false, 'already_paid' => false, 'cancelled' => true,
            'error' => (string) ($data['message'] ?? 'pesanan dibatalkan')];
    }
    return $fail((string) ($data['message'] ?? ($data['error'] ?? 'admin-mark-paid gagal')));
}

/** Lokasi file log audit notifikasi. Di Hostinger, api/ ada di
 * public_html — simpan DUA tingkat di atas (~/domains/kretekfx.com/)
 * supaya log tidak bisa diunduh lewat web. Bila direktori itu tidak
 * ada/tidak bisa ditulis (mis. lingkungan lain), fallback ke api/. */
function midtrans_log_path(): string
{
    $outside = dirname(__DIR__, 2) . '/midtrans-notify.log';
    $dir = dirname($outside);
    if (is_dir($dir) && is_writable($dir)) {
        return $outside;
    }
    return __DIR__ . '/midtrans-notify.log';
}

/** Catat satu notifikasi Midtrans ke log audit (satu baris JSON per
 * notifikasi) + satu baris ringkas ke error_log server. Tidak pernah
 * melempar — kegagalan tulis log tidak boleh menggagalkan webhook. */
function midtrans_log(array $entry): void
{
    $entry['logged_at'] = date('Y-m-d H:i:s');
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE);
    if ($line === false) {
        $line = '{"event":"log_encode_failed"}';
    }
    try {
        @file_put_contents(midtrans_log_path(), $line . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        // Lanjut: error_log di bawah tetap jalan.
    }
    error_log('KretekFX midtrans-notify: ' . $line);
}
