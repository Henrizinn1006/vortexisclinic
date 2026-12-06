<?php
declare(strict_types=1);
// Conta, ambientes (tenants), equipe, configurações e assinatura do Vortexis Occupational.
namespace VC\OC;

require_once dirname(__DIR__).'/app/Auth.php';
require_once __DIR__.'/Domain.php';
require_once dirname(__DIR__).'/app/Billing.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,tx,audit,authLimit,passwordValue,passwordHash,createLogin,platformRegistrationEnabled};

function workspaceList(int $user): array {
    return rows("SELECT t.id,t.name,t.timezone,t.status AS tenant_status,m.role,m.status,m.is_professional,(t.owner_user_id=?) AS is_owner FROM oc_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.user_id=? AND t.product='occupational' AND m.status IN ('active','invited') ORDER BY t.name",[$user,$user]);
}
function createWorkspace(int $user,string $name,string $timezone): int {
    $id=insert('tenants',['name'=>$name,'owner_user_id'=>$user,'timezone'=>$timezone,'product'=>PRODUCT]);
    insert('oc_memberships',['tenant_id'=>$id,'user_id'=>$user,'role'=>'manager','is_professional'=>1]);
    insert('oc_settings',['tenant_id'=>$id,'settings_json'=>json(settingsDefaults())]);
    audit('oc.workspace.created','tenant',$id,[],['id'=>$user,'tenant_id'=>$id]);
    return $id;
}
function timezoneValue(array $d): string { $tz=text($d,'timezone',0,60)?:config()['timezone']; if (!in_array($tz,\DateTimeZone::listIdentifiers(),true)) fail(422,'Fuso horário inválido.'); return $tz; }
function selectWorkspace(int $user,int $tenant): void {
    $m=membership($tenant,$user);
    if (!$m || $m['tenant_status']!=='active') fail(403,'Você não possui acesso ativo a este ambiente.','forbidden');
    session_regenerate_id(true); $_SESSION['oc_tenant']=$tenant;
}
function meData(): array {
    $c=ctx(false,true);
    $data=['id'=>$c['id'],'name'=>$c['name'],'email'=>$c['email'],'must_change_password'=>$c['must_change_password'],'is_platform_admin'=>$c['platform_role']==='platform_admin','workspaces'=>workspaceList($c['id']),'csrf'=>$_SESSION['csrf'],'tenant'=>null];
    if ($c['tenant_id']) {
        $settings=tenantSettings($c['tenant_id']);
        $data+=['role'=>$c['role'],'role_label'=>ROLES[$c['role']],'is_professional'=>$c['is_professional'],'permissions'=>$c['permissions']];
        $data['tenant']=['id'=>$c['tenant_id'],'name'=>$c['tenant']['tenant_name'],'timezone'=>$c['tenant']['timezone'],'is_owner'=>(int)$c['tenant']['owner_user_id']===$c['id'],'today'=>today($c)];
        $data['access']=access($c['tenant_id']);
        $data['professionals']=rows("SELECT u.id,u.name FROM oc_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='professional' OR m.is_professional=1) ORDER BY u.name",[$c['tenant_id']]);
        $data['rooms']=rows("SELECT id,name,unit_id,capacity FROM oc_resources WHERE tenant_id=? AND kind='room' AND active=1 ORDER BY name",[$c['tenant_id']]);
        $data['equipment']=rows("SELECT id,name,unit_id,maintenance_until FROM oc_resources WHERE tenant_id=? AND kind='equipment' AND active=1 ORDER BY name",[$c['tenant_id']]);
        $data['units']=rows('SELECT id,name FROM oc_units WHERE tenant_id=? AND active=1 ORDER BY name',[$c['tenant_id']]);
        $data['settings']=['reminder_hours'=>$settings['reminder_hours'],'default_return_days'=>$settings['default_return_days'],'telehealth_enabled'=>(bool)$settings['telehealth_enabled'],'portal_enabled'=>(bool)$settings['portal_enabled'],'charge_no_show'=>(bool)$settings['charge_no_show']];
    }
    return $data;
}
function accountRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='account/register' && $method==='POST') {
        if (!platformRegistrationEnabled()) fail(403,'O cadastro público está desativado. Fale com a Vortexis Clinic para receber seu acesso.');
        authLimit('oc-register',$_SERVER['REMOTE_ADDR']??'',4);
        $d=body(); $name=text($d,'name',2,100); $email=strtolower(text($d,'email',3,254)); $workspace=text($d,'workspace',2,120); $password=passwordValue($d);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail válido.');
        $ids=tx(null,function() use($name,$email,$workspace,$password) {
            if (scalar('SELECT id FROM users WHERE email=?',[$email])) fail(409,'Não foi possível criar a conta com estes dados. Se você já usa outro sistema Vortexis, entre com sua conta e crie o ambiente.');
            $user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password)]);
            return ['user'=>$user,'tenant'=>createWorkspace($user,$workspace,config()['timezone'])];
        });
        createLogin(['id'=>$ids['user']],null); $_SESSION['oc_tenant']=$ids['tenant'];
        return ['csrf'=>$_SESSION['csrf']];
    }
    if ($route==='me' && $method==='GET') return meData();
    if ($route==='account/logout' && $method==='POST') {
        if (!empty($_SESSION['token'])) query('UPDATE user_sessions SET revoked_at=? WHERE id=? AND revoked_at IS NULL',[now(),hash('sha256',$_SESSION['token'])]);
        $_SESSION=[]; session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['csrf'=>$_SESSION['csrf']];
    }
    $u=ctx(false,true);
    if ($route==='account/reauth' && $method==='POST') {
        $d=body(); authLimit('reauth',(string)$u['id'],8);
        if (!is_string($d['password']??null) || !password_verify($d['password'],$u['password_hash'])) fail(401,'Senha inválida.','reauth_failed');
        query('UPDATE user_sessions SET reauthenticated_at=? WHERE id=?',[now(),$u['session_id']]); return ['confirmed'=>true];
    }
    if ($route==='account/password' && $method==='POST') {
        $d=body(); authLimit('password',(string)$u['id'],8);
        if (!is_string($d['current_password']??null) || !password_verify($d['current_password'],$u['password_hash'])) fail(401,'Senha atual inválida.');
        $new=passwordValue($d); if (password_verify($new,$u['password_hash'])) fail(422,'Escolha uma senha diferente da atual.');
        $tenant=$_SESSION['oc_tenant']??null;
        tx(null,function() use($u,$new) { query('UPDATE users SET password_hash=?,must_change_password=0,updated_at=? WHERE id=?',[passwordHash($new),now(),$u['id']]); query('UPDATE user_sessions SET revoked_at=? WHERE user_id=?',[now(),$u['id']]); audit('auth.password_changed','user',$u['id'],[],['id'=>$u['id'],'tenant_id'=>null]); });
        createLogin(['id'=>$u['id']],null); if ($tenant) $_SESSION['oc_tenant']=(int)$tenant;
        return ['csrf'=>$_SESSION['csrf']];
    }
    if ($route==='account/profile' && $method==='POST') {
        $name=text(body(),'name',2,100); tx(null,function() use($u,$name){ query('UPDATE users SET name=?,updated_at=? WHERE id=?',[$name,now(),$u['id']]); audit('profile.updated','user',$u['id'],[],['id'=>$u['id'],'tenant_id'=>null]); }); return ['updated'=>true];
    }
    $u=ctx(false);
    if ($route==='workspaces' && $method==='GET') return ['items'=>workspaceList($u['id']),'selected'=>$u['tenant_id']];
    if ($route==='workspaces' && $method==='POST') {
        $d=body(); $name=text($d,'name',2,120); $tz=timezoneValue($d);
        authLimit('oc-workspace',(string)$u['id'],5);
        $id=tx(null,function() use($u,$name,$tz) {
            query('SELECT id FROM users WHERE id=? FOR UPDATE',[$u['id']]);
            if ((int)scalar("SELECT COUNT(*) FROM tenants WHERE owner_user_id=? AND product='occupational'",[$u['id']])>=5) fail(409,'Limite de ambientes próprios atingido. Fale com a Vortexis Clinic.');
            return createWorkspace($u['id'],$name,$tz);
        });
        selectWorkspace($u['id'],$id); return ['id'=>$id,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='workspaces/select' && $method==='POST') { selectWorkspace($u['id'],integer(body()['tenant_id']??0)); return ['selected'=>true,'csrf'=>$_SESSION['csrf']]; }
    if (preg_match('#^workspaces/(\d+)/(accept|decline)$#',$route,$m) && $method==='POST') {
        $tenant=(int)$m[1];
        return tx($tenant,function() use($u,$tenant,$m) {
            $inv=row("SELECT m.status FROM oc_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.tenant_id=? AND m.user_id=? AND t.product='occupational' FOR UPDATE",[$tenant,$u['id']]);
            if (!$inv || $inv['status']!=='invited') fail(404,'Convite não encontrado.');
            query('UPDATE oc_memberships SET status=?,updated_at=? WHERE tenant_id=? AND user_id=?',[$m[2]==='accept'?'active':'inactive',now(),$tenant,$u['id']]);
            audit('oc.team.invite_'.($m[2]==='accept'?'accepted':'declined'),'user',$u['id'],[],['id'=>$u['id'],'tenant_id'=>$tenant]);
            return ['status'=>$m[2]==='accept'?'active':'inactive'];
        });
    }
    if (str_starts_with($route,'subscription')) {
        $c=ctx();
        if ($route==='subscription' && $method==='GET') {
            $controls=productControls();
            return ['access'=>access($c['tenant_id']),'can_manage'=>can($c,'subscription.manage'),
                'plans'=>[['id'=>'monthly','label'=>'Mensal','amount_cents'=>$controls['monthly_cents']],['id'=>'annual','label'=>'Anual','amount_cents'=>$controls['annual_cents']]],
                'grace_days'=>$controls['grace_days'],'readonly_after_expiry'=>$controls['readonly_after_expiry'],'checkout_available'=>false,
                'history'=>can($c,'subscription.manage')?rows("SELECT k.label,k.duration,r.starts_at,r.ends_at,k.revoked_at FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=? ORDER BY r.id DESC LIMIT 20",[$c['tenant_id']]):[]];
        }
        if ($route==='subscription/redeem' && $method==='POST') {
            if (!can($c,'subscription.manage')) fail(403,'Somente gestores podem resgatar tokens.','forbidden');
            $token=text(body(),'token',1,120);
            authLimit('billing-token-user',(string)$c['id'],8); authLimit('billing-token-ip',$_SERVER['REMOTE_ADDR']??'',20);
            $hash=hash('sha256',strtoupper(trim($token)));
            return write($c,function() use($c,$hash) {
                $t=row('SELECT * FROM billing_tokens WHERE token_hash=? FOR UPDATE',[$hash]);
                if (!$t || $t['product']!==PRODUCT || $t['revoked_at'] || ($t['redeem_until'] && $t['redeem_until']<=now())) fail(422,'Token inválido, expirado, revogado ou de outro produto.','invalid_token');
                if (scalar('SELECT id FROM billing_redemptions WHERE token_id=? AND tenant_id=?',[$t['id'],$c['tenant_id']])) return ['redeemed'=>true,'already_redeemed'=>true];
                if ((int)$t['uses']>=(int)$t['max_uses']) fail(422,'Token inválido, expirado, revogado ou de outro produto.','invalid_token');
                $end=$t['duration']==='lifetime'?null:\VC\billingAddMonths(now(),$t['duration']==='monthly'?1:12);
                insert('billing_redemptions',['token_id'=>$t['id'],'tenant_id'=>$c['tenant_id'],'user_id'=>$c['id'],'starts_at'=>now(),'ends_at'=>$end]);
                query('UPDATE billing_tokens SET uses=uses+1 WHERE id=?',[$t['id']]);
                trail($c,'subscription.token_redeemed','billing_token',(int)$t['id'],['duration'=>$t['duration']]);
                return ['redeemed'=>true,'until'=>$end];
            });
        }
        fail(404,'Operação não encontrada.');
    }
    if (str_starts_with($route,'team')) return teamRoute($route,$method);
    if (str_starts_with($route,'settings')) return settingsRoute($route,$method);
    fail(404,'Operação não encontrada.');
}
function memberRow(array $m): array {
    return ['id'=>(int)$m['user_id'],'name'=>$m['name'],'email'=>$m['email'],'role'=>$m['role'],'role_label'=>ROLES[$m['role']],'is_professional'=>(bool)$m['is_professional'],'status'=>$m['status'],
        'professional_registration'=>$m['professional_registration'],'specialty'=>$m['specialty'],'capacity'=>(int)$m['capacity'],'custom_permissions'=>$m['permissions_json']!==null && $m['permissions_json']!=='','permissions'=>effectivePermissions($m),'must_change_password'=>(bool)$m['must_change_password']];
}
function permissionsValue(mixed $value): ?string {
    if ($value===null) return null;
    if (!is_array($value)) fail(422,'Permissões inválidas.');
    foreach ($value as $p) if (!is_string($p) || !isset(PERMISSIONS[$p])) fail(422,'Permissão desconhecida.');
    $list=array_values(array_unique($value)); sort($list); return json($list);
}
function teamRoute(string $route,string $method): mixed {
    $m=[];
    $c=permit('team.manage'); $t=$c['tenant_id'];
    if ($route==='team' && $method==='GET') {
        $items=rows('SELECT m.*,u.name,u.email,u.must_change_password FROM oc_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? ORDER BY m.status,u.name',[$t]);
        return ['items'=>array_map('VC\OC\memberRow',$items),'roles'=>ROLES,'permissions'=>PERMISSIONS,'role_defaults'=>array_map(fn($r)=>roleDefaults($r),array_combine(array_keys(ROLES),array_keys(ROLES)))];
    }
    if ($route==='team' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
        $role=choice($d['role']??'',array_keys(ROLES)); $pro=flag($d,'is_professional')||$role==='professional'; $reg=text($d,'professional_registration',0,80); $spec=text($d,'specialty',0,120);
        $perms=$role==='manager'?null:permissionsValue($d['permissions']??null);
        authLimit('oc-team',(string)$c['id'],40);
        return write($c,function() use($c,$t,$d,$email,$role,$pro,$reg,$perms,$spec) {
            $user=row('SELECT id,active FROM users WHERE email=? FOR UPDATE',[$email]);
            if ($user) {
                $existing=row('SELECT status FROM oc_memberships WHERE tenant_id=? AND user_id=?',[$t,$user['id']]);
                if ($existing && $existing['status']!=='inactive') fail(409,'Esta pessoa já faz parte ou já foi convidada para o ambiente.');
                // Usuário existente: vínculo só vale após aceite explícito dele no seletor de ambientes.
                if ($existing) query("UPDATE oc_memberships SET role=?,is_professional=?,professional_registration=?,permissions_json=?,specialty=?,status='invited',invited_by=?,updated_at=? WHERE tenant_id=? AND user_id=?",[$role,$pro?1:0,$reg,$perms,$spec,$c['id'],now(),$t,$user['id']]);
                else insert('oc_memberships',['tenant_id'=>$t,'user_id'=>$user['id'],'role'=>$role,'is_professional'=>$pro?1:0,'professional_registration'=>$reg,'specialty'=>$spec,'permissions_json'=>$perms,'status'=>'invited','invited_by'=>$c['id']]);
                trail($c,'team.invited','user',(int)$user['id'],['role'=>$role]);
                return ['id'=>(int)$user['id'],'status'=>'invited','message'=>'Convite registrado. A pessoa verá o convite ao entrar e precisa aceitá-lo.'];
            }
            $name=text($d,'name',2,100); $password=passwordValue($d);
            $id=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password),'must_change_password'=>1]);
            insert('oc_memberships',['tenant_id'=>$t,'user_id'=>$id,'role'=>$role,'is_professional'=>$pro?1:0,'professional_registration'=>$reg,'specialty'=>$spec,'permissions_json'=>$perms,'status'=>'active','invited_by'=>$c['id']]);
            trail($c,'team.created','user',$id,['role'=>$role]);
            return ['id'=>$id,'status'=>'active','message'=>'Acesso criado. Entregue a senha inicial por canal seguro: ela deverá ser trocada no primeiro acesso.'];
        });
    }
    if (preg_match('#^team/(\d+)$#',$route,$m) && $method==='POST') {
        $id=(int)$m[1]; $d=body();
        return write($c,function() use($c,$t,$id,$d) {
            $old=row('SELECT * FROM oc_memberships WHERE tenant_id=? AND user_id=? FOR UPDATE',[$t,$id]); if (!$old) fail(404,'Pessoa não encontrada.');
            $role=choice($d['role']??$old['role'],array_keys(ROLES)); $status=choice($d['status']??$old['status'],['active','inactive','invited']);
            if ($old['status']==='invited' && $status==='active') fail(422,'O convite precisa ser aceito pela própria pessoa.');
            if ($old['status']!=='invited' && $status==='invited') fail(422,'Status inválido.');
            $pro=array_key_exists('is_professional',$d)?(flag($d,'is_professional')||$role==='professional'):((bool)$old['is_professional']||$role==='professional');
            $perms=$role==='manager'?null:(array_key_exists('permissions',$d)?permissionsValue($d['permissions']):$old['permissions_json']);
            $reg=array_key_exists('professional_registration',$d)?text($d,'professional_registration',0,80):$old['professional_registration'];
            if ($id===$c['id'] && ($role!=='manager' || $status!=='active')) fail(422,'Você não pode reduzir o próprio acesso de gestor.');
            if ($old['role']==='manager' && $old['status']==='active' && ($role!=='manager' || $status!=='active') && (int)scalar("SELECT COUNT(*) FROM oc_memberships WHERE tenant_id=? AND role='manager' AND status='active'",[$t])<=1) fail(409,'Mantenha pelo menos um gestor ativo.');
            if ((int)scalar('SELECT owner_user_id FROM tenants WHERE id=?',[$t])===$id && ($role!=='manager' || $status!=='active')) fail(422,'O titular da conta permanece gestor ativo.');
            $cap=array_key_exists('capacity',$d)?integer($d['capacity'],1,20):(int)$old['capacity']; $spec=array_key_exists('specialty',$d)?text($d,'specialty',0,120):$old['specialty'];
            query('UPDATE oc_memberships SET role=?,status=?,is_professional=?,permissions_json=?,professional_registration=?,specialty=?,capacity=?,updated_at=? WHERE tenant_id=? AND user_id=?',[$role,$status,$pro?1:0,$perms,$reg,$spec,$cap,now(),$t,$id]);
            // Saída da equipe: vínculos de cuidado são removidos na mesma transação (acesso cai na hora).
            if ($status==='inactive') query('DELETE FROM oc_care_team WHERE tenant_id=? AND professional_id=?',[$t,$id]);
            trail($c,'team.updated','user',$id,['role'=>[$old['role'],$role],'status'=>[$old['status'],$status],'permissions_changed'=>$perms!==$old['permissions_json'],'is_professional'=>$pro]);
            return ['updated'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
function settingsRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx();
    if ($route==='settings' && $method==='GET') {
        $s=tenantSettings($c['tenant_id']);
        return ['tenant'=>['name'=>$c['tenant']['tenant_name'],'timezone'=>$c['tenant']['timezone']],'settings'=>$s,'can_manage'=>can($c,'settings.manage'),
            'audit'=>can($c,'settings.manage')?rows('SELECT a.id,a.action,a.resource_type,a.resource_id,a.created_at,u.name actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id WHERE a.tenant_id=? ORDER BY a.id DESC LIMIT 100',[$c['tenant_id']]):[]];
    }
    if ($route==='settings' && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,120); $tz=timezoneValue($d);
        $s=tenantSettings($c['tenant_id']);
        $s['reminder_hours']=integer($d['reminder_hours']??$s['reminder_hours'],1,168);
        if (array_key_exists('reminder_template',$d)) $s['reminder_template']=text($d,'reminder_template',10,500);
        if (preg_match('/\{(?!nome\}|data\}|hora\}|ambiente\})[^}]*\}/',$s['reminder_template'])) fail(422,'Use apenas as variáveis {nome}, {data}, {hora} e {ambiente}.');
        if (array_key_exists('package_cancellation_policy',$d)) $s['package_cancellation_policy']=text($d,'package_cancellation_policy',0,500);
        $s['alert_days_review']=integer($d['alert_days_review']??$s['alert_days_review'],1,90);
        if (array_key_exists('charge_no_show',$d)) { if (!isManager($c)) fail(403,'Somente o gestor altera a regra de cobrança de faltas.','forbidden'); $s['charge_no_show']=flag($d,'charge_no_show'); }
        $s['default_return_days']=integer($d['default_return_days']??$s['default_return_days'],1,730);
        $s['alert_days_packages']=integer($d['alert_days_packages']??$s['alert_days_packages'],1,365);
        if (array_key_exists('telehealth_enabled',$d)) $s['telehealth_enabled']=flag($d,'telehealth_enabled');
        if (array_key_exists('portal_enabled',$d)) $s['portal_enabled']=flag($d,'portal_enabled');
        $s['alert_days_maintenance']=integer($d['alert_days_maintenance']??$s['alert_days_maintenance'],1,365);
        // Escala ordinal de apoio: metas e avaliações guardam a escala da época, então mudar aqui não reescreve registros antigos.
        if (array_key_exists('support_levels',$d)) $s['support_levels']=supportLevelsValue($d['support_levels']);
        if (array_key_exists('activity_categories',$d)) { $cats=is_array($d['activity_categories'])?$d['activity_categories']:explode(',',(string)$d['activity_categories']);
            $s['activity_categories']=array_values(array_unique(array_filter(array_map(fn($x)=>mb_substr(trim((string)$x),0,40),$cats)))); if (count($s['activity_categories'])>30) fail(422,'Até 30 categorias de atividade.'); }
        return write($c,function() use($c,$name,$tz,$s) {
            query('UPDATE tenants SET name=?,timezone=? WHERE id=?',[$name,$tz,$c['tenant_id']]);
            query('INSERT INTO oc_settings(tenant_id,settings_json) VALUES (?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),version=version+1,updated_at=?',[$c['tenant_id'],json($s),now()]);
            trail($c,'settings.updated','tenant',$c['tenant_id'],['fields'=>array_keys($s)]); return ['updated'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
