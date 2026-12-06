<?php
declare(strict_types=1);
// Notificações de pagamento dos planos personalizados. Autenticadas, deduplicadas e sempre conferidas
// por consulta ao provedor: o status enviado no corpo nunca é usado diretamente.
ini_set('display_errors','0'); date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex');
require dirname(__DIR__,2).'/server/app/Core.php';
require dirname(__DIR__,2).'/server/app/MercadoPago.php';
require dirname(__DIR__,2).'/server/app/Plans.php';
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') VC\fail(405,'Método não permitido.');
    $provider=(string)($_GET['provider']??'');
    if ($provider!==VC\planProviderName() || !VC\planProviderAvailable()) VC\fail(404,'Provedor não habilitado.');
    $raw=(string)file_get_contents('php://input',false,null,0,65536);
    if ($provider==='sandbox') {
        $sig=(string)($_SERVER['HTTP_X_VORTEXIS_SIGNATURE']??''); $parts=[];
        foreach (explode(',',$sig) as $p) { $kv=explode('=',trim($p),2); if (count($kv)===2) $parts[$kv[0]]=$kv[1]; }
        $ts=$parts['t']??''; $v1=$parts['v1']??'';
        if (!ctype_digit($ts) || abs(time()-(int)$ts)>300 || !preg_match('/^[a-f0-9]{64}$/D',$v1) || !hash_equals(VC\planSandboxSignature($raw,(int)$ts),$v1)) VC\fail(401,'Notificação não autenticada.');
        $data=json_decode($raw,true); if (!is_array($data)) VC\fail(400,'Notificação inválida.');
        $result=VC\planWebhook('sandbox',(string)($data['id']??''),(string)($data['type']??''),(string)($data['data']['id']??''));
    } else {
        $ids=[]; foreach (explode('&',$_SERVER['QUERY_STRING']??'') as $part) { [$k,$v]=array_pad(explode('=',$part,2),2,''); if (urldecode($k)==='data.id') $ids[]=urldecode($v); }
        $id=count($ids)===1?$ids[0]:'';
        if (!VC\mpVerifySignature($id,$_SERVER['HTTP_X_SIGNATURE']??'',$_SERVER['HTTP_X_REQUEST_ID']??'',VC\billingConfig()['webhook_secret'])) VC\fail(401,'Notificação não autenticada.');
        $data=json_decode($raw,true); if (!is_array($data) || (string)($data['data']['id']??'')!==$id) VC\fail(400,'Notificação inconsistente.');
        $result=VC\planWebhook('mercadopago',(string)($data['id']??$_SERVER['HTTP_X_REQUEST_ID']??''),(string)($data['type']??''),$id);
    }
    echo VC\json(['ok'=>true]+$result);
} catch (VC\ApiError $e) { http_response_code($e->status); echo VC\json(['ok'=>false,'code'=>$e->slug]); }
catch (Throwable $e) { error_log('VC plans webhook: '.get_class($e)); http_response_code(503); echo '{"ok":false}'; }
