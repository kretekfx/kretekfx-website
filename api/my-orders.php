<?php
/** GET -> daftar pesanan milik akun yang login (cocok customer_id ATAU email). */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';
require_method('GET');
$customer = current_customer();
if (!$customer) {
    json(['ok' => false, 'error' => 'unauthorized', 'message' => 'Masuk dulu untuk melihat pesananmu.'], 401);
}
$proofCol = orders_has_proof_path($pdo) ? 'proof_path' : 'NULL AS proof_path';
$delivCol = orders_has_delivered_at($pdo) ? 'delivered_at' : 'NULL AS delivered_at';
$st = $pdo->prepare("SELECT code, name, email, whatsapp, items, total, currency, payment, status, created_at, $proofCol, $delivCol FROM orders WHERE customer_id = ? OR email = ? ORDER BY created_at DESC, id DESC LIMIT 50");
$st->execute([(int) $customer['id'], $customer['email']]);
$orders = $st->fetchAll();
foreach ($orders as &$o) {
    $o['items'] = json_decode($o['items'] ?? '[]', true) ?: [];
    $o['total'] = (int) $o['total'];
}
json(['ok' => true, 'orders' => $orders]);
