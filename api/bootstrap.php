<?php
/**
 * Kretek FX — bootstrap API auth pelanggan.
 * Dipakai semua endpoint di api/*.php. Tidak menampilkan output sendiri.
 */
declare(strict_types=1);

require_once __DIR__ . '/mail-template.php';
require_once __DIR__ . '/payments.php';
require_once __DIR__ . '/telegram.php';

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'server_belum_dikonfigurasi',
        'message' => 'config.php belum dibuat di server. Lihat SETUP_AUTH.md.']);
    exit;
}
$config = require $configFile;

// --- Session: cookie aman, hanya server yang bisa baca (HttpOnly) ---
$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30, // 30 hari
    'path' => '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- Koneksi database (PDO, prepared statement di semua query) ---
try {
    $pdo = new PDO(
        'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=' . ($config['db_charset'] ?? 'utf8mb4'),
        $config['db_user'],
        $config['db_pass'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(503);
    json(['ok' => false, 'error' => 'db_error', 'message' => 'Database tidak bisa dihubungi.']);
    exit;
}

function json(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    return is_array($data) ? $data : [];
}

function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        json(['ok' => false, 'error' => 'method_not_allowed'], 405);
    }
}

function clean_email(string $email): string
{
    return mb_strtolower(trim($email));
}

function valid_email(string $email): bool
{
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 190;
}

function clean_wa(string $wa): string
{
    $d = preg_replace('/\D+/', '', $wa ?? '');
    if (str_starts_with($d, '0')) {
        $d = '62' . substr($d, 1);
    }
    return $d;
}

function valid_wa(string $wa): bool
{
    return (bool) preg_match('/^628\d{7,12}$/', clean_wa($wa));
}

function current_customer(): ?array
{
    global $pdo;
    if (empty($_SESSION['customer_id'])) {
        return null;
    }
    $st = $pdo->prepare('SELECT id, name, email, whatsapp, email_verified_at, created_at FROM customers WHERE id = ?');
    $st->execute([(int) $_SESSION['customer_id']]);
    $row = $st->fetch();
    return $row ?: null;
}

function login_customer(array $customer): void
{
    session_regenerate_id(true);
    $_SESSION['customer_id'] = (int) $customer['id'];
}

function public_customer(array $c): array
{
    return [
        'id' => (int) $c['id'],
        'name' => $c['name'],
        'email' => $c['email'],
        'whatsapp' => $c['whatsapp'],
        'email_verified_at' => $c['email_verified_at'] ?? null,
        'created_at' => $c['created_at'] ?? null,
    ];
}

/** Kirim email apa pun. Jalur utama SMTP bila dikonfigurasi di config.php,
 * fallback mail() bila SMTP gagal; bila SMTP tidak dikonfigurasi, mail()
 * seperti dulu. Dipakai OTP, notifikasi owner, dan pengiriman lisensi.
 * Bila $html diisi, pesan dikirim sebagai multipart/alternative
 * (teks polos + HTML bermerek); bila tidak, tetap teks polos seperti dulu. */
function send_mail(string $email, string $subject, string $text, ?string $html = null): bool
{
    return send_mail_with_attachment($email, $subject, $text, $html, []);
}

/** Kirim email dengan lampiran file (dipakai "Kirim File ke Pembeli").
 * $attachments: daftar ['path' => ..., 'name' => ... (nama tampil),
 * 'mime' => ...]. Transportasi: SMTP dulu bila dikonfigurasi di config.php
 * (mail() di shared hosting sering diterima server lokal tapi tidak pernah
 * sampai ke Gmail), fallback mail() bila SMTP gagal — hanya isi pesannya
 * yang jadi multipart/mixed. */
function send_mail_with_attachment(string $email, string $subject, string $text, ?string $html, array $attachments): bool
{
    global $config;
    $part = mail_multipart_with_attachments($text, $html, $attachments);
    $headers = 'From: ' . ($config['mail_from_name'] ?? 'Kretek FX') . ' <' . $config['mail_from'] . ">\r\n"
        . "Reply-To: " . $config['mail_from'] . "\r\n"
        . $part['headers'];

    // SMTP DULU bila dikonfigurasi (lihat SETUP_AUTH.md).
    // smtp_send() menambahkan sendiri From/Reply-To/Subject, jadi yang
    // diteruskan hanya header isi ($part['headers': MIME + Content-Type).
    // Bila SMTP gagal (false) atau melempar error, lanjut ke mail() di
    // bawah sebagai fallback — satu kegagalan SMTP tidak boleh
    // menggagalkan seluruh pengiriman.
    if (!empty($config['smtp_host']) && !empty($config['smtp_user'])) {
        require_once __DIR__ . '/smtp.php';
        try {
            if (smtp_send($config, $email, $subject, $part['body'], $part['headers'])) {
                return true;
            }
        } catch (Throwable $e) {
            error_log('KretekFX smtp_send gagal, fallback ke mail(): ' . $e->getMessage());
        }
    }

    $sent = @mail($email, $subject, $part['body'], $headers);
    if ($sent) {
        return true;
    }
    return false;
}

/** Kirim kode OTP ke email. */
function send_otp_mail(string $email, string $code, string $purpose): bool
{
    global $config;
    $subject = $purpose === 'login'
        ? 'Kretek FX login code: ' . $code
        : 'Kretek FX verification code: ' . $code;
    $codeLabel = $purpose === 'login' ? 'login code' : 'verification code';
    $text = "Hello,\n\nYour Kretek FX $codeLabel: $code\n\n"
        . "This code is valid for 10 minutes and can be used only once. "
        . "For your security, please do not share this code with anyone, including anyone claiming to be a Kretek FX admin.\n\n"
        . "If you did not request this code, you can safely ignore this email.\n\n"
        . "Best regards,\nKretek FX Team\n" . ($config['site_url'] ?? 'https://kretekfx.com');
    return send_mail($email, $subject, $text, mail_otp_html($code, $purpose));
}

/** Kabari owner (email di config notify_email) bila ada pesanan baru.
 * Gagal kirim TIDAK boleh menggagalkan pesanan — caller wajib membungkus
 * dengan try/catch dan mengabaikan hasil false. */
function notify_owner_new_order(string $code, string $name, string $email, string $wa, array $items, int $total, string $currency, string $payment): bool
{
    global $config;
    if (($config['notify_on_order'] ?? true) === false) {
        return false;
    }
    $to = trim((string) ($config['notify_email'] ?? ''));
    if ($to === '' || !valid_email($to)) {
        return false;
    }
    $lines = [];
    foreach ($items as $it) {
        $lines[] = '- ' . ($it['name'] ?? 'Produk') . ' ×' . (int) ($it['qty'] ?? 1)
            . ' — ' . number_format((int) ($it['price'] ?? 0), 0, ',', '.') . ' ' . $currency;
    }
    $subject = 'Pesanan baru Kretek FX: ' . $code . ' — ' . number_format($total, 0, ',', '.') . ' ' . $currency;
    $text = "Ada pesanan baru di Kretek FX.\n\n"
        . "Kode pesanan: $code\n"
        . "Pembeli: $name\n"
        . "Email: $email\n"
        . "WhatsApp: $wa\n"
        . "Pembayaran: $payment\n"
        . "Total: " . number_format($total, 0, ',', '.') . " $currency\n"
        . "Waktu: " . date('Y-m-d H:i:s') . " (waktu server)\n\n"
        . "Item:\n" . implode("\n", $lines) . "\n\n"
        . "Buka halaman admin pesanan untuk menandai Lunas dan mengirim lisensi:\n"
        . ($config['site_url'] ?? 'https://kretekfx.com') . "/admin-orders.html\n";
    $html = mail_wrap_html('Pesanan Baru — ' . $code, mail_text_to_html($text),
        'Email ini dikirim otomatis, mohon tidak dibalas bila hanya berisi kode.');
    return send_mail($to, $subject, $text, $html);
}

/** Email konfirmasi ke PEMBELI, langsung setelah pesanan dibuat.
 * Isinya: kode pesanan, metode bayar + bank yang dipilih (nama bank,
 * nomor rekening, pemegang rekening), rincian item (nama + varian,
 * jumlah, harga satuan, subtotal per baris) + total yang harus dibayar,
 * langkah transfer, dan info bahwa lisensi dikirim setelah pembayaran
 * terkonfirmasi. Info pesanan + rekening tampil MENURUN (vertikal, satu
 * info per baris — permintaan user 10 Des 2026): Order / Payment /
 * Total due / Pay to; bila metode bayar tidak cocok, info pesanan tetap
 * vertikal lalu tiap rekening tampil sebagai bank (pemegang) + nomor
 * rekening di baris sendiri. Di versi HTML, nama bank, nomor rekening,
 * dan nama pemegang ditebalkan (<strong>); nomor rekening tetap satu
 * string utuh di baris sendiri supaya mudah disalin. Email ini TIDAK
 * berisi lisensi, kode lisensi, link download, atau lampiran apa pun.
 * Gagal kirim TIDAK boleh menggagalkan pesanan — caller wajib membungkus
 * dengan try/catch dan mengabaikan hasil false. */
function notify_buyer_order_received(string $code, string $name, string $email, array $items, int $total, string $currency, string $payment, ?float $usdtAmount = null): bool
{
    global $config;
    if (!valid_email($email)) {
        return false;
    }
    $fmtMoney = function (int $amount) use ($currency): string {
        return number_format($amount, 0, ',', '.') . ' ' . $currency;
    };
    $lines = [];
    foreach ($items as $it) {
        $qty = max(1, (int) ($it['qty'] ?? 1));
        $unit = (int) ($it['price'] ?? 0);
        $lines[] = '- ' . ($it['name'] ?? 'Produk') . "\n"
            . '  Qty: ' . $qty . ' · Unit price: ' . $fmtMoney($unit)
            . ' · Subtotal: ' . $fmtMoney($unit * $qty);
    }
    $totalFmt = $fmtMoney($total);
    $pm = kfx_payment_for($payment);
    // Pesanan crypto USDT (BEP20): TIDAK tampilkan detail bank sama
    // sekali — gantinya alamat USDT + QR + jaringan + kontrak token +
    // peringatan jaringan. Jumlah USDT = total USD (1 USDT ≈ 1 USD).
    $isCrypto = kfx_is_crypto_payment($payment);
    $usdtTxt = null;
    if ($isCrypto) {
        if ($usdtAmount !== null) {
            $usdtTxt = number_format($usdtAmount, 2, '.', ',') . ' USDT';
        } elseif ($currency === 'USD') {
            $usdtTxt = number_format($total, 2, '.', ',') . ' USDT';
        }
    }
    // MENURUN / vertikal (permintaan user 10 Des 2026): satu info per
    // baris, tiap baris pendek — JANGAN ada baris panjang yang
    // menggabungkan kode + total + rekening sekaligus. Nomor rekening
    // ditaruh di barisnya sendiri yang bersih supaya mudah disalin di
    // teks biasa; bank + pemegang tetap sebaris dengan "Pay to:" supaya
    // susunannya rapih. Bila metode bayar tidak cocok dengan rekening
    // mana pun, info pesanan tetap vertikal lalu tiap rekening tampil
    // sebagai bank (pemegang) + nomor di baris sendiri, dipisah baris
    // kosong antar rekening.
    $orderBlock = "Order $code\n"
        . "Payment: $payment\n"
        . "Total due: $totalFmt\n";
    if ($isCrypto) {
        $crypto = kfx_crypto_usdt();
        $rekening = $orderBlock
            . ($usdtTxt !== null ? 'Amount to send: ' . $usdtTxt . ' (≈ ' . $totalFmt . ")\n" : '')
            . "Pay to: USDT (BEP20) — BNB Chain (BEP20)\n"
            . $crypto['address'] . "\n"
            . 'QR code: ' . $crypto['qr_url'] . "\n"
            . "Network: BNB Chain (BEP20)\n"
            . 'Token contract: ' . $crypto['contract'] . "\n"
            . "Only send USDT on the BNB Chain (BEP20) network. Sending another token or using another network may cause permanent loss of funds.\n";
    } elseif ($pm) {
        $rekening = $orderBlock . 'Pay to: ' . $pm['bank'] . ' (' . $pm['holder'] . ")\n" . $pm['account'] . "\n";
    } else {
        $fbAccounts = [];
        foreach (kfx_payments() as $a) {
            $fbAccounts[] = $a['bank'] . ' (' . $a['holder'] . ")\n" . $a['account'];
        }
        $rekening = $orderBlock . "Please pay by bank transfer to one of our accounts below:\n\n" . implode("\n\n", $fbAccounts) . "\n";
    }
    // Subjek menyesuaikan produk yang dibeli (permintaan user 9 Des 2026):
    // satu produk -> sebut nama dasarnya (bagian sebelum " — ", pemisah
    // varian yang sama dipakai frontend saat mengirim item); beberapa
    // produk / items kosong -> generik. Nama dasar diambil dari item,
    // tanpa require license-lib.php di sini (bootstrap dipakai semua
    // endpoint; license-lib di-require terpisah dengan `require` biasa di
    // endpoint admin, jadi require_once dari sini bisa bentrok redeclare).
    $distinctNames = [];
    foreach ($items as $it) {
        $base = trim(explode(' — ', (string) ($it['name'] ?? ''))[0]);
        if ($base !== '' && !in_array($base, $distinctNames, true)) {
            $distinctNames[] = $base;
        }
    }
    $singleProduct = count($distinctNames) === 1 ? $distinctNames[0] : null;
    $subject = $singleProduct !== null
        ? 'Your ' . $singleProduct . ' order has been received — Kretek FX ' . $code
        : 'Your order has been received — Kretek FX ' . $code;
    $howToPay = $isCrypto
        ? "How to pay:\n"
            . '1. Send exactly ' . ($usdtTxt ?? $totalFmt) . ' USDT (BEP20) to the address above.' . "\n"
            . "2. Please include order code $code in the memo / note if your wallet supports it.\n"
            . "3. Payment deadline: within 24 hours of placing the order.\n\n"
        : "How to pay:\n"
            . "1. Transfer exactly $totalFmt using the bank details above.\n"
            . "2. Please include order code $code in the transfer note / description.\n"
            . "3. Payment deadline: within 24 hours of placing the order.\n\n";
    $text = "Dear $name,\n\n"
        . ($singleProduct !== null
            ? "Thank you for ordering $singleProduct from Kretek FX. Your order has been received and is awaiting payment.\n\n"
            : "Thank you for your order with Kretek FX. Your order has been received and is awaiting payment.\n\n")
        . $rekening . "\n"
        . "Order summary:\n" . implode("\n", $lines) . "\n\n"
        . $howToPay
        . "Once your payment is confirmed, we will send your license to this email address. "
        . "If you have any questions, please contact us on WhatsApp at 0812-2063-0086 (https://wa.me/6281220630086).\n\n"
        . "Best regards,\nKretek FX Team\n" . ($config['site_url'] ?? 'https://kretekfx.com')
        . "\n\nIf you have already completed your payment, please ignore this email.";
    $htmlBody = mail_text_to_html($text);
    // Bank, nomor rekening, dan nama pemegang dibuat MENONJOL di versi
    // HTML (permintaan user 10 Des 2026): ketiganya dibungkus <strong>.
    // Dilakukan SETELAH escape (jadi tag tidak ikut di-escape), dengan
    // mencari nilai dalam bentuk escape-nya. Nomor rekening tetap satu
    // string utuh tanpa tag di dalamnya sehingga mudah di-select/copy.
    // Berlaku untuk rekening yang cocok maupun ketiga rekening di
    // fallback; nilai yang tidak muncul di email ini tidak berpengaruh.
    foreach (kfx_payments() as $a) {
        foreach (['bank', 'account', 'holder'] as $k) {
            $e = mail_escape((string) ($a[$k] ?? ''));
            if ($e !== '') {
                $htmlBody = str_replace($e, '<strong>' . $e . '</strong>', $htmlBody);
            }
        }
    }
    // Pesanan crypto: tebalkan alamat USDT, kontrak token, dan label
    // jaringan (tidak ada rekening bank di email ini).
    if ($isCrypto) {
        $crypto = kfx_crypto_usdt();
        foreach ([$crypto['address'], $crypto['contract'], 'USDT (BEP20)', 'BNB Chain (BEP20)'] as $v) {
            $e = mail_escape($v);
            if ($e !== '') {
                $htmlBody = str_replace($e, '<strong>' . $e . '</strong>', $htmlBody);
            }
        }
    }
    $html = mail_wrap_html($singleProduct !== null ? 'Your ' . $singleProduct . ' order has been received — ' . $code : 'Order Received — ' . $code, $htmlBody);
    return send_mail($email, $subject, $text, $html);
}
