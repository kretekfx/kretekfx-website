<?php
/**
 * Kretek FX — penjaga endpoint admin (pesanan & lisensi).
 * Token admin disimpan di config.php ('admin_token', string acak panjang).
 * Dikirim lewat header X-Admin-Token atau field POST admin_token.
 * Token TIDAK BOLEH ada di URL atau di source JS — halaman admin
 * menyimpannya hanya di sessionStorage browser owner.
 */
declare(strict_types=1);

function admin_require_token(): void
{
    global $config;
    $expected = (string) ($config['admin_token'] ?? '');
    if ($expected === '') {
        json(['ok' => false, 'error' => 'admin_not_configured',
            'message' => 'Token admin belum diatur di config.php. Lihat SETUP_AUTH.md.'], 503);
    }
    $given = (string) ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '');
    if ($given === '') {
        $d = body();
        $given = (string) ($d['admin_token'] ?? '');
    }
    if (!hash_equals($expected, $given)) {
        json(['ok' => false, 'error' => 'unauthorized',
            'message' => 'Token admin salah atau tidak ada.'], 401);
    }
}
