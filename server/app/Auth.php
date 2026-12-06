<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/PlatformContent.php';

function authLimit(string $kind,string $identity,int $limit=8): void {
    $key=hash_hmac('sha256',$kind.'|'.$identity,base64_decode(config()['rate_limit_key'],true));
    $blocked=tx(null,function() use($key,$limit){
        query('DELETE FROM auth_limits WHERE expires_at<?',[now()]);
        query('INSERT IGNORE INTO auth_limits(bucket,attempts,expires_at) VALUES (?,0,?)',[$key,gmdate('Y-m-d H:i:s',time()+900)]);
        $item=row('SELECT * FROM auth_limits WHERE bucket=? FOR UPDATE',[$key]);
        if ((int)$item['attempts'] >= $limit) return true;
        query('UPDATE auth_limits SET attempts=attempts+1 WHERE bucket=?',[$key]); return false;
    });
    if ($blocked) { header('Retry-After: 900'); fail(429,'Muitas tentativas. Aguarde 15 minutos e tente novamente.','rate_limit'); }
}
function passwordValue(array $data): string {
    $password=$data['password']??'';
    if (!is_string($password) || strlen($password)<12 || strlen($password)>72) fail(422,'Use uma senha de 12 a 72 caracteres.','validation',['password'=>'Use pelo menos 12 caracteres.']); return $password;
}
function passwordHash(string $password): string { return password_hash($password,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT); }
function createLogin(array $user,?int $tenant): void {
    if (!empty($_SESSION['token'])) query('UPDATE user_sessions SET revoked_at=? WHERE id=?',[now(),hash('sha256',$_SESSION['token'])]);
    session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); $_SESSION['token']=bin2hex(random_bytes(32));
    insert('user_sessions',['id'=>hash('sha256',$_SESSION['token']),'user_id'=>(int)$user['id'],'tenant_id'=>$tenant,'created_at'=>now(),'last_seen_at'=>now(),'reauthenticated_at'=>now(),'expires_at'=>gmdate('Y-m-d H:i:s',time()+(int)config()['session_hours']*3600)]);
}
function authRoute(string $route,string $method): mixed {
    if ($route==='auth/session' && $method==='GET') return ['csrf'=>$_SESSION['csrf'],'registration_enabled'=>platformRegistrationEnabled(),'environment'=>config()['environment']];
    if ($route==='auth/register' && $method==='POST') {
        if (!platformRegistrationEnabled()) fail(403,'O cadastro público está desativado. Entre em contato com a VortexisClinic.');
        platformSystemGuard(true);
        authLimit('register',$_SERVER['REMOTE_ADDR']??'',4); $d=body(); $name=text($d,'name',2,100); $email=strtolower(text($d,'email',3,254)); $workspace=text($d,'workspace',2,120); $password=passwordValue($d);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail válido.');
        $id=tx(null,function() use($name,$email,$workspace,$password){
            if (scalar('SELECT id FROM users WHERE email=?',[$email])) fail(409,'Não foi possível criar a conta com estes dados.');
            $user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password)]);
            $tenant=insert('tenants',['name'=>$workspace,'owner_user_id'=>$user,'timezone'=>config()['timezone']]);
            insert('tenant_users',['tenant_id'=>$tenant,'user_id'=>$user,'role_id'=>'therapist']);
            audit('account.created','tenant',$tenant,[],['id'=>$user,'tenant_id'=>$tenant]); return ['user'=>$user,'tenant'=>$tenant];
        });
        createLogin(['id'=>$id['user']],$id['tenant']); return ['csrf'=>$_SESSION['csrf']];
    }
    if ($route==='auth/login' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); $password=$d['password']??'';
        authLimit('login-ip',$_SERVER['REMOTE_ADDR']??'',30); authLimit('login-account',$email,8);
        $user=row('SELECT * FROM users WHERE email=?',[$email]);
        $hash=$user['password_hash']??'$2y$12$Y8xFSXWVeH9hYViZ4Zu7IO5OoMo7eHbVnVHSw5N0e0VxHvB2GgT.q';
        if (!is_string($password) || !password_verify($password,$hash) || !$user || !$user['active']) fail(401,'E-mail ou senha inválidos.','invalid_credentials');
        $member=row('SELECT tu.tenant_id,t.status FROM tenant_users tu JOIN tenants t ON t.id=tu.tenant_id WHERE tu.user_id=? AND tu.active=1',[$user['id']]);
        if ($member && $member['status']!=='active') $member=null;
        // Login central: contas somente de outros produtos (lista em Products.php) entram sem ambiente Therapy.
        $otherProduct=!$member && hasSuiteMembership((int)$user['id'],true);
        // Titular de plano personalizado (ou conta criada em "Monte seu plano" ainda sem ambientes) entra só na área de planos.
        if (!$member && !$otherProduct) { require_once __DIR__.'/Entitlements.php'; $otherProduct=planAccountAllowed((int)$user['id']); }
        if ($user['platform_role']!=='platform_admin' && !$member && !$otherProduct) fail(403,'O acesso a esta conta está desativado.');
        if (($d['area']??'')==='admin' && $user['platform_role']!=='platform_admin') fail(403,'Esta conta não possui acesso administrativo.','forbidden');
        // Administradores abrem a central por padrão, mesmo se criaram um consultório antes do convite.
        $tenant=!$member || ($user['platform_role']==='platform_admin' && ($d['area']??'')!=='clinic')?null:(int)$member['tenant_id'];
        createLogin($user,$tenant); tx($tenant,fn()=>audit('auth.login','user',(int)$user['id'],[],['id'=>(int)$user['id'],'tenant_id'=>$tenant])); return ['csrf'=>$_SESSION['csrf']];
    }
    if (in_array($route,['auth/admin-invite-info','auth/admin-invite-accept'],true) && $method==='POST') { require_once __DIR__.'/Admin.php'; return adminInviteRoute($route); }
    $c=context(true);
    if ($route==='auth/clinic-workspace' && $method==='POST') {
        context();
        if ($c['platform_role']!=='platform_admin') fail(403,'Acesso exclusivo à administração.','forbidden');
        $tenant=tx(null,function() use($c) {
            query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');
            $existing=row("SELECT id,status FROM tenants WHERE owner_user_id=? AND product='therapy' ORDER BY id LIMIT 1",[$c['id']]);
            if ($existing) {
                if ($existing['status']!=='active' || !scalar("SELECT user_id FROM tenant_users WHERE tenant_id=? AND user_id=? AND active=1 AND role_id='therapist'",[$existing['id'],$c['id']])) fail(403,'O acesso a este ambiente está desativado.');
                return (int)$existing['id'];
            }
            $id=insert('tenants',['name'=>'Ambiente de '.mb_substr($c['name'],0,100),'owner_user_id'=>$c['id'],'timezone'=>config()['timezone']]);
            insert('tenant_users',['tenant_id'=>$id,'user_id'=>$c['id'],'role_id'=>'therapist']);
            audit('admin.workspace_created','tenant',$id,[],['id'=>$c['id'],'tenant_id'=>null]);
            return $id;
        });
        return ['tenant_id'=>$tenant];
    }
    if ($route==='auth/me' && $method==='GET') {
        $professionals=[];
        if ($c['tenant_id'] && $c['scope']) $professionals=rows('SELECT u.id,u.name FROM users u JOIN tenant_users tu ON tu.user_id=u.id WHERE tu.tenant_id=? AND tu.active=1 AND u.id IN ('.implode(',',array_fill(0,count($c['scope']),'?')).')',array_merge([$c['tenant_id']],$c['scope']));
        return ['id'=>$c['id'],'name'=>$c['name'],'email'=>$c['email'],'role'=>$c['role'],'is_platform_admin'=>$c['platform_role']==='platform_admin','permissions'=>$c['permissions'],'must_change_password'=>(bool)$c['must_change_password'],'tenant'=>$c['tenant']?['id'=>$c['tenant_id'],'name'=>$c['tenant']['name'],'timezone'=>$c['tenant']['timezone'],'is_owner'=>(int)$c['tenant']['owner_user_id']===$c['id']]:null,'professionals'=>$professionals,'billing'=>$c['tenant_id']?billingAccess($c['tenant_id']):null,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='auth/logout' && $method==='POST') { query('UPDATE user_sessions SET revoked_at=? WHERE id=?',[now(),$c['session_id']]); $_SESSION=[]; session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['csrf'=>$_SESSION['csrf']]; }
    if ($route==='auth/reauth' && $method==='POST') {
        $d=body(); authLimit('reauth',(string)$c['id'],8);
        if (!is_string($d['password']??null) || !password_verify($d['password'],$c['password_hash'])) fail(401,'Senha inválida.','reauth_failed');
        query('UPDATE user_sessions SET reauthenticated_at=? WHERE id=?',[now(),$c['session_id']]); return ['confirmed'=>true];
    }
    if ($route==='auth/password' && $method==='POST') {
        $d=body(); authLimit('password',(string)$c['id'],8);
        if (!is_string($d['current_password']??null) || !password_verify($d['current_password'],$c['password_hash'])) fail(401,'Senha atual inválida.'); $new=passwordValue($d);
        if (password_verify($new,$c['password_hash'])) fail(422,'Escolha uma senha diferente da atual.');
        tx($c['tenant_id'],function() use($c,$new){ query('UPDATE users SET password_hash=?,must_change_password=0,updated_at=? WHERE id=?',[passwordHash($new),now(),$c['id']]); query('UPDATE user_sessions SET revoked_at=? WHERE user_id=?',[now(),$c['id']]); audit('auth.password_changed','user',$c['id']); });
        createLogin($c,$c['tenant_id']); return ['csrf'=>$_SESSION['csrf']];
    }
    fail(404,'Operação não encontrada.','not_found');
}
