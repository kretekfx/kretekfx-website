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
| `api/bootstrap.php`, `api/otp.php`, `api/smtp.php` | Session, koneksi DB, logika OTP, fallback SMTP, kirim email umum |
| `api/admin-orders.php`, `api/admin-mark-paid.php`, `api/admin-licenses.php`, `api/admin-auth.php`, `api/license-lib.php` | Admin pesanan: daftar pesanan, tandai Lunas + kirim lisensi otomatis, kelola lisensi produk (token admin) |
| `api/telegram.php`, `api/payments.php` | Notifikasi Telegram instan ke owner + data rekening toko sisi server (cerminan PAYMENTS di `index.html`) |
| `api/upload-proof.php` | Upload screenshot bukti pembayaran pembeli (gambar JPG/PNG/WebP, maks 5 MB) + kirim foto bukti ke Telegram owner |
| `api/config.php.example` | Template konfigurasi — **salin jadi `api/config.php`, jangan commit** |
| `db/schema.sql` | Tabel `customers`, `otps`, `orders`, `product_licenses` |
| `db/migrate_licenses.sql` | Migrasi untuk database yang sudah ada (tabel lisensi + kolom `delivered_at`) |
| `db/migrate_proof.sql` | Migrasi referensi untuk kolom `proof_path` (dibuat otomatis oleh upload-proof.php — tidak wajib dijalankan) |
| `uploads/proofs/` | Folder data runtime berisi screenshot bukti pembayaran (dibuat otomatis server, TIDAK di Git — ada di `.gitignore`) |
| `admin-orders.html` | Halaman admin pesanan (buka langsung di browser, token di sessionStorage) |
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

## Langkah 6 — Admin pesanan: notifikasi + tandai Lunas + kirim lisensi otomatis

Setelah Langkah 1–3 selesai, aktifkan fitur admin pesanan. Tanpa langkah
ini, pesanan tetap tersimpan, tapi owner tidak dikabari dan tidak ada
pengiriman lisensi otomatis.

### 6a. Jalankan migrasi lisensi (database yang sudah ada)

Database live sudah punya tabel `customers`/`otps`/`orders` dari
`schema.sql` lama. Tambahkan tabel lisensi + kolom `delivered_at`:

1. Di hPanel > **Database** > buka **phpMyAdmin** untuk database toko.
2. Klik tab **SQL**, buka file `db/migrate_licenses.sql` dari repo, salin
   seluruh isinya, tempel, klik **Go**. Aman dijalankan ulang (tabel dan
   kolom hanya dibuat bila belum ada).
3. Pastikan tabel `product_licenses` muncul, dan tabel `orders` punya kolom
   `delivered_at`.
   (Database baru boleh langsung menjalankan `db/schema.sql` yang sudah
   mencakup semuanya.)

### 6b. Tambah token admin + email notifikasi di config.php (server)

Di File Manager, buka `domains/kretekfx.com/public_html/api/config.php`
dan tambahkan/isi kunci ini (nilainya TIDAK ADA di repo — hanya di server):

- `'notify_email' => 'kretekfx@gmail.com'` — email owner yang dikabari
  setiap ada pesanan baru, dan bila ada pesanan lunas tapi lisensinya
  belum tersimpan.
- `'notify_on_order' => true` — set `false` untuk mematikan notifikasi
  pesanan baru.
- `'admin_token' => '...' ` — string acak panjang (minimal 32 karakter
  huruf+angka, contoh cara membuat: gabungkan 3–4 kata acak + angka, atau
  pakai password generator). Token ini yang dipakai untuk membuka halaman
  admin. **Jangan pakai nilai contoh dari `config.php.example`, jangan
  kirim token lewat chat biasa, dan jangan pernah menaruh token asli di
  repo/GitHub.**

### 6c. Cara pakai (owner / asisten)

1. Buka **https://kretekfx.com/admin-orders.html** di browser.
2. Tempel token admin, klik **Simpan & Muat Pesanan**. Token hanya
   tersimpan di tab browser itu (sessionStorage) — tutup tab, token hilang.
3. **Isi lisensi produk dulu** (bagian 3 di halaman itu): pilih produk
   (mis. `phantomtrading`), tempel kode lisensi / link download / panduan
   instalasi produk itu, klik **Simpan Lisensi**. Satu produk, satu isi
   lisensi. Jangan isi lisensi palsu/contoh — isi yang dikirim ke pembeli.
4. Setiap ada pesanan baru, owner menerima email ke `kretekfx@gmail.com`
   (kode pesanan, pembeli, item, total, metode bayar). Cek mutasi rekening
   seperti biasa.
5. Bila pembayaran sudah masuk, klik **Tandai Lunas & Kirim Lisensi** pada
   pesanan itu (konfirmasi dulu). Sistem mengubah status jadi `Lunas` dan
   **langsung mengirim email ke pembeli** berisi lisensi tiap produk yang
   dibeli. Pesanan tamu (tanpa akun) juga bisa — email pembeli ada di
   pesanan.
6. Klik kedua pada pesanan yang sudah Lunas **tidak mengirim ulang**
   email (idempotent). Bila email pertama gagal (mis. SMTP mati), pakai
   tombol **Kirim Ulang Email Lisensi** pada pesanan itu.

### 6d. Bila lisensi produk belum tersimpan

- Di halaman admin, tiap item pesanan bertanda **⚠ Lisensi BELUM
  tersimpan** bila produk itu belum punya isi lisensi.
- Bila pesanan ditandai Lunas padahal ada produk yang lisensinya kosong:
  pembeli tetap menerima email, tapi untuk produk itu tertulis jelas
  bahwa lisensinya akan dikirim menyusul oleh admin — dan **owner juga
  menerima email peringatan** supaya tidak terlewat. Setelah lisensi
  diisi (bagian 3), klik **Kirim Ulang Email Lisensi** pada pesanan itu.

## Langkah 7 — Notifikasi Telegram instan + email konfirmasi pembeli

Supaya pesanan baru langsung ketahuan (tidak menunggu owner buka email),
dan pembeli langsung merasa dilayani, dua hal ini jalan otomatis setiap
ada pesanan masuk:

### 7a. Email konfirmasi pembeli — otomatis, tanpa setup

Begitu pesanan tersimpan, pembeli langsung menerima email
**"Pesanan kamu diterima — Kretek FX TK-xxxxxx"** berisi: kode pesanan,
item + total, rekening tujuan sesuai metode bayar yang dipilih, 3 langkah
transfer (total tepat, tulis kode pesanan di berita transfer, batas
1x24 jam), dan nomor chat admin WhatsApp 0812-2063-0086.
Tidak ada yang perlu diisi — email ini memakai jalur mail()/SMTP yang
sama dengan OTP. Bila email gagal terkirim, pesanan tetap tersimpan.

### 7b. Notifikasi Telegram ke HP owner — butuh 5 menit setup sekali

1. **Buat bot:** buka Telegram, cari **@BotFather**, kirim `/newbot`,
   ikuti pertanyaannya (nama bot bebas, mis. "Kretek FX Notif", lalu
   username bot yang berakhiran `bot`, mis. `kretekfx_notif_bot`).
   BotFather membalas dengan **token** bot (deretan huruf+angka, diawali
   angka + titik dua). Simpan token itu — itu kunci `telegram_bot_token`.
2. **Dapatkan chat id owner:** buka bot yang baru dibuat di Telegram,
   kirim pesan apa saja ke bot itu (mis. "halo"). Lalu buka di browser:
   `https://api.telegram.org/bot<TOKEN>/getUpdates`
   (ganti `<TOKEN>` dengan token tadi). Di hasil JSON itu cari
   `"chat":{"id":123456789,...}` — angka itu adalah `telegram_chat_id`.
   Bila hasilnya kosong, kirim pesan lagi ke bot lalu buka ulang link itu.
3. **Isi di server:** di File Manager, buka
   `domains/kretekfx.com/public_html/api/config.php`, tambahkan/isi:
   - `'telegram_bot_token' => '...'` — token dari BotFather
   - `'telegram_chat_id' => '...'` — angka chat id owner
   - **Jangan pernah** menaruh token bot asli di repo/GitHub, dan jangan
     kirim lewat chat biasa kecuali lewat jalur aman. Kosongkan keduanya
     untuk mematikan notifikasi Telegram (pesanan + email tetap jalan).
4. **Uji:** buat satu pesanan tes di toko — HP owner harus langsung
   menerima pesan Telegram "🛒 Pesanan baru Kretek FX: TK-......"
   berisi pembeli, item, total, dan metode bayar.

> **Catatan:** kunci `'telegram_api_base'` di `config.php.example`
> HANYA untuk tes lokal (mengganti base URL API Telegram) — jangan diisi
> di server.

## Langkah 8 — Bukti pembayaran (screenshot) — otomatis, tanpa setup

Setelah transfer, pembeli bisa mengirim screenshot bukti pembayaran
langsung dari toko — tidak perlu lewat WhatsApp lagi:

1. **Di halaman sukses** (tepat setelah checkout): ada kotak **"Upload
   Bukti Pembayaran"** di bawah rekening + tombol WhatsApp — pembeli
   pilih screenshot, lihat preview, klik **Kirim Bukti Pembayaran**.
2. **Di Pesanan Saya**: tiap pesanan berstatus Menunggu Pembayaran ada
   tombol upload yang sama (pilih file → langsung terkirim otomatis).
3. **Batasan:** gambar JPG/PNG/WebP, maksimal **5 MB**, maksimal 3
   unggahan per pesanan per jam. Upload ulang diperbolehkan (menimpa
   bukti sebelumnya).
4. **Tidak ada yang perlu diisi di server:**
   - Kolom `proof_path` di tabel `orders` dibuat **otomatis** oleh
     `api/upload-proof.php` saat bukti pertama diunggah
     (`db/migrate_proof.sql` hanya referensi bila mau dijalankan manual).
   - Folder `uploads/proofs/` dibuat otomatis oleh server. File bukti
     tersimpan di `public_html/uploads/proofs/` dan bisa dibuka langsung
     dari browser (mis. `https://kretekfx.com/uploads/proofs/TK-123456-....jpg`).
   - Folder `uploads/` sudah ada di `.gitignore` — bukti pembayaran
     tidak pernah ikut ter-commit ke GitHub.
5. **Owner melihat bukti di 2 tempat:**
   - **Telegram:** begitu bukti diunggah, bot mengirim **foto bukti**
     langsung ke chat owner (caption berisi kode pesanan, pembeli,
     total) — memakai token/chat id yang sama dengan notifikasi pesanan
     (Langkah 7b). Bila Telegram belum dikonfigurasi, foto tidak
     terkirim tapi bukti tetap tersimpan dan tetap terlihat di halaman
     admin.
   - **Halaman admin** (`admin-orders.html`): kartu pesanan yang sudah
     ada buktinya langsung ketahuan dari badge **"📸 Bukti masuk"** di
     samping status, dan **thumbnail gambar bukti tampil besar di dalam
     kartu** (lebar penuh kartu). Klik thumbnail atau tombol **"📸 Buka
     Bukti (ukuran penuh)"** untuk membuka gambar ukuran penuh di tab
     baru. Setelah bukti dicek dan cocok dengan mutasi, klik **Tandai
     Lunas & Kirim Lisensi** seperti biasa.

## Kalau ada yang gagal

| Gejala | Kemungkinan penyebab |
| --- | --- |
| "server belum dikonfigurasi" | `api/config.php` belum ada di server |
| "Database tidak bisa dihubungi" | Nama DB / user / password di `config.php` salah |
| Tabel tidak ada / error SQL | `db/schema.sql` belum dijalankan di phpMyAdmin |
| OTP tidak sampai | Cek Spam dulu; kalau tetap tidak ada, isi SMTP (Langkah 4) |
| "Kode salah" terus | Kode hanya berlaku 10 menit dan maks 5x salah — minta kode baru |
| Header tetap "Daftar / Masuk" setelah login | Session PHP tidak tersimpan — pastikan tidak ada output sebelum `<?php` di `config.php` |
| Halaman admin: "Token admin belum diatur" | `admin_token` belum diisi di `config.php` server (Langkah 6b) |
| Halaman admin: "Token admin salah" | Token yang ditempel tidak sama dengan di `config.php` — salin ulang tanpa spasi |
| Owner tidak menerima email pesanan baru | Cek `notify_email`/`notify_on_order` di `config.php`, lalu cek Spam; pengiriman memakai jalur mail()/SMTP yang sama dengan OTP |
| Email lisensi tidak sampai ke pembeli | Cek Spam pembeli; bila gagal kirim, status tetap Lunas — klik **Kirim Ulang Email Lisensi** |
| Pesanan masuk tapi Telegram tidak bunyi | Cek `telegram_bot_token`/`telegram_chat_id` di `config.php`; pastikan owner sudah mengirim minimal 1 pesan ke bot (kalau belum, bot tidak bisa kirim duluan); buka `https://api.telegram.org/bot<TOKEN>/getUpdates` untuk memastikan chat id benar; pesanan tetap tersimpan walau Telegram gagal |
| Pembeli tidak menerima email konfirmasi pesanan | Cek Spam pembeli; pengiriman memakai jalur mail()/SMTP yang sama dengan OTP; pesanan tetap tersimpan walau email gagal |
| Upload bukti gagal "Ukuran file maksimal 5 MB" | Screenshot terlalu besar — kecilkan dulu (screenshot HP biasanya < 5 MB; bila lebih, crop/kompres sebelum upload) |
| Upload bukti gagal "File harus berupa gambar" | Hanya JPG/PNG/WebP yang diterima — jangan kirim PDF atau file lain |
| Bukti tidak muncul di halaman admin | Muat ulang halaman admin (tombol Muat Ulang); pastikan file ada di File Manager `public_html/uploads/proofs/`; bila folder tidak ada, upload satu bukti tes dulu — folder dibuat otomatis |
| Foto bukti tidak sampai ke Telegram | Cek `telegram_bot_token`/`telegram_chat_id` di `config.php` (Langkah 7b); bukti tetap tersimpan dan terlihat di halaman admin walau Telegram gagal |

## Catatan keamanan

- Password pelanggan disimpan sebagai hash (`password_hash`), kode OTP
  disimpan sebagai hash — tidak ada password/kode plaintext di database.
- Akun admin demo (`pemilik` / `asisten`, password `demo123`) **tidak
  berubah** dan tetap demo-only, terpisah dari akun pelanggan ini.
- Token GitHub / password database / password email / **token admin**
  **tidak ada** di repo. Token admin hanya ada di `config.php` server dan
  di sessionStorage tab browser owner saat memakai halaman admin.
