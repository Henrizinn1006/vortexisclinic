<?php
declare(strict_types=1);
// Cron dos planos personalizados (CLI). Hostinger: uma vez por hora
//   php /home/USUARIO/domains/SEU_DOMINIO/vortexisclinic2.0/scripts/plans-cron.php
// Expira orçamentos, gera faturas de renovação (sem cobrar nada: o titular paga pelo link), aplica mudanças
// agendadas no início do próximo ciclo, marca inadimplência e expira assinaturas canceladas ou não pagas. Idempotente.
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
date_default_timezone_set('UTC');
require dirname(__DIR__).'/server/app/Core.php';
require dirname(__DIR__).'/server/app/Plans.php';
echo json_encode(VC\planCron()+['at'=>gmdate('c')]),PHP_EOL;
