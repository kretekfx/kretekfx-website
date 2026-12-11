<?php
/**
 * api/testimonial-comments.php — komentar customer pada testimoni.
 * Endpoint PUBLIK (tanpa token admin): customer boleh berkomentar
 * pada testimoni yang tampil, tapi komentar TIDAK langsung tampil —
 * status awal 'pending' dan baru muncul di homepage setelah
 * disetujui admin (lihat api/admin-testimonials.php, aksi
 * approve_comment). Nama komentar TIDAK disamarkan (customer
 * menulis namanya sendiri di form); email / nomor WA tidak pernah
 * diminta maupun disimpan di sini.
 * GET  ?testimonial_id=<id> -> daftar komentar approved (terlama dulu)
 * POST {testimonial_id, name, text} -> tambah komentar (pending)
 *      name 2-50 karakter, text 5-500 karakter, testimonial harus
 *      ada dan berstatus 'approved'.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';

ensure_testimonials_table($pdo);

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    require_method('GET');
    $tid = (int) ($_GET['testimonial_id'] ?? 0);
    if ($tid <= 0) {
        json(['ok' => false, 'error' => 'invalid_testimonial',
            'message' => 'Testimoni tidak valid.'], 422);
    }
    $st = $pdo->prepare("SELECT id FROM testimonials WHERE id = ? AND status = 'approved'");
    $st->execute([$tid]);
    if (!$st->fetch()) {
        json(['ok' => false, 'error' => 'not_found',
            'message' => 'Testimoni tidak ditemukan.'], 404);
    }
    $comments = testimonial_comments_for($pdo, $tid, 'approved');
    $out = array_map(function ($c) {
        return [
            'name' => (string) $c['name'],
            'text' => (string) $c['text'],
            'created_at' => (string) $c['created_at'],
        ];
    }, $comments);
    json(['ok' => true, 'testimonial_id' => $tid, 'comments' => $out]);
}

if ($method === 'POST') {
    require_method('POST');
    $d = body();
    $tid = (int) ($d['testimonial_id'] ?? 0);
    $name = trim((string) ($d['name'] ?? ''));
    $text = trim((string) ($d['text'] ?? ''));
    if ($tid <= 0) {
        json(['ok' => false, 'error' => 'invalid_testimonial',
            'message' => 'Testimoni tidak valid.'], 422);
    }
    $st = $pdo->prepare("SELECT id FROM testimonials WHERE id = ? AND status = 'approved'");
    $st->execute([$tid]);
    if (!$st->fetch()) {
        json(['ok' => false, 'error' => 'not_found',
            'message' => 'Testimoni tidak ditemukan.'], 404);
    }
    if (mb_strlen($name) < 2 || mb_strlen($name) > 50) {
        json(['ok' => false, 'error' => 'invalid_name',
            'message' => 'Nama harus 2-50 karakter.'], 422);
    }
    $len = mb_strlen($text);
    if ($len < 5 || $len > 500) {
        json(['ok' => false, 'error' => 'invalid_text',
            'message' => 'Komentar harus 5-500 karakter.'], 422);
    }
    try {
        $st = $pdo->prepare("INSERT INTO testimonial_comments (testimonial_id, name, text, status) VALUES (?, ?, ?, 'pending')");
        $st->execute([$tid, $name, $text]);
    } catch (Throwable $e) {
        json(['ok' => false, 'error' => 'save_failed',
            'message' => 'Gagal mengirim komentar.'], 500);
    }
    json(['ok' => true, 'id' => (int) $pdo->lastInsertId(),
        'message' => 'Komentar dikirim, menunggu persetujuan admin.']);
}

json(['ok' => false, 'error' => 'method_not_allowed'], 405);
