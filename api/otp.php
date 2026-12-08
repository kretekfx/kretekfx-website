<?php
/**
 * Kretek FX — logika OTP bersama (dipakai register / send-otp / verify-otp).
 * Kode 6 digit, berlaku 10 menit, maks 5x salah, kirim ulang min 60 detik,
 * maks 5 kode per email per jam. Kode disimpan sebagai hash, bukan plaintext.
 */
declare(strict_types=1);

function otp_issue(string $email, string $purpose): array
{
    global $pdo, $config;
    $email = clean_email($email);
    $ttl = (int) ($config['otp_ttl_seconds'] ?? 600);
    $resend = (int) ($config['otp_resend_seconds'] ?? 60);
    $maxHour = (int) ($config['otp_max_per_hour'] ?? 5);

    // Jeda kirim ulang.
    $st = $pdo->prepare("SELECT created_at FROM otps WHERE email = ? AND purpose = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$email, $purpose]);
    $last = $st->fetch();
    if ($last && (time() - strtotime($last['created_at'])) < $resend) {
        $wait = $resend - (time() - strtotime($last['created_at']));
        return ['ok' => false, 'error' => 'too_soon', 'wait_seconds' => $wait,
            'message' => "Tunggu {$wait} detik lagi sebelum minta kode baru."];
    }
    // Batas per jam.
    $st = $pdo->prepare("SELECT COUNT(*) c FROM otps WHERE email = ? AND purpose = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    $st->execute([$email, $purpose]);
    if ((int) $st->fetch()['c'] >= $maxHour) {
        return ['ok' => false, 'error' => 'too_many',
            'message' => 'Terlalu banyak permintaan kode. Coba lagi 1 jam lagi.'];
    }

    $code = (string) random_int(100000, 999999);
    $st = $pdo->prepare('INSERT INTO otps (email, code_hash, purpose, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))');
    $st->execute([$email, password_hash($code, PASSWORD_DEFAULT), $purpose, $ttl]);

    if (!send_otp_mail($email, $code, $purpose)) {
        return ['ok' => false, 'error' => 'mail_failed',
            'message' => 'Kode gagal dikirim ke email. Coba lagi sebentar lagi atau hubungi admin.'];
    }
    return ['ok' => true, 'expires_in' => $ttl];
}

function otp_check(string $email, string $code, string $purpose): array
{
    global $pdo, $config;
    $email = clean_email($email);
    $code = preg_replace('/\D+/', '', $code ?? '');
    $maxAttempts = (int) ($config['otp_max_attempts'] ?? 5);

    $st = $pdo->prepare("SELECT * FROM otps WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1");
    $st->execute([$email, $purpose]);
    $row = $st->fetch();
    if (!$row) {
        return ['ok' => false, 'error' => 'no_code', 'message' => 'Tidak ada kode aktif. Minta kode baru dulu.'];
    }
    if (strtotime($row['expires_at']) < time()) {
        return ['ok' => false, 'error' => 'expired', 'message' => 'Kode sudah kedaluwarsa. Minta kode baru.'];
    }
    if ((int) $row['attempts'] >= $maxAttempts) {
        return ['ok' => false, 'error' => 'too_many_attempts', 'message' => 'Terlalu banyak percobaan salah. Minta kode baru.'];
    }
    if (!password_verify($code, $row['code_hash'])) {
        $st = $pdo->prepare('UPDATE otps SET attempts = attempts + 1 WHERE id = ?');
        $st->execute([(int) $row['id']]);
        $left = $maxAttempts - ((int) $row['attempts'] + 1);
        return ['ok' => false, 'error' => 'wrong_code', 'attempts_left' => max(0, $left),
            'message' => 'Kode salah.' . ($left > 0 ? " Sisa percobaan: {$left}." : ' Minta kode baru.')];
    }
    $st = $pdo->prepare('UPDATE otps SET used_at = NOW() WHERE id = ?');
    $st->execute([(int) $row['id']]);
    return ['ok' => true];
}
