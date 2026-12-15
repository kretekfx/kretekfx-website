<?php
/**
 * GET ?status=Menunggu Pembayaran|Lunas|Semua|Sampah -> daftar pesanan (terbaru dulu).
 * Dilindungi token admin (lihat api/admin-auth.php).
 * Listing default MENGECUALIKAN pesanan di Sampah (deleted_at terisi);
 * status=Sampah hanya mengembalikan pesanan yang sedang di Sampah.
 * Mengembalikan juga daftar product_key yang sudah punya lisensi tersimpan,
 * supaya halaman admin bisa menandai tiap item pesanan.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/admin-auth.php';
require __DIR__ . '/license-lib.php';
require_method('GET');
admin_require_token();

ensure_orders_deleted_at_column($pdo);

$status = trim((string) ($_GET['status'] ?? ''));
$deliveredCol = orders_has_delivered_at($pdo) ? 'delivered_at' : 'NULL AS delivered_at';
$proofCol = orders_has_proof_path($pdo) ? 'proof_path' : 'NULL AS proof_path';
$txHashCol = orders_has_tx_hash($pdo) ? 'tx_hash' : 'NULL AS tx_hash';
$usdtCol = orders_has_usdt_amount($pdo) ? 'usdt_amount' : 'NULL AS usdt_amount';
if ($status === 'Sampah') {
    $st = $pdo->query("SELECT code, customer_id, name, email, whatsapp, items, total, currency, payment, status, created_at, deleted_at, $deliveredCol, $proofCol, $txHashCol, $usdtCol FROM orders WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC, created_at DESC, id DESC LIMIT 100");
    $orders = $st->fetchAll();
} elseif ($status === '' || $status === 'Semua') {
    $st = $pdo->query("SELECT code, customer_id, name, email, whatsapp, items, total, currency, payment, status, created_at, deleted_at, $deliveredCol, $proofCol, $txHashCol, $usdtCol FROM orders WHERE deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 100");
    $orders = $st->fetchAll();
} else {
    $st = $pdo->prepare("SELECT code, customer_id, name, email, whatsapp, items, total, currency, payment, status, created_at, deleted_at, $deliveredCol, $proofCol, $txHashCol, $usdtCol FROM orders WHERE status = ? AND deleted_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 100");
    $st->execute([mb_substr($status, 0, 30)]);
    $orders = $st->fetchAll();
}

$keysInOrders = [];
foreach ($orders as &$o) {
    $o['customer_id'] = $o['customer_id'] !== null ? (int) $o['customer_id'] : null;
    $o['items'] = json_decode($o['items'] ?? '[]', true) ?: [];
    $o['total'] = (int) $o['total'];
    $o['usdt_amount'] = $o['usdt_amount'] !== null ? (float) $o['usdt_amount'] : null;
    // Ukuran file bukti (untuk baris ringkas "Bukti Pembayaran" di admin).
    $o['proof_size'] = null;
    if (!empty($o['proof_path'])) {
        $abs = __DIR__ . '/../' . ltrim((string) $o['proof_path'], '/');
        if (is_file($abs)) {
            $o['proof_size'] = (int) filesize($abs);
        }
    }
    foreach ($o['items'] as &$it) {
        $it['product_key'] = product_key_for_item($it);
        $it['product_label'] = product_label($it['product_key']);
        $keysInOrders[$it['product_key']] = true;
    }
    unset($it);
}
unset($o);

$licensed = [];
if ($keysInOrders) {
    $placeholders = implode(',', array_fill(0, count($keysInOrders), '?'));
    $st = $pdo->prepare("SELECT product_key, updated_at FROM product_licenses WHERE product_key IN ($placeholders)");
    $st->execute(array_keys($keysInOrders));
    foreach ($st->fetchAll() as $row) {
        $licensed[$row['product_key']] = $row['updated_at'];
    }
}

// Golden Zone: bundle panduan siap di server = lisensi siap kirim,
// jadi kartu order menampilkannya sebagai tersimpan.
if (isset($keysInOrders['golden-zone']) && golden_zone_bundle_status()['ready']) {
    $licensed['golden-zone'] = $licensed['golden-zone'] ?? 'bundle';
}

json(['ok' => true, 'orders' => $orders, 'licensed' => $licensed,
    'product_keys_in_orders' => array_keys($keysInOrders)]);
