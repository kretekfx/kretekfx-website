<?php
/**
 * Kretek FX — diagnostik pengiriman email (khusus admin).
 * POST {to} -> kirim SATU email tes kecil dan laporkan TIAP LANGKAH
 * pengiriman, supaya ketahuan di mana tepatnya email gagal.
 *
 * Latar: server selalu bilang "terkirim" (mail() mengembalikan true dan
 * banner admin hijau) tapi tidak ada email yang sampai di Gmail. Dugaan
 * kuat: SMTP gagal (connect/login) lalu diam-diam fallback ke mail() yang
 * juga tidak terkirim. Endpoint ini membongkar tiap langkah SMTP — connect,
 * EHLO/STARTTLS, AUTH, MAIL FROM, RCPT TO, DATA — plus hasil fallback
 * mail(), supaya terlihat langkah mana yang gagal dan dengan kode apa.
 *
 * KEAMANAN:
 *  - Hanya token admin (api/admin-auth.php) yang bisa memanggil.
 *  - Respons TIDAK PERNAH menampilkan nilai config apa pun (host, user,
 *    password, token): hanya boolean smtp_configured + kode respons SMTP.
 *  - Password hanya dipakai untuk AUTH LOGIN, tidak pernah ditulis ke
 *    respons, log, atau pesan error.
 *  - Email hanya dikirim ke alamat {to} yang diberikan pemanggil.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require_method('POST');
admin_require_token();

$data = body();
$to = clean_email((string) ($data['to'] ?? ''));
if (!valid_email($to)) {
    json(['ok' => false, 'error' => 'input',
        'message' => 'Alamat email tujuan tidak valid.'], 422);
}

$subject = 'Tes Diagnostik Kretek FX';
$bodyText = "Ini email tes diagnostik dari Kretek FX.\n\n"
    . 'Dikirim ' . date('Y-m-d H:i:s') . " (waktu server) untuk memeriksa jalur pengiriman email toko.\n"
    . "Abaikan email ini.\n\nKretek FX";

$smtpConfigured = !empty($config['smtp_host']) && !empty($config['smtp_user']);
$steps = [
    'connect' => step_skipped(),
    'ehlo' => step_skipped(),
    'starttls' => step_skipped(),
    'auth' => step_skipped(),
    'mail_from' => step_skipped(),
    'rcpt_to' => step_skipped(),
    'data' => step_skipped(),
];
$transportUsed = null;
$mailFallback = ['attempted' => false, 'sent' => null];

if ($smtpConfigured) {
    $diag = smtp_diag($config, $to, $subject, $bodyText);
    $steps = $diag['steps'];
    if ($diag['sent']) {
        // Email tes TERKIRIM lewat SMTP (DATA dijawab 250).
        $transportUsed = 'smtp';
        json([
            'ok' => true,
            'smtp_configured' => true,
            'steps' => $steps,
            'transport_used' => $transportUsed,
            'mail_fallback' => $mailFallback,
            'message' => 'Email tes berhasil dikirim lewat SMTP.',
        ]);
    }
    // SMTP gagal di salah satu langkah -> fallback ke mail(), persis
    // seperti jalur produksi, supaya terlihat apakah mail() "berhasil".
    $mailFallback['attempted'] = true;
    $mailFallback['sent'] = mail_diag_send($config, $to, $subject, $bodyText);
    if ($mailFallback['sent']) {
        $transportUsed = 'mail';
    }
    json([
        'ok' => false,
        'smtp_configured' => true,
        'steps' => $steps,
        'transport_used' => $transportUsed,
        'mail_fallback' => $mailFallback,
        'message' => 'SMTP gagal di salah satu langkah (lihat steps), lalu fallback ke mail().'
            . ' mail() mengembalikan ' . ($mailFallback['sent'] ? 'true' : 'false')
            . ' — tapi mail() true TIDAK menjamin email sampai ke Gmail.',
    ]);
}

// SMTP tidak dikonfigurasi -> langsung mail(), seperti jalur produksi.
$mailFallback['attempted'] = true;
$mailFallback['sent'] = mail_diag_send($config, $to, $subject, $bodyText);
if ($mailFallback['sent']) {
    $transportUsed = 'mail';
}
json([
    'ok' => (bool) $mailFallback['sent'],
    'smtp_configured' => false,
    'steps' => $steps,
    'transport_used' => $transportUsed,
    'mail_fallback' => $mailFallback,
    'message' => $mailFallback['sent']
        ? 'SMTP belum dikonfigurasi; email tes dikirim lewat mail() (true = diterima server lokal, belum tentu sampai).'
        : 'SMTP belum dikonfigurasi dan mail() gagal.',
]);

/** Langkah yang tidak dicoba (mis. SMTP tidak terkonfigurasi). */
function step_skipped(): array
{
    return ['ok' => false, 'code' => null, 'error' => 'tidak dicoba'];
}

/** Langkah berhasil: kode respons SMTP (mis. 250) tanpa isi mentah. */
function step_ok(int $code): array
{
    return ['ok' => true, 'code' => $code, 'error' => null];
}

/** Langkah gagal: kode respons (bila ada) + pesan singkat, tanpa nilai sensitif. */
function step_fail(?int $code, string $error): array
{
    return ['ok' => false, 'code' => $code, 'error' => mb_substr($error, 0, 120)];
}

/**
 * Kirim lewat mail() PHP langsung (jalur fallback produksi).
 * Dipakai HANYA sebagai fallback di sini — bukan send_mail(), supaya
 * tidak mengulang percobaan SMTP di dalam.
 */
function mail_diag_send(array $config, string $to, string $subject, string $bodyText): bool
{
    $headers = 'From: ' . ($config['mail_from_name'] ?? 'Kretek FX') . ' <' . $config['mail_from'] . ">\r\n"
        . 'Reply-To: ' . $config['mail_from'] . "\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n";
    return (bool) @mail($to, $subject, $bodyText, $headers);
}

/**
 * Diagnosis SMTP langkah demi langkah (meniru pola api/smtp.php).
 * Mengirim email tes BENARAN pada langkah DATA bila semua langkah
 * sebelumnya lolos. Mengembalikan ['steps' => [...], 'sent' => bool].
 * Password hanya dipakai untuk AUTH LOGIN dan tidak pernah masuk ke
 * respons/log — pesan error auth hanya berisi kode server.
 */
function smtp_diag(array $config, string $to, string $subject, string $bodyText): array
{
    $steps = [
        'connect' => step_skipped(),
        'ehlo' => step_skipped(),
        'starttls' => step_skipped(),
        'auth' => step_skipped(),
        'mail_from' => step_skipped(),
        'rcpt_to' => step_skipped(),
        'data' => step_skipped(),
    ];
    $sent = false;

    $host = (string) $config['smtp_host'];
    $port = (int) ($config['smtp_port'] ?? 587);
    $secure = (string) ($config['smtp_secure'] ?? 'tls');
    $from = (string) $config['mail_from'];
    $fromName = (string) ($config['mail_from_name'] ?? 'Kretek FX');

    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$fp) {
        // $errstr bisa mengandung hostname — jangan bocorkan nilai config.
        $steps['connect'] = step_fail(null, 'Tidak bisa terhubung ke server SMTP (errno ' . (int) $errno . ').');
        return ['steps' => $steps, 'sent' => false];
    }
    $steps['connect'] = step_ok(220);

    // Baca satu respons SMTP (dukung multi-baris: baca sampai baris
    // dengan spasi di posisi ke-4). Kembalikan [kode, baris_pertama].
    $read = function () use ($fp): array {
        $first = '';
        $code = null;
        while (($line = fgets($fp, 512)) !== false) {
            if ($first === '') {
                $first = rtrim($line, "\r\n");
                $code = (int) substr($first, 0, 3);
            }
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return [$code, $first];
    };
    // Kirim perintah, kembalikan true bila kode sesuai harapan.
    $cmd = function (string $c, int $expect) use ($fp, $read): array {
        fwrite($fp, $c . "\r\n");
        [$code, $line] = $read();
        return [$code === $expect, $code, $line];
    };

    try {
        $read(); // banner 220
        [$okEhlo, $codeEhlo] = $cmd('EHLO ' . $host, 250);
        if (!$okEhlo) {
            $steps['ehlo'] = step_fail($codeEhlo, 'EHLO ditolak server SMTP.');
                        return ['steps' => $steps, 'sent' => false];
        }
        $steps['ehlo'] = step_ok($codeEhlo);

        if ($secure === 'tls') {
            [$okTls, $codeTls] = $cmd('STARTTLS', 220);
            if (!$okTls) {
                $steps['starttls'] = step_fail($codeTls, 'STARTTLS ditolak server SMTP.');
                                return ['steps' => $steps, 'sent' => false];
            }
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                $steps['starttls'] = step_fail(null, 'Gagal mengaktifkan TLS.');
                                return ['steps' => $steps, 'sent' => false];
            }
            $steps['starttls'] = step_ok($codeTls);
            [$okEhlo2, $codeEhlo2] = $cmd('EHLO ' . $host, 250);
            if (!$okEhlo2) {
                $steps['ehlo'] = step_fail($codeEhlo2, 'EHLO setelah STARTTLS ditolak.');
                                return ['steps' => $steps, 'sent' => false];
            }
            $steps['ehlo'] = step_ok($codeEhlo2);
        } else {
            $steps['starttls'] = ['ok' => true, 'code' => null, 'error' => 'tidak dipakai (ssl langsung)'];
        }

        // AUTH LOGIN — kredensial dikirim base64 ke server SAJA, tidak
        // pernah masuk respons/log. Yang dilaporkan hanya kode server.
        [$okAuth, $codeAuth] = $cmd('AUTH LOGIN', 334);
        if (!$okAuth) {
            $steps['auth'] = step_fail($codeAuth, 'AUTH LOGIN ditolak server SMTP.');
                        return ['steps' => $steps, 'sent' => false];
        }
        [$okUser, $codeUser] = $cmd(base64_encode((string) $config['smtp_user']), 334);
        if (!$okUser) {
            $steps['auth'] = step_fail($codeUser, 'Username SMTP ditolak (cek smtp_user).');
                        return ['steps' => $steps, 'sent' => false];
        }
        [$okPass, $codePass] = $cmd(base64_encode((string) $config['smtp_pass']), 235);
        if (!$okPass) {
            $steps['auth'] = step_fail($codePass, 'Password SMTP ditolak (cek smtp_pass / password mailbox).');
                        return ['steps' => $steps, 'sent' => false];
        }
        $steps['auth'] = step_ok($codePass);

        [$okFrom, $codeFrom] = $cmd('MAIL FROM:<' . $from . '>', 250);
        if (!$okFrom) {
            $steps['mail_from'] = step_fail($codeFrom, 'MAIL FROM ditolak server SMTP.');
                        return ['steps' => $steps, 'sent' => false];
        }
        $steps['mail_from'] = step_ok($codeFrom);

        [$okRcpt, $codeRcpt] = $cmd('RCPT TO:<' . $to . '>', 250);
        if (!$okRcpt) {
            $steps['rcpt_to'] = step_fail($codeRcpt, 'RCPT TO ditolak — alamat tujuan ditolak server SMTP.');
                        return ['steps' => $steps, 'sent' => false];
        }
        $steps['rcpt_to'] = step_ok($codeRcpt);

        [$okData, $codeData] = $cmd('DATA', 354);
        if (!$okData) {
            $steps['data'] = step_fail($codeData, 'DATA ditolak server SMTP.');
                        return ['steps' => $steps, 'sent' => false];
        }
        $headers = "From: {$fromName} <{$from}>\r\n"
            . "Reply-To: {$from}\r\n"
            . "Subject: {$subject}\r\n"
            . "Content-Type: text/plain; charset=utf-8\r\n"
            . "MIME-Version: 1.0\r\n";
        $dataBody = (string) preg_replace('/(^|\r\n)\./', '$1..', $bodyText);
        fwrite($fp, $headers . "\r\n" . $dataBody . "\r\n.\r\n");
        [$codeEnd, $lineEnd] = $read();
        if ($codeEnd === 250) {
            $steps['data'] = step_ok($codeEnd);
            $sent = true;
        } else {
            $steps['data'] = step_fail($codeEnd, 'Server SMTP menolak isi pesan.');
        }
        $cmd('QUIT', 221);
    } catch (Throwable $e) {
        // Jangan bocorkan isi exception (bisa mengandung host/kredensial).
        error_log('KretekFX mail-diag error: ' . get_class($e));
    } finally {
        fclose($fp);
    }
    return ['steps' => $steps, 'sent' => $sent];
}
