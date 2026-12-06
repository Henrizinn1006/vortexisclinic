<?php
declare(strict_types=1);
// API JSON do Vortexis Medical. Mesma sessão, CSRF e banco do ecossistema Vortexis Clinic.
ini_set('display_errors','0');
date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private'); header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
$requestId=bin2hex(random_bytes(8)); header('X-Request-ID: '.$requestId);
require dirname(__DIR__,2).'/server/medical/Core.php';
try {
    VC\sessionInit();
    $route=trim((string)($_GET['r']??''),'/'); $method=$_SERVER['REQUEST_METHOD'];
    if (!in_array($method,['GET','POST'],true)) VC\fail(405,'Método não permitido.');
    if ($method==='POST') VC\csrf();
    if (!preg_match('#^[a-z0-9/_-]{1,120}$#D',$route)) VC\fail(404,'Operação não encontrada.','not_found');
    $module=explode('/',$route)[0];
    // módulo => arquivo. Rotas clínicas validam relação assistencial e segundo fator dentro de cada operação.
    $routes=['me'=>'Account','workspaces'=>'Account','account'=>'Account','team'=>'Account','settings'=>'Account','subscription'=>'Account',
        'patients'=>'Patients','consents'=>'Patients','guardians'=>'Patients','guardian-links'=>'Patients',
        'units'=>'Schedule','services'=>'Schedule','hours'=>'Schedule','appointments'=>'Schedule','holidays'=>'Schedule','waitlist'=>'Schedule','reception'=>'Schedule',
        'resources'=>'Resources','reservations'=>'Resources','packages'=>'Packages','finance'=>'Finance','commissions'=>'Finance','insurers'=>'Insurance','guides'=>'Insurance',
        'records'=>'Clinical','record'=>'Clinical','anamnesis'=>'Clinical','encounters'=>'Encounters','allergies'=>'Encounters','medications'=>'Encounters','vitals'=>'Encounters','codes'=>'Encounters','catalogs'=>'Encounters',
        'exams'=>'Exams','attachments'=>'Documents','documents'=>'Documents','portal-accounts'=>'Portal','portal-returns'=>'Portal','dashboard'=>'Reports','reports'=>'Reports','alerts'=>'Reports'];
    $file=$routes[$module]??null; $handler=$file?lcfirst($file).'Route':null;
    if (preg_match('#^patients/\d+/alerts$#',$route,$mm)) [$file,$handler]=['Clinical','clinicalRoute'];
    if (preg_match('#^patients/\d+/portal(/invite)?$#',$route) || in_array($module,['portal-accounts','portal-returns'],true)) [$file,$handler]=['Portal','portalStaffRoute'];
    if ($module==='portal') {
        // Portal do paciente: autenticação própria, sem sessão da equipe.
        require_once dirname(__DIR__,2).'/server/medical/Portal.php';
        echo VC\json(['ok'=>true,'data'=>VC\MD\portalRoute($route,$method)]); exit;
    }
    if (!$file) VC\fail(404,'Operação não encontrada.','not_found');
    if (!in_array($module,['me','workspaces','account','subscription'],true)) {
        $c=VC\MD\ctx(); VC\MD\systemGuard($c);
        // Segundo fator obrigatório (gestores, médicos e auditores) antes de qualquer dado do ambiente.
        if (!$c['mfa_ok'] && $module!=='subscription') VC\fail(428,'Confirme o segundo fator de autenticação para continuar.','mfa_required');
        if (!($module==='settings' && $method==='GET')) VC\MD\guard($c,$method);
    }
    require_once dirname(__DIR__,2).'/server/medical/'.$file.'.php';
    $handler='VC\\MD\\'.$handler;
    $result=$handler($route,$method);
    echo VC\json(['ok'=>true,'data'=>$result]);
} catch (VC\ApiError $error) {
    http_response_code($error->status); echo json_encode(['ok'=>false,'error'=>['code'=>$error->slug,'message'=>$error->getMessage(),'fields'=>$error->fields]],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    try { if (VC\db()->inTransaction()) VC\db()->rollBack(); } catch (Throwable) {}
    $duplicate=$error instanceof PDOException && $error->getCode()==='23000';
    http_response_code($duplicate?409:503);
    error_log('VC medical request '.$requestId.' failed: '.get_class($error).' '.($error instanceof PDOException?$error->getCode():''));
    echo json_encode(['ok'=>false,'error'=>['code'=>$duplicate?'conflict':'server_error','message'=>$duplicate?'A operação conflita com um registro existente.':'Não foi possível concluir agora. Seus dados não foram descartados. Tente novamente.','request_id'=>$requestId]],JSON_UNESCAPED_UNICODE);
}
