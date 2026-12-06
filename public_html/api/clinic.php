<?php
declare(strict_types=1);
ini_set('display_errors','0');
date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private'); header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
$requestId=bin2hex(random_bytes(8)); header('X-Request-ID: '.$requestId);
require dirname(__DIR__,2).'/server/app/Core.php';
try {
    VC\sessionInit();
    $route=trim((string)($_GET['r']??''),'/'); $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) VC\fail(405,'Método não permitido.');
    if ($method==='POST') VC\csrf();
    $module=explode('/',$route)[0];
    require_once dirname(__DIR__,2).'/server/app/Billing.php';
    if (!in_array($module,['auth','billing','platform','admin','plans'],true)) { VC\platformSystemGuard(); VC\billingGuard(); }
    $routes=['plans'=>'Plans','auth'=>'Auth','admin'=>'Admin','billing'=>'Billing','patients'=>'Patients','search'=>'Patients','appointments'=>'Appointments','finance'=>'Finance','records'=>'Records','notes'=>'Notes','documents'=>'Documents','dashboard'=>'Reports','reports'=>'Reports','settings'=>'Settings','platform'=>'Settings'];
    if (!isset($routes[$module])) VC\fail(404,'Operação não encontrada.','not_found');
    require_once dirname(__DIR__,2).'/server/app/'.$routes[$module].'.php';
    $handler='VC\\'.lcfirst($routes[$module]).'Route';
    $result=$handler($route,$method);
    echo VC\json(['ok'=>true,'data'=>$result]);
} catch (VC\ApiError $error) {
    http_response_code($error->status); echo json_encode(['ok'=>false,'error'=>['code'=>$error->slug,'message'=>$error->getMessage(),'fields'=>$error->fields]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $duplicate=$error instanceof PDOException && $error->getCode()==='23000';
    http_response_code($duplicate?409:503);
    error_log('VC request '.$requestId.' failed: '.get_class($error));
    echo json_encode(['ok'=>false,'error'=>['code'=>$duplicate?'conflict':'server_error','message'=>$duplicate?'A operação conflita com um registro existente.':'Não foi possível concluir agora. Seus dados não foram descartados. Tente novamente.','request_id'=>$requestId]],JSON_UNESCAPED_UNICODE);
}
