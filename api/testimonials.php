<?php
/**
 * GET api/testimonials.php — daftar testimoni untuk homepage.
 * HANYA yang berstatus 'approved' yang dikembalikan, terbaru dulu.
 * Nama pembeli + kode pesanan disamarkan di server (nama depan +
 * inisial; kode hanya 2 digit terakhir). Email / nomor WA tidak
 * pernah keluar dari endpoint ini.
 * Query ?product=<key> (opsional) menyaring per produk
 * (phantomtrading / golden-zone);
 * parameter product yang tidak dikenal -> 400 invalid_product;
 * tanpa parameter, semua produk dikembalikan (dipakai section
 * Testimoni di bawah homepage). Tiap testimoni membawa daftar
 * screenshot (images), komentar customer yang sudah disetujui
 * admin (comments), dan angka helpful_count (mulai 0).
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';
require_method('GET');

$product = strtolower(trim((string) ($_GET['product'] ?? '')));
if ($product !== '' && !in_array($product, testi_product_keys(), true)) {
    json(['ok' => false, 'error' => 'invalid_product'], 400);
}
$filterProduct = $product !== '' ? $product : null;

ensure_testimonials_table($pdo);

$deliveredSel = orders_has_delivered_at($pdo) ? 'o.delivered_at' : 'NULL AS delivered_at';
$sql = "SELECT t.id, t.order_code, t.customer_name, t.rating, t.text, t.product, t.product_type, t.helpful_count, t.created_at, o.status AS o_status, $deliveredSel FROM testimonials t LEFT JOIN orders o ON o.code = t.order_code WHERE t.status = 'approved'";
$params = [];
if ($filterProduct !== null) {
    $sql .= ' AND t.product = ?';
    $params[] = $filterProduct;
}
$sql .= ' ORDER BY t.created_at DESC, t.id DESC LIMIT 100';
$st = $pdo->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();
$out = [];
foreach ($rows as $r) {
    $tid = (int) $r['id'];
    $comments = testimonial_comments_for($pdo, $tid, 'approved');
    $out[] = [
        'id' => $tid,
        'name' => testi_mask_name((string) $r['customer_name']),
        'order' => testi_mask_code((string) $r['order_code']),
        'rating' => (int) $r['rating'],
        'text' => (string) $r['text'],
        'verified' => !empty($r['order_code']) && $r['o_status'] === 'Lunas' && !empty($r['delivered_at']),
        'created_at' => (string) $r['created_at'],
        'product' => (string) $r['product'],
        'product_label' => product_label((string) $r['product']),
        'product_type' => (string) ($r['product_type'] ?? ''),
        'helpful' => (int) ($r['helpful_count'] ?? 0),
        'images' => testimonial_images_for($pdo, $tid),
        'comments' => array_map(function ($c) {
            return [
                'name' => (string) $c['name'],
                'text' => (string) $c['text'],
                'created_at' => (string) $c['created_at'],
            ];
        }, $comments),
    ];
}

json(['ok' => true, 'testimonials' => $out]);
