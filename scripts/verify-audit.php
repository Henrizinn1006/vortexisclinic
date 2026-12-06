<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if(isset($argv[1]))define('VC_CONFIG_PATH',realpath($argv[1])?:throw new RuntimeException('Configuração inválida.'));
require dirname(__DIR__).'/server/app/Core.php';
$heads=[];$count=0;$key=base64_decode(VC\config()['audit_key'],true);
foreach(VC\rows('SELECT * FROM audit_logs ORDER BY id')as$r){
    $tenant=$r['tenant_id']===null?null:(int)$r['tenant_id'];$group=$tenant??'platform';$previous=$heads[$group]??'';
    $payload=['tenant_id'=>$tenant,'actor_id'=>$r['actor_id']===null?null:(int)$r['actor_id'],'action'=>$r['action'],'resource_type'=>$r['resource_type'],'resource_id'=>$r['resource_id']===null?null:(int)$r['resource_id'],'details'=>$r['details'],'previous_hash'=>$previous,'created_at'=>$r['created_at']];
    if(!hash_equals($previous,$r['previous_hash'])||!hash_equals(hash_hmac('sha256',VC\json($payload),$key),$r['entry_hash']))throw new RuntimeException('Cadeia inválida na entrada '.$r['id']);
    $heads[$group]=$r['entry_hash'];$count++;
}
foreach(VC\rows('SELECT id,last_audit_hash FROM tenants')as$t)if(!hash_equals($heads[(int)$t['id']]??'',$t['last_audit_hash']))throw new RuntimeException('Cabeça da cadeia de conta inválida.');
if(!hash_equals($heads['platform']??'',(string)VC\scalar('SELECT last_audit_hash FROM platform_state WHERE id=1')))throw new RuntimeException('Cabeça da cadeia da plataforma inválida.');
echo "Auditoria verificada: $count entradas.\n";
