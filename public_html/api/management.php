<?php
declare(strict_types=1);
// API JSON do Vortexis Management. Mesma sessão, CSRF e banco do ecossistema Vortexis Clinic.
ini_set('display_errors','0');
date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private'); header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
$requestId=bin2hex(random_bytes(8)); header('X-Request-ID: '.$requestId);
require dirname(__DIR__,2).'/server/management/Core.php';
try {
    VC\sessionInit();
    $route=trim((string)($_GET['r']??''),'/'); $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) VC\fail(405,'Método não permitido.');
    if ($method==='POST') VC\csrf();
    if (!preg_match('#^[a-z0-9/_-]{1,120}$#D',$route)) VC\fail(404,'Operação não encontrada.','not_found');
    $module=explode('/',$route)[0];
    // módulo => [arquivo, função]. O Management não tem rotas clínicas nem portal de paciente.
    $routes=['me'=>['Account','accountRoute'],'workspaces'=>['Account','accountRoute'],'account'=>['Account','accountRoute'],'subscription'=>['Account','accountRoute'],
        'team'=>['Account','teamRoute'],'settings'=>['Account','settingsRoute'],
        'units'=>['Catalog','catalogRoute'],'professionals'=>['Catalog','catalogRoute'],'holidays'=>['Catalog','catalogRoute'],'specialties'=>['Catalog','catalogRoute'],'services'=>['Catalog','catalogRoute'],
        'insurers'=>['Catalog','catalogRoute'],'prices'=>['Catalog','catalogRoute'],'resources'=>['Catalog','catalogRoute'],
        'patients'=>['Patients','patientsRoute'],
        'appointments'=>['Schedule','scheduleRoute'],'reception'=>['Schedule','scheduleRoute'],'availability'=>['Schedule','scheduleRoute'],'waitlist'=>['Schedule','scheduleRoute'],'referrals'=>['Schedule','scheduleRoute'],
        'integrations'=>['Integrations','integrationsRoute'],'finance'=>['Finance','financeRoute'],'payouts'=>['Payouts','payoutsRoute'],'stock'=>['Stock','stockRoute'],
        'dashboard'=>['Reports','reportsRoute'],'alerts'=>['Reports','reportsRoute'],'reports'=>['Reports','reportsRoute'],'notifications'=>['Notifications','notificationsRoute']];
    [$file,$handler]=$routes[$module]??[null,null];
    if (!$file) VC\fail(404,'Operação não encontrada.','not_found');
    if (!in_array($module,['me','workspaces','account','subscription'],true)) {
        $c=VC\MG\ctx(); VC\MG\systemGuard($c);
        if (!($module==='settings' && $method==='GET')) VC\MG\guard($c,$method);
    }
    require_once dirname(__DIR__,2).'/server/management/'.$file.'.php';
    $handler='VC\\MG\\'.$handler;
    $result=$handler($route,$method);
    echo VC\json(['ok'=>true,'data'=>$result]);
} catch (VC\ApiError $error) {
    http_response_code($error->status); echo json_encode(['ok'=>false,'error'=>['code'=>$error->slug,'message'=>$error->getMessage(),'fields'=>$error->fields]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    try { if (VC\db()->inTransaction()) VC\db()->rollBack(); } catch (Throwable) {}
    $duplicate=$error instanceof PDOException && $error->getCode()==='23000';
    http_response_code($duplicate?409:503);
    error_log('VC management request '.$requestId.' failed: '.get_class($error).' '.($error instanceof PDOException?$error->getCode():''));
    echo json_encode(['ok'=>false,'error'=>['code'=>$duplicate?'conflict':'server_error','message'=>$duplicate?'A operação conflita com um registro existente.':'Não foi possível concluir agora. Seus dados não foram descartados. Tente novamente.','request_id'=>$requestId]],JSON_UNESCAPED_UNICODE);
}
