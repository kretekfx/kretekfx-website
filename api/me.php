<?php
/** GET -> data akun yang sedang login (atau null bila belum login). */
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_method('GET');
$customer = current_customer();
json(['ok' => true, 'customer' => $customer ? public_customer($customer) : null]);
