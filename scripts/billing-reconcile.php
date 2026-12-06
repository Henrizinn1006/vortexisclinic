<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/server/app/Core.php';
require dirname(__DIR__).'/server/app/MercadoPago.php';
if (!VC\billingReady()) { fwrite(STDERR,"Configure billing.php e homologue as credenciais antes de conciliar.\n"); exit(1); }
// Inclui canceladas: o pagamento anterior pode sofrer reembolso ou contestação.
$last='';$failed=0;$count=0;
do {
    $batch=VC\rows('SELECT * FROM billing_orders WHERE id>? ORDER BY id LIMIT 100',[$last]);
    foreach ($batch as $order) {
        $last=$order['id'];
        try { VC\billingSyncOrder($order); $count++; }
        catch (Throwable $e) { $failed++; fwrite(STDERR,'Falha na ordem '.$order['id'].': '.get_class($e)."\n"); }
    }
} while (count($batch)===100);
echo "$count cobranças conciliadas; $failed falhas.\n"; exit($failed?1:0);
