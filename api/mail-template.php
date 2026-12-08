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
 */
function mail_wrap_html(string $heading, string $innerHtml): string
{
    $h = mail_escape($heading);
    return '<!DOCTYPE html>'
        . '<html lang="id"><head><meta charset="utf-8">'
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
        . '<br>Email ini dikirim otomatis, mohon tidak dibalas bila hanya berisi kode.'
        . '</div></td></tr>'
        . '</table></td></tr></table></body></html>';
}

/** HTML untuk email OTP. $code dibersihkan jadi digit saja. */
function mail_otp_html(string $code, string $purpose): string
{
    $code = preg_replace('/\D+/', '', $code) ?? '';
    $heading = $purpose === 'login' ? 'Kode Login Kretek FX' : 'Kode Verifikasi Kretek FX';
    $inner = '<p style="margin:0 0 14px 0;">Halo,</p>'
        . '<p style="margin:0 0 18px 0;">Kode OTP Kretek FX kamu:</p>'
        . '<div style="text-align:center;margin:0 0 20px 0;">'
        . '<span style="display:inline-block;background-color:#06070c;border:2px solid #d4af37;border-radius:10px;'
        . 'color:#d4af37;font-size:38px;font-weight:bold;letter-spacing:10px;padding:14px 22px 14px 32px;">'
        . mail_escape($code) . '</span></div>'
        . '<p style="margin:0 0 14px 0;">Kode ini berlaku <b>10 menit</b> dan hanya bisa dipakai sekali. '
        . 'Jangan berikan kode ini ke siapa pun, termasuk yang mengaku admin Kretek FX.</p>'
        . '<p style="margin:0;">Kalau kamu tidak meminta kode ini, abaikan email ini.</p>';
    return mail_wrap_html($heading, $inner);
}

/**
 * Bangun pesan multipart/alternative (teks polos + HTML) atau teks polos saja.
 * Mengembalikan ['headers' => ..., 'body' => ...] siap kirim ke mail()/SMTP.
 * $text dan $html harus memakai \r\n sebagai pemisah baris.
 */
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
