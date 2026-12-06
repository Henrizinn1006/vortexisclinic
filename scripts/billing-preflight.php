<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/server/app/Core.php';
require dirname(__DIR__).'/server/app/Billing.php';
$c=VC\billingConfig();$errors=[];
if(!VC\billingReady())$errors[]='Pagamentos desativados ou configuração incompleta/incompatível com o ambiente.';
if(!$c['enforce_access'])$errors[]='Controle de acesso pago ainda está em preparação (enforce_access=false).';
if(!filter_var(ini_get('allow_url_fopen'),FILTER_VALIDATE_BOOLEAN)||!extension_loaded('openssl'))$errors[]='HTTPS de saída requer allow_url_fopen e OpenSSL.';
try{VC\billingPlan('monthly');VC\billingPlan('annual');if(!VC\scalar("SELECT version FROM schema_migrations WHERE version='004_billing_event_precision.sql'"))$errors[]='Aplique todas as migrations antes de ativar.';}catch(Throwable){$errors[]='Configuração de planos ou migrations incompletas.';}
if(VC\config()['environment']==='production'&&!$c['live_mode'])$errors[]='Produção configurada para pagamentos de teste.';
foreach($errors as$error)fwrite(STDERR,$error."\n");
if($errors)exit(1);
echo "Configuração de cobrança preenchida. Ainda exige homologação Mercado Pago e teste de entrega de webhooks por HTTPS.\n";
