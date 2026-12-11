<?php
/**
 * DIAGNOSTIK SEMENTARA — api/diag-testimonials.php
 * Dipakai untuk mencari akar masalah HTTP 500 di api/testimonials.php
 * dan api/testimonial-comments.php (11 Des 2026). Menjalankan tiap
 * langkah ensure + SELECT asli di dalam try/catch dan mengembalikan
 * pesan exception-nya sebagai JSON.
 * HAPUS file ini setelah diagnosis selesai — JANGAN dibiarkan live.
 */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/license-lib.php';

$out = ['ok' => true, 'steps' => []];
function diag_step(array &$out, string $name, callable $fn): void
{
    try {
        $r = $fn();
        $out['steps'][$name] = ['ok' => true, 'result' => $r];
    } catch (Throwable $e) {
        $out['steps'][$name] = [
            'ok' => false,
            'error' => get_class($e) . ': ' . $e->getMessage(),
            'code' => $e->getCode(),
        ];
    }
}

diag_step($out, 'mysql_version', function () use ($pdo) {
    $row = $pdo->query('SELECT VERSION() AS v')->fetch();
    return $row['v'] ?? null;
});
diag_step($out, 'table_exists_before', function () use ($pdo) {
    return $pdo->query("SHOW TABLES LIKE 'testimonials'")->fetch() !== false;
});
diag_step($out, 'ensure_testimonials_table', function () use ($pdo) {
    ensure_testimonials_table($pdo);
    return 'done';
});
diag_step($out, 'table_exists_after', function () use ($pdo) {
    return $pdo->query("SHOW TABLES LIKE 'testimonials'")->fetch() !== false;
});
diag_step($out, 'has_column_product', function () use ($pdo) {
    return testimonials_has_column($pdo, 'product');
});
diag_step($out, 'show_columns_placeholder', function () use ($pdo) {
    $st = $pdo->prepare('SHOW COLUMNS FROM testimonials LIKE ?');
    $st->execute(['product']);
    return $st->fetch() !== false;
});
diag_step($out, 'show_columns_literal', function () use ($pdo) {
    return $pdo->query("SHOW COLUMNS FROM testimonials LIKE 'product'")->fetch() !== false;
});
diag_step($out, 'ensure_testimonials_columns_again', function () use ($pdo) {
    ensure_testimonials_columns($pdo);
    return 'done';
});
diag_step($out, 'ensure_testimonial_images_table_again', function () use ($pdo) {
    ensure_testimonial_images_table($pdo);
    return 'done';
});
diag_step($out, 'ensure_testimonial_comments_table_again', function () use ($pdo) {
    ensure_testimonial_comments_table($pdo);
    return 'done';
});
diag_step($out, 'orders_has_delivered_at', function () use ($pdo) {
    return orders_has_delivered_at($pdo);
});
diag_step($out, 'testimonials_select', function () use ($pdo) {
    $deliveredSel = orders_has_delivered_at($pdo) ? 'o.delivered_at' : 'NULL AS delivered_at';
    $sql = "SELECT t.id, t.order_code, t.customer_name, t.rating, t.text, t.product, t.product_type, t.helpful_count, t.created_at, o.status AS o_status, $deliveredSel FROM testimonials t LEFT JOIN orders o ON o.code = t.order_code WHERE t.status = 'approved' ORDER BY t.created_at DESC, t.id DESC LIMIT 100";
    $st = $pdo->prepare($sql);
    $st->execute([]);
    return count($st->fetchAll());
});

json($out);
