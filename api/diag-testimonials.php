<?php
/**
 * Endpoint diagnostik sementara — SUDAH DINONAKTIFKAN (11 Des 2026).
 * File ini sengaja dibiarkan sebagai stub 404: deploy Hostinger tidak
 * menghapus file yang dihapus dari repo, jadi penghapusan via Git saja
 * tidak menghilangkan file ini dari server. Stub ini tidak melakukan
 * apa pun dan tidak mengekspos informasi apa pun.
 */
declare(strict_types=1);
http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'not_found']);
exit;
