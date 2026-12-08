# Kretek FX — Setup Akun Pelanggan (Daftar / Masuk + OTP Email)

Sistem akun pelanggan sudah jadi di kode, tapi **belum bisa dipakai sebelum
langkah di bawah ini dilakukan di server Hostinger**. Tanpa database dan
`config.php`, tombol Daftar / Masuk akan menampilkan pesan "server belum
dikonfigurasi" dan checkout tetap jalan sebagai tamu (pesanan tidak tersimpan
di server).

## Yang sudah ada di repo

| File | Isi |
| --- | --- |
| `api/register.php`, `api/login.php`, `api/send-otp.php`, `api/verify-otp.php`, `api/logout.php`, `api/me.php`, `api/my-orders.php`, `api/create-order.php` | Endpoint API (JSON) |
| `api/bootstrap.php`, `api/otp.php`, `api/smtp.php` | Session, koneksi DB, logika OTP, fallback SMTP |
| `api/config.php.example` | Template konfigurasi — **salin jadi `api/config.php`, jangan commit** |
| `db/schema.sql` | Tabel `customers`, `otps`, `orders` |
| `.gitignore` | Mencegah `api/config.php` ter-commit |
| `index.html` | Modal Daftar / Masuk, OTP 6 kotak, menu akun, Pesanan Saya, prefill checkout |

> **Syarat PHP di hosting:** PHP 8.3 dengan ekstensi `pdo_mysql` dan
> `mbstring` aktif (keduanya standar di Hostinger Premium; tanpa `mbstring`,
> semua endpoint API mati dengan error 500 `Call to undefined function
> mb_strtolower()` — terverifikasi saat tes lokal 8 Des 2026).

## Langkah 1 — Buat database MySQL di hPanel

1. Buka hPanel Hostinger > menu **Database** (kiri) > **MySQL**.
2. Buat database baru, misal nama `kretekfx` (Hostinger akan menambahkan
   prefix akun, contoh `u719271815_kretekfx` — catat nama lengkapnya).
3. Di halaman yang sama, buat **user MySQL baru** + password yang kuat.
   Catat username lengkap (contoh `u719271815_kretekfx`) dan passwordnya.
4. Tambahkan user itu ke database tadi dengan hak **All Privileges**.

## Langkah 2 — Buat tabel (jalankan schema.sql)

1. Di hPanel > **Database** > buka **phpMyAdmin** untuk database tadi.
2. Klik tab **SQL**, buka file `db/schema.sql` dari repo, salin seluruh
   isinya, tempel, klik **Go**.
3. Pastikan 3 tabel muncul: `customers`, `otps`, `orders`.

## Langkah 3 — Buat config.php di server (JANGAN lewat Git)

1. Di hPanel > **File Manager**, buka folder
   `domains/kretekfx.com/public_html/api/`.
2. Salin isi `api/config.php.example` ke file baru bernama `config.php`
   di folder itu (klik kanan > New File, atau upload file yang sudah
   diisi dari komputer).
3. Isi nilai aslinya:
   - `db_host`: `localhost`
   - `db_name`, `db_user`: nama lengkap dari Langkah 1
   - `db_pass`: password user MySQL dari Langkah 1
   - `mail_from`: `noreply@kretekfx.com`
   - Biarkan `smtp_*` kosong dulu (mail() Hostinger jadi jalur utama).
4. **Jangan pernah** meng-commit `api/config.php` ke GitHub. File itu
   sudah ada di `.gitignore`, tapi File Manager tidak peduli git — yang
   penting jangan upload `config.php` ke repo.

## Langkah 4 — (Opsional, nanti bila mail() gagal) SMTP

Kalau kode OTP tidak sampai ke email pelanggan padahal `mail()` sudah
dicoba, baru isi SMTP:

1. Di hPanel > **Email** > buat akun email `noreply@kretekfx.com`
   (paket Premium sudah termasuk mailbox gratis).
2. Isi di `api/config.php`:
   - `smtp_host`: `smtp.hostinger.com`
   - `smtp_port`: `587`, `smtp_secure`: `tls`
   - `smtp_user`: `noreply@kretekfx.com`
   - `smtp_pass`: password akun email itu
3. Simpan, lalu uji lagi kirim OTP. Tidak ada password Gmail di mana pun
   di repo ini — jangan pernah menaruh password Gmail di `config.php`.

## Langkah 5 — Uji end-to-end (di kretekfx.com)

1. Buka https://kretekfx.com, klik **Daftar / Masuk** > tab **Daftar**.
2. Isi Nama, Email (pakai email yang bisa kamu buka inboxnya), Nomor WA,
   Password (min 8 karakter) > **Daftar & Kirim Kode**.
3. Buka inbox email, masukkan 6 digit kode OTP (berlaku 10 menit).
   Kalau tidak ada email, cek folder Spam, lalu klik **Kirim ulang**
   (jeda 60 detik).
4. Setelah berhasil, nama kamu muncul di header. Klik nama > **Pesanan Saya**
   (awalnya kosong).
5. Checkout satu produk (pakai data yang sama) > pesanan harus muncul di
   **Pesanan Saya** dengan status Menunggu Pembayaran.
6. **Keluar**, lalu **Masuk** lagi dengan email + password. Harus bisa masuk
   tanpa OTP.
7. **Masuk dengan OTP**: di tab Masuk, klik "Masuk dengan kode OTP email",
   isi email, kirim kode, masukkan kode > harus bisa masuk.
8. Uji tamu: keluar, checkout tanpa login — pesanan tetap berhasil dibuat
   (tapi tidak tersimpan ke akun; setelah login dengan email yang sama,
   pesanan tamu itu ikut muncul di Pesanan Saya).

## Kalau ada yang gagal

| Gejala | Kemungkinan penyebab |
| --- | --- |
| "server belum dikonfigurasi" | `api/config.php` belum ada di server |
| "Database tidak bisa dihubungi" | Nama DB / user / password di `config.php` salah |
| Tabel tidak ada / error SQL | `db/schema.sql` belum dijalankan di phpMyAdmin |
| OTP tidak sampai | Cek Spam dulu; kalau tetap tidak ada, isi SMTP (Langkah 4) |
| "Kode salah" terus | Kode hanya berlaku 10 menit dan maks 5x salah — minta kode baru |
| Header tetap "Daftar / Masuk" setelah login | Session PHP tidak tersimpan — pastikan tidak ada output sebelum `<?php` di `config.php` |

## Catatan keamanan

- Password pelanggan disimpan sebagai hash (`password_hash`), kode OTP
  disimpan sebagai hash — tidak ada password/kode plaintext di database.
- Akun admin demo (`pemilik` / `asisten`, password `demo123`) **tidak
  berubah** dan tetap demo-only, terpisah dari akun pelanggan ini.
- Token GitHub / password database / password email **tidak ada** di repo.
