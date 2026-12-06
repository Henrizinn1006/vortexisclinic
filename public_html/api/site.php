<?php
declare(strict_types=1);
ini_set('display_errors','0');date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
require dirname(__DIR__,2).'/server/app/Core.php';
require dirname(__DIR__,2).'/server/app/PlatformContent.php';
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='GET') VC\fail(405,'Método não permitido.');
    $preview=isset($_GET['preview']);$page=null;
    if ($preview) { VC\sessionInit();VC\permit('platform');$page=VC\choice($_GET['preview'],['home','therapists']); }
    echo VC\json(['ok'=>true,'data'=>VC\publicSite($preview,$page)]);
} catch (VC\ApiError $e) { http_response_code($e->status);echo VC\json(['ok'=>false,'error'=>['message'=>$e->getMessage()]]); }
catch (Throwable $e) { http_response_code(503);echo '{"ok":false}'; }
