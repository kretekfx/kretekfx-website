<?php
/**
 * api/admin-testimonials.php — kelola testimoni admin-authored (token admin).
 * Testimoni DITULIS ADMIN dari kata-kata asli pembeli (chat/order),
 * BUKAN dikirim customer dan BUKAN karangan.
 * Form admin HANYA mengumpulkan: produk + teks testimoni +
 * screenshot (maks 5). Nama pembeli, rating, kode pesanan, dan
 * jenis produk TIDAK lagi dikumpulkan (dipangkas 11 Des 2026);
 * kolom DB-nya (customer_name, rating, order_code, product_type)
 * tetap ada di skema tapi tidak dipakai — baris baru disimpan
 * dengan nilai default (nama '', rating 0, kode NULL, varian NULL).
 * GET  -> daftar testimoni (produk + screenshot + komentar semua
 *        status) + counts per status.
 * POST {action: "add", text, product, screenshots[]?}
 *      -> tambah testimoni, langsung status 'approved' (admin yang
 *      menerbitkan) sehingga langsung tampil di homepage.
 *      product: kunci produk (phantomtrading / shieldguard /
 *      clipforge / pixelcraft / codeide / golden-zone), default phantomtrading.
 *      screenshots[]: MAKS 5 file gambar (JPG/PNG/WebP, maks 2 MB
 *      per file, cek MIME + getimagesize). Nama file selalu dibuat
 *      server; file disimpan di uploads/testimonials/.
 *      Menerima JSON maupun multipart/form-data.
 * POST {action: "delete", id} -> hapus testimoni (+ file screenshot
 *      dihapus dari disk; komentar ikut terhapus via FK).
 * POST {action: "delete_image", testimonial_id, image_id}
 *      -> hapus SATU screenshot dari testimoni (baris
 *      testimonial_images + file di uploads/testimonials/).
 *      Testimoni boleh tersisa 0 gambar.
 * POST {action: "approve_comment", id} -> setujui komentar customer
 *      (pending -> approved) sehingga tampil di homepage.
 * POST {action: "delete_comment", id} -> hapus komentar customer.
 * Dilindungi token admin (lihat api/admin-auth.php).
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
admin_require_token();

ensure_testimonials_table($pdo);

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'GET') {
    $deliveredSel = orders_has_delivered_at($pdo) ? 'o.delivered_at' : 'NULL AS delivered_at';
    $st = $pdo->query("SELECT t.id, t.order_code, t.customer_name, t.rating, t.text, t.product, t.product_type, t.helpful_count, t.status, t.created_at, o.status AS o_status, $deliveredSel FROM testimonials t LEFT JOIN orders o ON o.code = t.order_code ORDER BY t.created_at DESC, t.id DESC LIMIT 100");
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['rating'] = (int) $r['rating'];
        $r['helpful'] = (int) ($r['helpful_count'] ?? 0);
        unset($r['helpful_count']);
        $r['verified'] = !empty($r['order_code']) && $r['o_status'] === 'Lunas' && !empty($r['delivered_at']);
        unset($r['o_status'], $r['delivered_at']);
        $r['images'] = testimonial_images_for($pdo, (int) $r['id'], true);
        $r['comments'] = testimonial_comments_for($pdo, (int) $r['id'], null);
    }
    unset($r);
    $counts = [];
    $cst = $pdo->query("SELECT status, COUNT(*) AS n FROM testimonials GROUP BY status");
    foreach ($cst->fetchAll() as $row) {
        $counts[$row['status']] = (int) $row['n'];
    }
    json(['ok' => true, 'testimonials' => $rows, 'counts' => $counts]);
}

if ($method === 'POST') {
    require_method('POST');
    // Multipart (FormData + screenshots) -> $_POST; JSON -> body().
    $d = !empty($_POST) ? $_POST : body();
    $action = trim((string) ($d['action'] ?? ''));

    if ($action === 'add') {
        // Form admin HANYA mengirim: text + product (+ screenshots[]).
        // Nama, rating, kode pesanan, dan jenis produk TIDAK lagi
        // diterima — kolom DB-nya diisi nilai default (lihat INSERT).
        $text = trim((string) ($d['text'] ?? ''));
        $product = strtolower(trim((string) ($d['product'] ?? 'phantomtrading')));
        if (!in_array($product, testi_product_keys(), true)) {
            $product = 'phantomtrading';
        }
        $len = mb_strlen($text);
        if ($len < 10 || $len > 500) {
            json(['ok' => false, 'error' => 'invalid_text',
                'message' => 'Testimoni harus 10-500 karakter.'], 422);
        }
        // --- Validasi screenshot SEBELUM insert: maks 5 file, tiap file
        // gambar JPG/PNG/WebP maks 2 MB (cek ekstensi + MIME + getimagesize).
        $shots = [];
        if (!empty($_FILES['screenshots']) && is_array($_FILES['screenshots'])) {
            $f = $_FILES['screenshots'];
            $names = is_array($f['name']) ? $f['name'] : [$f['name']];
            $tmpNames = is_array($f['tmp_name']) ? $f['tmp_name'] : [$f['tmp_name']];
            $sizes = is_array($f['size']) ? $f['size'] : [$f['size']];
            $errors = is_array($f['error']) ? $f['error'] : [$f['error']];
            if (count($names) > 5) {
                json(['ok' => false, 'error' => 'too_many_images',
                    'message' => 'Maksimal 5 screenshot per testimoni.'], 422);
            }
            $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            foreach ($names as $i => $origName) {
                if (($errors[$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if (($errors[$i] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                    json(['ok' => false, 'error' => 'upload_error',
                        'message' => 'Unggah screenshot gagal. Coba lagi.'], 422);
                }
                if ((int) ($sizes[$i] ?? 0) > 2 * 1024 * 1024) {
                    json(['ok' => false, 'error' => 'too_big',
                        'message' => 'Ukuran tiap screenshot maksimal 2 MB.'], 422);
                }
                $ext = strtolower(pathinfo((string) $origName, PATHINFO_EXTENSION));
                if (!isset($allowed[$ext])) {
                    json(['ok' => false, 'error' => 'not_image',
                        'message' => 'Screenshot harus berupa gambar (JPG, PNG, atau WebP).'], 422);
                }
                $mime = $finfo->file((string) $tmpNames[$i]);
                if ($mime !== $allowed[$ext] || @getimagesize((string) $tmpNames[$i]) === false) {
                    json(['ok' => false, 'error' => 'not_image',
                        'message' => 'Screenshot harus berupa gambar (JPG, PNG, atau WebP).'], 422);
                }
                $shots[] = ['tmp' => (string) $tmpNames[$i], 'ext' => $ext === 'jpeg' ? 'jpg' : $ext];
            }
            if (count($shots) > 5) {
                json(['ok' => false, 'error' => 'too_many_images',
                    'message' => 'Maksimal 5 screenshot per testimoni.'], 422);
            }
        }
        try {
            /* Kolom lama (order_code, customer_name, rating,
               product_type) tetap ada di skema tapi tidak lagi
               dikumpulkan: isi nilai default agar INSERT tetap valid. */
            $st = $pdo->prepare("INSERT INTO testimonials (order_code, customer_name, rating, text, product, product_type, status) VALUES (NULL, '', 0, ?, ?, NULL, 'approved')");
            $st->execute([$text, $product]);
        } catch (Throwable $e) {
            json(['ok' => false, 'error' => 'save_failed',
                'message' => 'Gagal menyimpan testimoni.'], 500);
        }
        $newId = (int) $pdo->lastInsertId();
        // --- Simpan file screenshot (nama buatan server, tidak pernah
        // memakai nama file dari admin — tidak ada path traversal).
        $saved = 0;
        if ($shots) {
            $dir = __DIR__ . '/../uploads/testimonials';
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                json(['ok' => false, 'error' => 'save_failed',
                    'message' => 'Folder screenshot tidak bisa dibuat.'], 500);
            }
            foreach ($shots as $s) {
                $filename = 'testi-' . $newId . '-' . bin2hex(random_bytes(8)) . '.' . $s['ext'];
                $dest = $dir . '/' . $filename;
                if (!move_uploaded_file($s['tmp'], $dest)) {
                    continue;
                }
                @chmod($dest, 0644);
                try {
                    $st = $pdo->prepare('INSERT INTO testimonial_images (testimonial_id, path) VALUES (?, ?)');
                    $st->execute([$newId, 'uploads/testimonials/' . $filename]);
                    $saved++;
                } catch (Throwable $e) {
                    @unlink($dest);
                }
            }
        }
        json(['ok' => true, 'id' => $newId, 'images_saved' => $saved,
            'message' => 'Testimoni ditambahkan dan sekarang tampil di homepage.']);
    }

    if ($action === 'delete') {
        $id = (int) ($d['id'] ?? 0);
        if ($id <= 0) {
            json(['ok' => false, 'error' => 'invalid_request',
                'message' => 'Permintaan tidak valid (id).'], 422);
        }
        $paths = testimonial_images_for($pdo, $id);
        $st = $pdo->prepare('DELETE FROM testimonials WHERE id = ?');
        $st->execute([$id]);
        if ($st->rowCount() === 0) {
            json(['ok' => false, 'error' => 'not_found',
                'message' => 'Testimoni tidak ditemukan.'], 404);
        }
        foreach ($paths as $p) {
            $full = __DIR__ . '/../' . $p;
            if (strpos($p, 'uploads/testimonials/') === 0 && is_file($full)) {
                @unlink($full);
            }
        }
        json(['ok' => true, 'id' => $id,
            'message' => 'Testimoni dihapus dan tidak lagi tampil di homepage.']);
    }

    if ($action === 'delete_image') {
        $tid = (int) ($d['testimonial_id'] ?? 0);
        $iid = (int) ($d['image_id'] ?? 0);
        if ($tid <= 0 || $iid <= 0) {
            json(['ok' => false, 'error' => 'invalid_request',
                'message' => 'Permintaan tidak valid (testimonial_id / image_id).'], 422);
        }
        // Gambar harus benar milik testimoni ini (tidak bisa hapus
        // gambar testimoni lain dengan menebak id).
        $st = $pdo->prepare('SELECT path FROM testimonial_images WHERE id = ? AND testimonial_id = ?');
        $st->execute([$iid, $tid]);
        $row = $st->fetch();
        if (!$row) {
            json(['ok' => false, 'error' => 'not_found',
                'message' => 'Screenshot tidak ditemukan.'], 404);
        }
        $path = (string) $row['path'];
        $st = $pdo->prepare('DELETE FROM testimonial_images WHERE id = ? AND testimonial_id = ?');
        $st->execute([$iid, $tid]);
        if (strpos($path, 'uploads/testimonials/') === 0) {
            $full = __DIR__ . '/../' . $path;
            if (is_file($full)) {
                @unlink($full);
            }
        }
        json(['ok' => true, 'id' => $iid, 'testimonial_id' => $tid,
            'message' => 'Screenshot dihapus. Testimoni tetap tampil.']);
    }

    if ($action === 'approve_comment') {
        $id = (int) ($d['id'] ?? 0);
        if ($id <= 0) {
            json(['ok' => false, 'error' => 'invalid_request',
                'message' => 'Permintaan tidak valid (id).'], 422);
        }
        $st = $pdo->prepare("UPDATE testimonial_comments SET status = 'approved' WHERE id = ?");
        $st->execute([$id]);
        if ($st->rowCount() === 0) {
            json(['ok' => false, 'error' => 'not_found',
                'message' => 'Komentar tidak ditemukan.'], 404);
        }
        json(['ok' => true, 'id' => $id,
            'message' => 'Komentar disetujui dan sekarang tampil di homepage.']);
    }

    if ($action === 'delete_comment') {
        $id = (int) ($d['id'] ?? 0);
        if ($id <= 0) {
            json(['ok' => false, 'error' => 'invalid_request',
                'message' => 'Permintaan tidak valid (id).'], 422);
        }
        $st = $pdo->prepare('DELETE FROM testimonial_comments WHERE id = ?');
        $st->execute([$id]);
        if ($st->rowCount() === 0) {
            json(['ok' => false, 'error' => 'not_found',
                'message' => 'Komentar tidak ditemukan.'], 404);
        }
        json(['ok' => true, 'id' => $id,
            'message' => 'Komentar dihapus.']);
    }

    json(['ok' => false, 'error' => 'invalid_request',
        'message' => 'Permintaan tidak valid (action add/delete/delete_image/approve_comment/delete_comment).'], 422);
}

json(['ok' => false, 'error' => 'method_not_allowed'], 405);
