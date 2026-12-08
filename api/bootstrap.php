<?php
/**
 * Kretek FX — bootstrap API auth pelanggan.
 * Dipakai semua endpoint di api/*.php. Tidak menampilkan output sendiri.
 */
declare(strict_types=1);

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
    ];
}

/** Kirim kode OTP ke email. Jalur utama mail(), fallback SMTP bila dikonfigurasi. */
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
    $headers = 'From: ' . ($config['mail_from_name'] ?? 'Kretek FX') . ' <' . $config['mail_from'] . ">\r\n"
        . "Reply-To: " . $config['mail_from'] . "\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n";

    $sent = @mail($email, $subject, $text, $headers);
    if ($sent) {
        return true;
    }
    // Fallback: SMTP, hanya bila diisi di config.php (lihat SETUP_AUTH.md).
    if (!empty($config['smtp_host']) && !empty($config['smtp_user'])) {
        require_once __DIR__ . '/smtp.php';
        return smtp_send($config, $email, $subject, $text);
    }
    return false;
}
