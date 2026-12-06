<?php
declare(strict_types=1);
ini_set('display_errors','0'); date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
require dirname(__DIR__,2).'/server/app/Core.php';
require dirname(__DIR__,2).'/server/app/MercadoPago.php';
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') VC\fail(405,'Método não permitido.');
    // PHP transforma data.id em data_id: leia a query original para evitar ambiguidades.
    $ids=[]; foreach (explode('&',$_SERVER['QUERY_STRING']??'') as $part) {
        [$key,$value]=array_pad(explode('=',$part,2),2,''); if (urldecode($key)==='data.id') $ids[]=urldecode($value);
    }
    $id=count($ids)===1?$ids[0]:'';
    if (!VC\mpVerifySignature($id,$_SERVER['HTTP_X_SIGNATURE']??'',$_SERVER['HTTP_X_REQUEST_ID']??'',VC\billingConfig()['webhook_secret'])) VC\fail(401,'Notificação não autenticada.');
    $data=VC\body();
    if ((string)($data['data']['id']??'')!==$id) VC\fail(400,'Notificação inconsistente.');
    VC\billingWebhook($id,(string)($data['type']??''));
    echo '{"ok":true}';
} catch (VC\ApiError $e) { http_response_code($e->status); echo VC\json(['ok'=>false,'code'=>$e->slug]); }
catch (Throwable $e) { error_log('VC billing webhook: '.get_class($e)); http_response_code(503); echo '{"ok":false}'; }
