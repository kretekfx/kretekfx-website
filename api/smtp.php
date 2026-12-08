<?php
/**
 * Kretek FX — pengirim SMTP minimal (fallback bila mail() gagal).
 * Dipakai hanya dari bootstrap.php. Tanpa dependensi luar.
 * Mendukung STARTTLS (port 587) dan SSL langsung (port 465), AUTH LOGIN.
 */
declare(strict_types=1);

function smtp_send(array $config, string $to, string $subject, string $body, ?string $headers = null): bool
{
    $host = $config['smtp_host'];
    $port = (int) ($config['smtp_port'] ?? 587);
    $secure = $config['smtp_secure'] ?? 'tls';
    $from = $config['mail_from'];
    $fromName = $config['mail_from_name'] ?? 'Kretek FX';

    // $body adalah isi pesan lengkap (teks polos, atau multipart bila
    // pemanggil mengirim $headers multipart). Tanpa $headers, anggap
    // $body teks polos seperti pemakaian lama.
    if ($headers === null) {
        $headers = "Content-Type: text/plain; charset=utf-8\r\n"
            . "MIME-Version: 1.0\r\n";
    }

    $remote = ($secure === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$fp) {
        error_log('KretekFX SMTP connect failed: ' . $errstr);
        return false;
    }
    $read = function () use ($fp) {
        $out = '';
        while (($line = fgets($fp, 512)) !== false) {
            $out .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $out;
    };
    $cmd = function (string $c, int $expect = 250) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        $res = $read();
        return str_starts_with((string) $res, (string) $expect) || str_starts_with((string) $res, '220') || str_starts_with((string) $res, '235');
    };

    try {
        $read(); // banner 220
        $cmd('EHLO ' . $host);
        if ($secure === 'tls') {
            if (!$cmd('STARTTLS', 220)) {
                return false;
            }
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return false;
            }
            $cmd('EHLO ' . $host);
        }
        if (!$cmd('AUTH LOGIN', 334)) {
            return false;
        }
        if (!$cmd(base64_encode($config['smtp_user']), 334)) {
            return false;
        }
        if (!$cmd(base64_encode($config['smtp_pass']), 235)) {
            return false;
        }
        if (!$cmd('MAIL FROM:<' . $from . '>')) {
            return false;
        }
        if (!$cmd('RCPT TO:<' . $to . '>')) {
            return false;
        }
        if (!$cmd('DATA', 354)) {
            return false;
        }
        $headers = "From: {$fromName} <{$from}>\r\n"
            . "Reply-To: {$from}\r\n"
            . "Subject: {$subject}\r\n"
            . $headers;
        // Dot-stuffing (RFC 5321): baris yang diawali titik harus digandakan,
        // supaya baris "." tunggal tetap dikenali sebagai akhir DATA.
        $data = (string) preg_replace('/(^|\r\n)\./', '$1..', $body);
        fwrite($fp, $headers . "\r\n" . $data . "\r\n.\r\n");
        $res = $read();
        $ok = str_starts_with((string) $res, '250');
        $cmd('QUIT', 221);
        return $ok;
    } catch (Throwable $e) {
        error_log('KretekFX SMTP error: ' . $e->getMessage());
        return false;
    } finally {
        fclose($fp);
    }
}
