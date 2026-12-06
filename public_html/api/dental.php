<?php
declare(strict_types=1);
// API JSON do Vortexis Dental. Mesma sessão, CSRF e banco do ecossistema Vortexis Clinic.
ini_set('display_errors','0');
date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private'); header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
$requestId=bin2hex(random_bytes(8)); header('X-Request-ID: '.$requestId);
require dirname(__DIR__,2).'/server/dental/Core.php';
try {
    VC\sessionInit();
    $route=trim((string)($_GET['r']??''),'/'); $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) VC\fail(405,'Método não permitido.');
    if ($method==='POST') VC\csrf();
    if (!preg_match('#^[a-z0-9/_-]{1,120}$#D',$route)) VC\fail(404,'Operação não encontrada.','not_found');
    $module=explode('/',$route)[0];
    // módulo => [arquivo, função]
    $routes=['me'=>'Account','workspaces'=>'Account','account'=>'Account','team'=>'Account','settings'=>'Account','subscription'=>'Account',
        'patients'=>'Patients','consents'=>'Patients','units'=>'Schedule','resources'=>'Schedule','procedures'=>'Schedule','hours'=>'Schedule','appointments'=>'Schedule',
        'finance'=>'Finance','commissions'=>'Finance','insurers'=>'Insurance','insurance'=>'Insurance',
        'records'=>'Clinical','record'=>'Clinical','anamnesis'=>'Clinical','ortho-events'=>'Clinical','charts'=>'Chart',
        'plans'=>'Treatment','plan-items'=>'Treatment','quotes'=>'Treatment','inventory'=>'Inventory',
        'attachments'=>'Documents','documents'=>'Documents','portal-accounts'=>'Portal','dashboard'=>'Reports','reports'=>'Reports','alerts'=>'Reports'];
    $file=$routes[$module]??null; $handler=$file?lcfirst($file).'Route':null;
    if (preg_match('#^patients/\d+/alerts$#',$route)) [$file,$handler]=['Clinical','clinicalRoute'];
    if (preg_match('#^patients/\d+/portal(/invite)?$#',$route) || $module==='portal-accounts') [$file,$handler]=['Portal','portalStaffRoute'];
    if ($module==='portal') {
        // Portal do paciente: autenticação própria, sem sessão da equipe.
        require_once dirname(__DIR__,2).'/server/dental/Portal.php';
        echo VC\json(['ok'=>true,'data'=>VC\DT\portalRoute($route,$method)]); exit;
    }
    if (!$file) VC\fail(404,'Operação não encontrada.','not_found');
    if (!in_array($module,['me','workspaces','account','subscription'],true)) {
        $c=VC\DT\ctx(); VC\DT\systemGuard($c);
        if (!($module==='settings' && $method==='GET')) VC\DT\guard($c,$method);
    }
    require_once dirname(__DIR__,2).'/server/dental/'.$file.'.php';
    $handler='VC\\DT\\'.$handler;
    $result=$handler($route,$method);
    echo VC\json(['ok'=>true,'data'=>$result]);
} catch (VC\ApiError $error) {
    http_response_code($error->status); echo json_encode(['ok'=>false,'error'=>['code'=>$error->slug,'message'=>$error->getMessage(),'fields'=>$error->fields]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    try { if (VC\db()->inTransaction()) VC\db()->rollBack(); } catch (Throwable) {}
    $duplicate=$error instanceof PDOException && $error->getCode()==='23000';
    http_response_code($duplicate?409:503);
    error_log('VC dental request '.$requestId.' failed: '.get_class($error).' '.($error instanceof PDOException?$error->getCode():''));
    echo json_encode(['ok'=>false,'error'=>['code'=>$duplicate?'conflict':'server_error','message'=>$duplicate?'A operação conflita com um registro existente.':'Não foi possível concluir agora. Seus dados não foram descartados. Tente novamente.','request_id'=>$requestId]],JSON_UNESCAPED_UNICODE);
}
