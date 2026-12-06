<?php
declare(strict_types=1);
// Cron do Vortexis Vet (CLI). Hostinger: uma vez por hora
//   php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/vet-cron.php
// Para cada ambiente Vet ativo: gera a fila de lembretes (vacinas/preventivos previstos e horários, sem envio automático)
// e marca como vencidos os orçamentos enviados fora da validade. As mesmas rotinas também rodam quando a equipe abre
// as telas; o cron só mantém os alertas em dia. Idempotente: lembretes são deduplicados e cada ambiente roda em transação própria.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
date_default_timezone_set('UTC');
require dirname(__DIR__).'/server/vet/Core.php';
require dirname(__DIR__).'/server/vet/Preventive.php';
require dirname(__DIR__).'/server/vet/Quotes.php';

$out=['tenants'=>0,'reminders'=>0,'errors'=>0];
foreach (VC\rows("SELECT id,name,timezone FROM tenants WHERE product='vet' AND status='active' ORDER BY id") as $tn) {
    $c=['id'=>null,'tenant_id'=>(int)$tn['id'],'tenant'=>['tenant_name'=>$tn['name'],'timezone'=>$tn['timezone']]];
    try {
        $out['reminders']+=VC\tx($c['tenant_id'],function() use($c) { $n=VC\VT\remindersSync($c); VC\VT\quotesExpire($c); return $n; });
        $out['tenants']++;
    } catch (Throwable $e) { $out['errors']++; error_log('vet-cron tenant '.$tn['id'].': '.$e->getMessage()); }
}
echo json_encode($out+['at'=>gmdate('c')]),PHP_EOL;
