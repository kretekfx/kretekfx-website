<?php
/**
 * Kretek FX — template email bermerek + pembangun pesan multipart.
 *
 * File ini hanya berisi fungsi murni (tidak ada side effect, tidak butuh
 * database/config), jadi aman di-require dari mana saja.
 *
 * Branding: dark navy (#06070c / #10131d) + emas (#d4af37), wordmark teks
 * "KRETEK FX" (tanpa gambar eksternal — banyak klien email memblokir
 * gambar hotlink, jadi logo sengaja hanya teks).
 */
declare(strict_types=1);

function mail_escape(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Ubah teks polos menjadi HTML aman: paragraf per baris kosong, <br> per baris. */
function mail_text_to_html(string $text): string
{
    $text = str_replace("\r\n", "\n", $text);
    $paras = preg_split("/\n\s*\n/", trim($text)) ?: [];
    $out = [];
    foreach ($paras as $p) {
        $p = trim($p);
        if ($p === '') {
            continue;
        }
        $out[] = '<p style="margin:0 0 14px 0;">' . nl2br(mail_escape($p)) . '</p>';
    }
    return implode("\n", $out);
}

/**
 * Kerangka HTML bermerek Kretek FX.
 * $heading: judul besar di dalam kartu. $innerHtml: isi (HTML aman).
 * $footerNote: catatan kaki; default Inggris. Email ke owner yang harus
 * tetap Indonesia mengisi string Indonesianya sendiri.
 */
function mail_wrap_html(string $heading, string $innerHtml, ?string $footerNote = null): string
{
    $h = mail_escape($heading);
    $footer = $footerNote ?? 'This is an automated message. If this email only contains a code, please do not reply to it.';
    return '<!DOCTYPE html>'
        . '<html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . $h . '</title></head>'
        . '<body style="margin:0;padding:0;background-color:#06070c;font-family:Arial,Helvetica,sans-serif;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#06070c;">'
        . '<tr><td align="center" style="padding:28px 12px;">'
        . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background-color:#10131d;border:1px solid #2a2f42;border-radius:12px;">'
        // Header: wordmark.
        . '<tr><td align="center" style="padding:26px 24px 6px 24px;">'
        . '<div style="color:#d4af37;font-size:24px;font-weight:bold;letter-spacing:4px;">KRETEK FX</div>'
        . '<div style="color:#8a90a3;font-size:11px;letter-spacing:3px;margin-top:4px;">FOREX &amp; COPY TRADE</div>'
        . '</td></tr>'
        // Gold divider.
        . '<tr><td style="padding:12px 24px 0 24px;"><div style="height:2px;background-color:#d4af37;border-radius:2px;"></div></td></tr>'
        // Heading + isi.
        . '<tr><td style="padding:20px 28px 8px 28px;">'
        . '<h1 style="margin:0 0 16px 0;color:#d4af37;font-size:20px;line-height:1.4;">' . $h . '</h1>'
        . '<div style="color:#e8eaf0;font-size:15px;line-height:1.6;">' . $innerHtml . '</div>'
        . '</td></tr>'
        // Footer.
        . '<tr><td style="padding:8px 28px 26px 28px;">'
        . '<div style="border-top:1px solid #2a2f42;padding-top:16px;color:#8a90a3;font-size:12px;line-height:1.6;">'
        . 'Kretek FX &mdash; <a href="https://kretekfx.com" style="color:#d4af37;text-decoration:none;">https://kretekfx.com</a>'
        . '<br>' . mail_escape($footer)
        . '</div></td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** HTML untuk email OTP. $code dibersihkan jadi digit saja. */
function mail_otp_html(string $code, string $purpose): string
{
    $code = preg_replace('/\D+/', '', $code) ?? '';
    $heading = $purpose === 'login' ? 'Kretek FX Login Code' : 'Kretek FX Verification Code';
    $codeLabel = $purpose === 'login' ? 'Your Kretek FX login code:' : 'Your Kretek FX verification code:';
    $inner = '<p style="margin:0 0 14px 0;">Hello,</p>'
        . '<p style="margin:0 0 18px 0;">' . $codeLabel . '</p>'
        . '<div style="text-align:center;margin:0 0 20px 0;">'
        . '<span style="display:inline-block;background-color:#06070c;border:2px solid #d4af37;border-radius:10px;'
        . 'color:#d4af37;font-size:38px;font-weight:bold;letter-spacing:10px;padding:14px 22px 14px 32px;">'
        . mail_escape($code) . '</span></div>'
        . '<p style="margin:0 0 14px 0;">This code is valid for <b>10 minutes</b> and can be used only once. '
        . 'For your security, please do not share this code with anyone, including anyone claiming to be a Kretek FX admin.</p>'
        . '<p style="margin:0 0 14px 0;">If you did not request this code, you can safely ignore this email.</p>'
        . '<p style="margin:0;">Best regards,<br>Kretek FX Team</p>';
    return mail_wrap_html($heading, $inner);
}

/**
 * Bangun pesan multipart/mixed: isi (teks polos + HTML, seperti
 * mail_multipart) + lampiran file. Dipakai untuk mengirim file ke pembeli.
 * $attachments: daftar ['path' => ..., 'name' => ... (nama tampil),
 * 'mime' => ...]. Nama file dibersihkan dari CR/LF/quote supaya tidak bisa
 * merusak header. File yang tidak bisa dibaca dilewati diam-diam.
 * Tanpa lampiran, hasilnya sama persis dengan mail_multipart().
 */
function mail_multipart_with_attachments(string $text, ?string $html, array $attachments): array
{
    $alt = mail_multipart($text, $html);
    $attachments = array_values(array_filter($attachments, function ($a) {
        return is_array($a) && !empty($a['path']) && is_file($a['path']) && is_readable($a['path']);
    }));
    if (!$attachments) {
        return $alt;
    }
    $mixed = 'kfxm_' . bin2hex(random_bytes(12));
    $isAlt = str_contains($alt['headers'], 'multipart/alternative');
    if ($isAlt) {
        preg_match('/boundary="([^"]+)"/', $alt['headers'], $m);
        $altBoundary = $m[1] ?? '';
        $innerHead = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . "\"\r\n";
        $innerBody = $alt['body'];
    } else {
        $innerHead = "Content-Type: text/plain; charset=utf-8\r\n\r\n";
        $innerBody = $alt['body'] . "\r\n";
    }
    $body = '--' . $mixed . "\r\n" . $innerHead . "\r\n" . $innerBody . "\r\n";
    foreach ($attachments as $a) {
        $data = file_get_contents($a['path']);
        if ($data === false) {
            continue;
        }
        $name = preg_replace('/[\r\n"\\\\]/', '_', (string) ($a['name'] ?? basename($a['path'])));
        $mime = (string) ($a['mime'] ?? 'application/octet-stream');
        if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*/[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*$#', $mime)) {
            $mime = 'application/octet-stream';
        }
        $body .= '--' . $mixed . "\r\n"
            . 'Content-Type: ' . $mime . '; name="' . $name . "\"\r\n"
            . "Content-Transfer-Encoding: base64\r\n"
            . 'Content-Disposition: attachment; filename="' . $name . "\"\r\n"
            . "\r\n"
            . chunk_split(base64_encode($data), 76, "\r\n")
            . "\r\n";
    }
    $body .= '--' . $mixed . "--\r\n";
    return [
        'headers' => "MIME-Version: 1.0\r\n"
            . 'Content-Type: multipart/mixed; boundary="' . $mixed . "\"\r\n",
        'body' => $body,
    ];
}
function mail_multipart(string $text, ?string $html): array
{
    if ($html === null || trim($html) === '') {
        return [
            'headers' => "Content-Type: text/plain; charset=utf-8\r\n",
            'body' => $text,
        ];
    }
    $boundary = 'kfx_' . bin2hex(random_bytes(12));
    $body = '--' . $boundary . "\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n"
        . "\r\n"
        . $text . "\r\n"
        . '--' . $boundary . "\r\n"
        . "Content-Type: text/html; charset=utf-8\r\n"
        . "Content-Transfer-Encoding: 8bit\r\n"
        . "\r\n"
        . $html . "\r\n"
        . '--' . $boundary . "--\r\n";
    return [
        'headers' => "MIME-Version: 1.0\r\n"
            . 'Content-Type: multipart/alternative; boundary="' . $boundary . "\"\r\n",
        'body' => $body,
    ];
}
