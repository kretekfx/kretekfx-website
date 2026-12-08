<?php
/**
 * Kretek FX — notifikasi Telegram instan ke owner bila ada pesanan baru.
 *
 * Dipakai dari create-order.php, berdampingan dengan notifikasi email
 * owner. Token bot + chat id owner dibaca dari config.php server
 * ('telegram_bot_token' / 'telegram_chat_id', lihat SETUP_AUTH.md
 * Langkah 7). Bila salah satunya kosong -> diam-diam tidak mengirim.
 * Kegagalan Telegram TIDAK PERNAH menggagalkan pesanan: fungsi ini
 * menangkap semua error sendiri dan hanya mengembalikan bool.
 * Tidak ada token/credential di file ini — hanya placeholder kosong
 * di config.php.example.
 */
declare(strict_types=1);

/**
 * @param array  $items    item pesanan (name/qty/price)
 * @param string $apiBase  opsional, untuk tes lokal: ganti base URL API
 *                         Telegram (mis. http://127.0.0.1:PORT). Default:
 *                         https://api.telegram.org
 */
function notify_telegram_new_order(
    string $code,
    string $name,
    array $items,
    int $total,
    string $currency,
    string $payment,
    array $config,
    ?string $apiBase = null
): bool {
    $token = trim((string) ($config['telegram_bot_token'] ?? ''));
    $chatId = trim((string) ($config['telegram_chat_id'] ?? ''));
    if ($token === '' || $chatId === '') {
        return false; // Telegram belum dikonfigurasi -> lewati diam-diam.
    }

    $lines = [];
    foreach ($items as $it) {
        $lines[] = '- ' . ($it['name'] ?? 'Produk') . ' x' . (int) ($it['qty'] ?? 1);
    }
    $time = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))
        ->format('d M Y H:i') . ' WIB';
    $text = "🛒 Pesanan baru Kretek FX: $code\n"
        . "Pembeli: $name\n"
        . "Item:\n" . implode("\n", $lines) . "\n"
        . 'Total: ' . number_format($total, 0, ',', '.') . " $currency\n"
        . "Pembayaran: $payment\n"
        . "Waktu: $time\n"
        . "Tandai Lunas: https://kretekfx.com/admin-orders.html";

    $base = rtrim($apiBase ?? 'https://api.telegram.org', '/');
    $url = $base . '/bot' . $token . '/sendMessage';
    $payload = json_encode([
        'chat_id' => $chatId,
        'text' => $text,
        'reply_markup' => [
            'inline_keyboard' => [[
                ['text' => '🔑 Buka Halaman Admin', 'url' => 'https://kretekfx.com/admin-orders.html'],
            ]],
        ],
    ], JSON_UNESCAPED_UNICODE);

    try {
        // Utamakan cURL (timeout ketat 5 detik); fallback file_get_contents.
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            $res = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($res === false || $http < 200 || $http >= 300) {
                error_log('KretekFX Telegram failed for ' . $code . ': HTTP ' . $http . ' ' . $err);
                return false;
            }
            return true;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        $http = 0;
        if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
            $http = (int) $m[1];
        }
        if ($res === false || $http < 200 || $http >= 300) {
            error_log('KretekFX Telegram failed for ' . $code . ': HTTP ' . $http);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        error_log('KretekFX Telegram failed for ' . $code . ': ' . $e->getMessage());
        return false;
    }
}
