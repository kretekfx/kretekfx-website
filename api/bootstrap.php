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
        ? 'Kode login Kretek FX: ' . $code
        : 'Kode verifikasi Kretek FX: ' . $code;
    $text = "Halo,\n\nKode OTP Kretek FX kamu: $code\n\n"
        . "Kode ini berlaku 10 menit dan hanya bisa dipakai sekali. "
        . "Jangan berikan kode ini ke siapa pun, termasuk yang mengaku admin Kretek FX.\n\n"
        . "Kalau kamu tidak meminta kode ini, abaikan email ini.\n\n"
        . "Kretek FX — " . ($config['site_url'] ?? 'https://kretekfx.com');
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
    $html = mail_wrap_html('Pesanan Baru — ' . $code, mail_text_to_html($text));
    return send_mail($to, $subject, $text, $html);
}

/** Email konfirmasi ke PEMBELI, langsung setelah pesanan dibuat.
 * Isinya: kode pesanan, item + total, rekening tujuan sesuai metode bayar
 * yang dipilih (atau ketiga rekening bila tidak cocok), langkah transfer,
 * dan info bahwa lisensi dikirim setelah pembayaran terkonfirmasi.
 * Gagal kirim TIDAK boleh menggagalkan pesanan — caller wajib membungkus
 * dengan try/catch dan mengabaikan hasil false. */
function notify_buyer_order_received(string $code, string $name, string $email, array $items, int $total, string $currency, string $payment): bool
{
    global $config;
    if (!valid_email($email)) {
        return false;
    }
    $lines = [];
    foreach ($items as $it) {
        $lines[] = '- ' . ($it['name'] ?? 'Produk') . ' ×' . (int) ($it['qty'] ?? 1)
            . ' — ' . number_format((int) ($it['price'] ?? 0), 0, ',', '.') . ' ' . $currency;
    }
    $pm = kfx_payment_for($payment);
    $rekening = $pm
        ? "Transfer ke rekening berikut:\n" . kfx_payments_text($pm) . "\n"
        : "Transfer ke salah satu rekening toko berikut:\n" . kfx_payments_text() . "\n";
    $totalFmt = number_format($total, 0, ',', '.') . ' ' . $currency;
    $subject = 'Pesanan kamu diterima — Kretek FX ' . $code;
    $text = "Halo $name,\n\n"
        . "Terima kasih, pesanan kamu sudah kami terima.\n\n"
        . "Kode pesanan: $code\n"
        . "Pembayaran: $payment\n"
        . "Total yang harus ditransfer: $totalFmt\n\n"
        . "Item:\n" . implode("\n", $lines) . "\n\n"
        . $rekening . "\n"
        . "Cara bayar:\n"
        . "1. Transfer tepat $totalFmt ke rekening di atas.\n"
        . "2. Tulis kode pesanan $code di berita/keterangan transfer.\n"
        . "3. Batas waktu pembayaran: 1x24 jam sejak pesanan dibuat.\n\n"
        . "Kami cek pembayaran kamu dan akan mengirim lisensi ke email ini "
        . "setelah pembayaran terkonfirmasi. Ada pertanyaan? "
        . "Chat admin WhatsApp 0812-2063-0086 (https://wa.me/6281220630086).\n\n"
        . "Kretek FX — " . ($config['site_url'] ?? 'https://kretekfx.com');
    $html = mail_wrap_html('Pesanan Diterima — ' . $code, mail_text_to_html($text));
    return send_mail($email, $subject, $text, $html);
}
