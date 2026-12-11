<?php
/**
 * Kretek FX — data rekening toko (sisi server).
 *
 * Cerminan dari array PAYMENTS di index.html (yang dirender di footer,
 * checkout, halaman sukses, dan jawaban chat admin). Isi KEDUANYA harus
 * selalu sama: bila rekening berubah, ubah di sini DAN di index.html.
 * Rekening ASLI (8 Des 2026): Mandiri 1310024002653 Devi Alpian,
 * BNI 1545606593 Devi Alpian, BCA 6395480891 Dinda Nurwanti.
 * File ini hanya berisi data + fungsi murni, tanpa side effect.
 */
declare(strict_types=1);

function kfx_payments(): array
{
    return [
        ['id' => 'mandiri', 'name' => 'Transfer Mandiri', 'bank' => 'Bank Mandiri',
         'account' => '1310 0240 0265 3', 'holder' => 'Devi Alpian'],
        ['id' => 'bni', 'name' => 'Transfer BNI', 'bank' => 'Bank BNI',
         'account' => '1545 6065 93', 'holder' => 'Devi Alpian'],
        ['id' => 'bca', 'name' => 'Transfer BCA', 'bank' => 'Bank BCA',
         'account' => '6395 4808 91', 'holder' => 'Dinda Nurwanti'],
    ];
}

/** Cari rekening berdasarkan label metode bayar pesanan
 * (mis. "Transfer Mandiri" / "bca" / "Transfer BCA"). Bila tidak cocok,
 * kembalikan null — pemanggil lalu menampilkan ketiga rekening. */
function kfx_payment_for(string $payment): ?array
{
    $p = mb_strtolower(trim($payment));
    foreach (kfx_payments() as $pm) {
        if ($p !== '' && (str_contains($p, $pm['id']) || str_contains($p, mb_strtolower($pm['bank'])))) {
            return $pm;
        }
    }
    return null;
}

/** Daftar rekening sebagai teks polos (untuk email). */
function kfx_payments_text(?array $only = null): string
{
    $list = $only ? [$only] : kfx_payments();
    $lines = [];
    foreach ($list as $pm) {
        $lines[] = $pm['bank'] . ' — ' . $pm['account'] . ' (' . $pm['holder'] . ')';
    }
    return implode("\n", $lines);
}

/** Data pembayaran crypto USDT (BEP20) di BNB Chain — satu-satunya
 * metode crypto toko (11 Des 2026). Alamat terima + QR milik user.
 * Kontrak token terverifikasi di BscScan: 0x55d398326f99059fF775485246999027B3197955
 * (Binance-Peg BSC-USD / Tether USD, 18 desimal). */
function kfx_crypto_usdt(): array
{
    return [
        'id' => 'usdt',
        'name' => 'USDT (BEP20)',
        'network' => 'BNB Chain (BEP20)',
        'token' => 'USDT',
        'address' => '0xb405ef6ce3c2d87b874972653b7efe952ecf8d5e',
        'contract' => '0x55d398326f99059fF775485246999027B3197955',
        'qr_url' => 'https://kretekfx.com/assets/usdt-bep20-qr.png',
    ];
}

/** Apakah label metode bayar pesanan adalah crypto USDT (BEP20)? */
function kfx_is_crypto_payment(string $payment): bool
{
    return stripos($payment, 'USDT') !== false;
}
