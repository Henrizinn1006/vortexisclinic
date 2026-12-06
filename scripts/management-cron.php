<?php
declare(strict_types=1);
// Cron do Vortexis Management (CLI). Hostinger: a cada 15 minutos
//   php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/management-cron.php
// Gera lembretes, despesas recorrentes e processa a fila com retentativas. Seguro para rodar em paralelo (SKIP LOCKED).
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
date_default_timezone_set('UTC');
require dirname(__DIR__).'/server/management/Notifications.php';
$r=VC\MG\cronRun();
echo json_encode($r+['at'=>gmdate('c')]),PHP_EOL;
