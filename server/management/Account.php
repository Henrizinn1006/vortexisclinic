<?php
declare(strict_types=1);
// Conta, seletor explícito de organização, equipe (convites por link de uso único, suspensão, escopo por unidade),
// configurações e assinatura do Vortexis Management. O tenant vem sempre da sessão validada no servidor, nunca do cliente.
namespace VC\MG;

require_once dirname(__DIR__).'/app/Auth.php';
require_once __DIR__.'/Core.php';
require_once dirname(__DIR__).'/app/Billing.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,tx,audit,authLimit,passwordValue,passwordHash,createLogin,platformRegistrationEnabled};

function workspaceList(int $user): array {
    return rows("SELECT t.id,t.name,t.timezone,t.status AS tenant_status,m.role,m.status,m.is_professional,(t.owner_user_id=?) AS is_owner FROM mg_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.user_id=? AND t.product='management' AND m.status IN ('active','suspended') ORDER BY t.name",[$user,$user]);
}
function createWorkspace(int $user,string $name,string $timezone): int {
    $id=insert('tenants',['name'=>$name,'owner_user_id'=>$user,'timezone'=>$timezone,'product'=>PRODUCT]);
    insert('mg_memberships',['tenant_id'=>$id,'user_id'=>$user,'role'=>'owner','is_professional'=>0,'all_units'=>1]);
    insert('mg_settings',['tenant_id'=>$id,'settings_json'=>json(settingsDefaults())]);
    insert('mg_units',['tenant_id'=>$id,'name'=>'Unidade principal']);
    foreach (['income'=>['Atendimentos','Pacotes','Outras receitas'],'expense'=>['Aluguel','Folha e repasses','Materiais','Serviços','Impostos','Outras despesas']] as $k=>$names) foreach ($names as $n) insert('mg_categories',['tenant_id'=>$id,'kind'=>$k,'name'=>$n]);
    audit('mg.workspace.created','tenant',$id,[],['id'=>$user,'tenant_id'=>$id]);
    return $id;
}
function timezoneValue(array $d): string { $tz=text($d,'timezone',0,60)?:config()['timezone']; if (!in_array($tz,\DateTimeZone::listIdentifiers(),true)) fail(422,'Fuso horário inválido.'); return $tz; }
function selectWorkspace(int $user,int $tenant): void {
    $m=membership($tenant,$user);
    if (!$m || $m['tenant_status']!=='active') fail(403,'Você não possui acesso ativo a este ambiente.','forbidden');
    session_regenerate_id(true); $_SESSION['mg_tenant']=$tenant;
}
function meData(): array {
    $c=ctx(false,true);
    $data=['id'=>$c['id'],'name'=>$c['name'],'email'=>$c['email'],'must_change_password'=>$c['must_change_password'],'is_platform_admin'=>$c['platform_role']==='platform_admin','workspaces'=>workspaceList($c['id']),'csrf'=>$_SESSION['csrf'],'tenant'=>null];
    if ($c['tenant_id']) {
        $t=$c['tenant_id']; [$uw,$ua]=unitScope($c,'id');
        $data+=['role'=>$c['role'],'role_label'=>ROLES[$c['role']],'is_professional'=>$c['is_professional'],'permissions'=>$c['permissions'],'all_units'=>$c['all_units']];
        $data['tenant']=['id'=>$t,'name'=>$c['tenant']['tenant_name'],'timezone'=>$c['tenant']['timezone'],'is_owner'=>(int)$c['tenant']['owner_user_id']===$c['id'],'today'=>today($c)];
        $data['access']=access($t);
        $data['units']=rows("SELECT id,name FROM mg_units WHERE tenant_id=? AND active=1 AND $uw ORDER BY name",array_merge([$t],$ua));
        $data['professionals']=rows("SELECT u.id,u.name FROM mg_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? AND m.status='active' AND (m.role='professional' OR m.is_professional=1) ORDER BY u.name",[$t]);
        $data['specialties']=rows('SELECT id,name,product FROM mg_specialties WHERE tenant_id=? AND active=1 ORDER BY name',[$t]);
        $data['rooms']=rows("SELECT id,name,unit_id,capacity FROM mg_resources WHERE tenant_id=? AND kind='room' AND active=1 ORDER BY name",[$t]);
        $data['equipment']=rows("SELECT id,name,unit_id FROM mg_resources WHERE tenant_id=? AND kind='equipment' AND active=1 ORDER BY name",[$t]);
        $data['statuses']=STATUSES;
    }
    return $data;
}
function accountRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='account/register' && $method==='POST') {
        if (!platformRegistrationEnabled()) fail(403,'O cadastro público está desativado. Fale com a Vortexis Clinic para receber seu acesso.');
        authLimit('mg-register',$_SERVER['REMOTE_ADDR']??'',4);
        $d=body(); $name=text($d,'name',2,100); $email=strtolower(text($d,'email',3,254)); $workspace=text($d,'workspace',2,120); $password=passwordValue($d);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail válido.');
        $ids=tx(null,function() use($name,$email,$workspace,$password) {
            if (scalar('SELECT id FROM users WHERE email=?',[$email])) fail(409,'Não foi possível criar a conta com estes dados. Se você já usa outro sistema Vortexis, entre com sua conta e crie o ambiente.');
            $user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password)]);
            return ['user'=>$user,'tenant'=>createWorkspace($user,$workspace,config()['timezone'])];
        });
        createLogin(['id'=>$ids['user']],null); $_SESSION['mg_tenant']=$ids['tenant'];
        return ['csrf'=>$_SESSION['csrf']];
    }
    // Convidado sem conta central: cria a conta pelo próprio link (o e-mail precisa ser o do convite).
    if ($route==='account/register-invite' && $method==='POST') {
        authLimit('mg-register-invite',$_SERVER['REMOTE_ADDR']??'',6);
        $d=body(); $token=text($d,'token',20,200); $name=text($d,'name',2,100); $password=passwordValue($d);
        $inv=row('SELECT email,expires_at,used_at,revoked_at FROM mg_invites WHERE token_hash=?',[hash('sha256',$token)]);
        if (!$inv || $inv['used_at'] || $inv['revoked_at'] || $inv['expires_at']<=now()) fail(410,'Convite inválido, expirado, revogado ou já utilizado.','invite_invalid');
        if (scalar('SELECT id FROM users WHERE email=?',[$inv['email']])) fail(409,'Já existe uma conta com este e-mail. Entre com ela para aceitar o convite.','account_exists');
        $user=tx(null,fn()=>insert('users',['name'=>$name,'email'=>$inv['email'],'password_hash'=>passwordHash($password)]));
        $r=acceptInvite($token,$user,$inv['email']); createLogin(['id'=>$user],null); $_SESSION['mg_tenant']=$r['tenant_id'];
        return ['csrf'=>$_SESSION['csrf'],'selected'=>$r['tenant_id']];
    }
    if ($route==='account/invite-info' && $method==='GET') {
        authLimit('mg-invite-info',$_SERVER['REMOTE_ADDR']??'',30);
        $i=row('SELECT i.email,i.role,i.expires_at,i.used_at,i.revoked_at,t.name tenant_name FROM mg_invites i JOIN tenants t ON t.id=i.tenant_id WHERE i.token_hash=?',[hash('sha256',(string)($_GET['token']??''))]);
        if (!$i || $i['used_at'] || $i['revoked_at'] || $i['expires_at']<=now()) fail(410,'Convite inválido, expirado, revogado ou já utilizado.','invite_invalid');
        return ['organization'=>$i['tenant_name'],'role_label'=>ROLES[$i['role']],'email_hint'=>preg_replace('/(?<=.).(?=[^@]*@)/','•',$i['email']),'expires_at'=>$i['expires_at'],'has_account'=>(bool)scalar('SELECT 1 FROM users WHERE email=?',[$i['email']])];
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
        $tenant=$_SESSION['mg_tenant']??null;
        tx(null,function() use($u,$new) { query('UPDATE users SET password_hash=?,must_change_password=0,updated_at=? WHERE id=?',[passwordHash($new),now(),$u['id']]); query('UPDATE user_sessions SET revoked_at=? WHERE user_id=?',[now(),$u['id']]); audit('auth.password_changed','user',$u['id'],[],['id'=>$u['id'],'tenant_id'=>null]); });
        createLogin(['id'=>$u['id']],null); if ($tenant) $_SESSION['mg_tenant']=(int)$tenant;
        return ['csrf'=>$_SESSION['csrf']];
    }
    if ($route==='account/profile' && $method==='POST') {
        $name=text(body(),'name',2,100); tx(null,function() use($u,$name){ query('UPDATE users SET name=?,updated_at=? WHERE id=?',[$name,now(),$u['id']]); audit('profile.updated','user',$u['id'],[],['id'=>$u['id'],'tenant_id'=>null]); }); return ['updated'=>true];
    }
    $u=ctx(false);
    if ($route==='workspaces' && $method==='GET') return ['items'=>workspaceList($u['id']),'selected'=>$u['tenant_id']];
    if ($route==='workspaces' && $method==='POST') {
        $d=body(); $name=text($d,'name',2,120); $tz=timezoneValue($d);
        authLimit('mg-workspace',(string)$u['id'],5);
        $id=tx(null,function() use($u,$name,$tz) {
            query('SELECT id FROM users WHERE id=? FOR UPDATE',[$u['id']]);
            if ((int)scalar("SELECT COUNT(*) FROM tenants WHERE owner_user_id=? AND product='management'",[$u['id']])>=5) fail(409,'Limite de ambientes próprios atingido. Fale com a Vortexis Clinic.');
            return createWorkspace($u['id'],$name,$tz);
        });
        selectWorkspace($u['id'],$id); return ['id'=>$id,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='workspaces/select' && $method==='POST') { selectWorkspace($u['id'],integer(body()['tenant_id']??0)); return ['selected'=>true,'csrf'=>$_SESSION['csrf']]; }
    if ($route==='workspaces/accept-invite' && $method==='POST') {
        authLimit('mg-invite-accept',(string)$u['id'],10);
        $r=acceptInvite(text(body(),'token',20,200),$u['id'],$u['email']); selectWorkspace($u['id'],$r['tenant_id']); return ['selected'=>$r['tenant_id'],'csrf'=>$_SESSION['csrf']];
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
function memberRow(array $m,array $units,array $specs): array {
    return ['id'=>(int)$m['user_id'],'name'=>$m['name'],'email'=>$m['email'],'role'=>$m['role'],'role_label'=>ROLES[$m['role']],'is_professional'=>(bool)$m['is_professional'],'status'=>$m['status'],'suspended_reason'=>$m['suspended_reason'],
        'council'=>$m['council'],'professional_registration'=>$m['professional_registration'],'bond'=>$m['bond'],'all_units'=>(bool)$m['all_units'],'units'=>$units[(int)$m['user_id']]??[],'specialties'=>$specs[(int)$m['user_id']]??[],
        'custom_permissions'=>$m['permissions_json']!==null && $m['permissions_json']!=='','permissions'=>effectivePermissions($m)];
}
function permissionsValue(mixed $value): ?string {
    if ($value===null) return null;
    if (!is_array($value)) fail(422,'Permissões inválidas.');
    foreach ($value as $p) if (!is_string($p) || !isset(PERMISSIONS[$p])) fail(422,'Permissão desconhecida.');
    $list=array_values(array_unique($value)); sort($list); return json($list);
}
function unitsValue(array $c,mixed $value): array {
    $ids=array_values(array_unique(array_map('intval',is_array($value)?$value:[]))); foreach ($ids as $u) owned($c,'mg_units',$u,'Unidade'); return $ids;
}
function setUnits(array $c,int $user,bool $all,array $units): void {
    query('DELETE FROM mg_membership_units WHERE tenant_id=? AND user_id=?',[$c['tenant_id'],$user]);
    if (!$all) foreach ($units as $u) insert('mg_membership_units',['tenant_id'=>$c['tenant_id'],'user_id'=>$user,'unit_id'=>$u]);
}
function setSpecialties(array $c,int $user,array $ids): void {
    query('DELETE FROM mg_professional_specialties WHERE tenant_id=? AND user_id=?',[$c['tenant_id'],$user]);
    foreach (array_unique(array_map('intval',$ids)) as $s) { owned($c,'mg_specialties',$s,'Especialidade'); insert('mg_professional_specialties',['tenant_id'=>$c['tenant_id'],'user_id'=>$user,'specialty_id'=>$s]); }
}
/** Aceite de convite: link de uso único, expira, pode ser revogado. A pessoa entra com a própria conta central (ou cria uma). */
function acceptInvite(string $token,int $user,string $email): array {
    $hash=hash('sha256',$token);
    return tx(null,function() use($hash,$user,$email) {
        $i=row('SELECT * FROM mg_invites WHERE token_hash=? FOR UPDATE',[$hash]);
        if (!$i || $i['revoked_at'] || $i['used_at'] || $i['expires_at']<=now()) fail(410,'Convite inválido, expirado, revogado ou já utilizado.','invite_invalid');
        if (strtolower($i['email'])!==strtolower($email)) fail(403,'Este convite foi enviado para outro e-mail. Entre com a conta do e-mail convidado.','invite_email');
        $t=(int)$i['tenant_id']; query('SELECT id FROM tenants WHERE id=? FOR UPDATE',[$t]);
        $old=row('SELECT status FROM mg_memberships WHERE tenant_id=? AND user_id=? FOR UPDATE',[$t,$user]);
        if ($old && $old['status']!=='inactive') fail(409,'Você já tem vínculo com esta organização.');
        $units=json_decode($i['units_json'],true)?:[];
        if ($old) query("UPDATE mg_memberships SET role=?,is_professional=?,all_units=?,permissions_json=NULL,status='active',suspended_reason='',invited_by=?,updated_at=? WHERE tenant_id=? AND user_id=?",[$i['role'],$i['is_professional'],$units?0:1,$i['created_by'],now(),$t,$user]);
        else insert('mg_memberships',['tenant_id'=>$t,'user_id'=>$user,'role'=>$i['role'],'is_professional'=>$i['is_professional'],'all_units'=>$units?0:1,'status'=>'active','invited_by'=>$i['created_by']]);
        query('DELETE FROM mg_membership_units WHERE tenant_id=? AND user_id=?',[$t,$user]);
        foreach ($units as $u) insert('mg_membership_units',['tenant_id'=>$t,'user_id'=>$user,'unit_id'=>(int)$u]);
        query('UPDATE mg_invites SET used_at=?,used_by=? WHERE id=?',[now(),$user,$i['id']]);
        audit('mg.team.invite_accepted','user',$user,['invite_id'=>(int)$i['id'],'role'=>$i['role']],['id'=>$user,'tenant_id'=>$t]);
        return ['tenant_id'=>$t];
    });
}
function teamRoute(string $route,string $method): mixed {
    $m=[];
    $c=permit('team.manage'); $t=$c['tenant_id'];
    if ($route==='team' && $method==='GET') {
        $units=[]; foreach (rows('SELECT user_id,unit_id FROM mg_membership_units WHERE tenant_id=?',[$t]) as $r) $units[(int)$r['user_id']][]=(int)$r['unit_id'];
        $specs=[]; foreach (rows('SELECT user_id,specialty_id FROM mg_professional_specialties WHERE tenant_id=?',[$t]) as $r) $specs[(int)$r['user_id']][]=(int)$r['specialty_id'];
        $items=rows('SELECT m.*,u.name,u.email FROM mg_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=? ORDER BY m.status,u.name',[$t]);
        return ['items'=>array_map(fn($x)=>memberRow($x,$units,$specs),$items),'roles'=>ROLES,'permissions'=>PERMISSIONS,'role_defaults'=>array_map(fn($r)=>roleDefaults($r),array_combine(array_keys(ROLES),array_keys(ROLES))),
            'invites'=>rows('SELECT i.id,i.email,i.role,i.expires_at,i.used_at,i.revoked_at,i.created_at,u.name created_by_name FROM mg_invites i JOIN users u ON u.id=i.created_by WHERE i.tenant_id=? ORDER BY i.id DESC LIMIT 100',[$t]),
            'note'=>'O registro profissional informado não é verificação automática de habilitação junto ao conselho.'];
    }
    if ($route==='team/invites' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
        $role=choice($d['role']??'',['manager','reception','finance','professional','auditor']); $pro=$role==='professional' || flag($d,'is_professional');
        $units=unitsValue($c,$d['units']??[]); $hours=integer($d['valid_hours']??72,1,168);
        if ($role==='manager' && $c['role']!=='owner') fail(403,'Somente o proprietário convida gestores.','forbidden');
        authLimit('mg-invite',(string)$c['id'],40);
        $token=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        $id=write($c,function() use($c,$t,$email,$role,$pro,$units,$hours,$token) {
            $uid=scalar('SELECT id FROM users WHERE email=?',[$email]);
            if ($uid && scalar("SELECT 1 FROM mg_memberships WHERE tenant_id=? AND user_id=? AND status<>'inactive'",[$t,$uid])) fail(409,'Esta pessoa já tem vínculo com a organização.');
            $id=insert('mg_invites',['tenant_id'=>$t,'email'=>$email,'role'=>$role,'is_professional'=>$pro?1:0,'units_json'=>json($units),'token_hash'=>hash('sha256',$token),'expires_at'=>gmdate('Y-m-d H:i:s',time()+$hours*3600),'created_by'=>$c['id']]);
            trail($c,'team.invite_created','mg_invite',$id,['role'=>$role,'units'=>$units,'hours'=>$hours]); return $id;
        });
        // O link é mostrado uma única vez para quem convidou; só o hash fica no banco.
        return ['id'=>$id,'token'=>$token,'path'=>'management/#convite='.$token,'expires_in_hours'=>$hours];
    }
    if (preg_match('#^team/invites/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        return write($c,function() use($c,$t,$m) { $i=lockOwned($c,'mg_invites',(int)$m[1],'Convite'); if ($i['used_at']) fail(422,'Convite já utilizado: suspenda ou desative o vínculo.'); query('UPDATE mg_invites SET revoked_at=? WHERE tenant_id=? AND id=?',[now(),$t,$i['id']]); trail($c,'team.invite_revoked','mg_invite',(int)$i['id']); return ['revoked'=>true]; });
    }
    if (preg_match('#^team/(\d+)$#',$route,$m) && $method==='POST') {
        $id=(int)$m[1]; $d=body();
        return write($c,function() use($c,$t,$id,$d) {
            $old=row('SELECT * FROM mg_memberships WHERE tenant_id=? AND user_id=? FOR UPDATE',[$t,$id]); if (!$old) fail(404,'Pessoa não encontrada.');
            $role=choice($d['role']??$old['role'],array_keys(ROLES)); $status=choice($d['status']??$old['status'],['active','suspended','inactive']);
            $isOwner=(int)scalar('SELECT owner_user_id FROM tenants WHERE id=?',[$t])===$id;
            if (($role==='owner')!==($old['role']==='owner')) fail(422,'A titularidade da conta não é alterada por aqui.');
            if ($isOwner && $status!=='active') fail(422,'O titular da conta permanece ativo.');
            if ($id===$c['id'] && $status!=='active') fail(422,'Você não pode suspender o próprio acesso.');
            if (in_array('manager',[$role,$old['role']],true) && $c['role']!=='owner' && $id!==$c['id']) fail(403,'Somente o proprietário altera gestores.','forbidden');
            $reason=$status==='suspended'?text($d,'suspended_reason',5,300):'';
            $pro=array_key_exists('is_professional',$d)?(flag($d,'is_professional')||$role==='professional'):((bool)$old['is_professional']||$role==='professional');
            $perms=$role==='owner'?null:(array_key_exists('permissions',$d)?permissionsValue($d['permissions']):$old['permissions_json']);
            $all=array_key_exists('all_units',$d)?flag($d,'all_units'):(bool)$old['all_units']; $units=array_key_exists('units',$d)?unitsValue($c,$d['units']):null;
            if (!$all && $units!==null && !$units) fail(422,'Escolha ao menos uma unidade ou marque todas.');
            $council=array_key_exists('council',$d)?text($d,'council',0,30):$old['council']; $reg=array_key_exists('professional_registration',$d)?text($d,'professional_registration',0,80):$old['professional_registration'];
            $bond=array_key_exists('bond',$d)?choice($d['bond'],['clt','autonomo','socio','pj','residente','outro']):$old['bond'];
            query('UPDATE mg_memberships SET role=?,status=?,suspended_reason=?,is_professional=?,permissions_json=?,all_units=?,council=?,professional_registration=?,bond=?,updated_at=? WHERE tenant_id=? AND user_id=?',[$role,$status,$reason,$pro?1:0,$perms,$all?1:0,$council,$reg,$bond,now(),$t,$id]);
            if ($units!==null || $all) setUnits($c,$id,$all,$units??[]);
            if (array_key_exists('specialties',$d)) setSpecialties($c,$id,is_array($d['specialties'])?$d['specialties']:[]);
            // Suspensão/desativação: sessões dessa pessoa nesta organização perdem o contexto na próxima requisição (membership() exige status ativo).
            trail($c,'team.updated','user',$id,['role'=>[$old['role'],$role],'status'=>[$old['status'],$status],'permissions_changed'=>$perms!==$old['permissions_json'],'all_units'=>$all,'units'=>$units]);
            return ['updated'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
function settingsRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx();
    if ($route==='settings' && $method==='GET') {
        $s=tenantSettings($c['tenant_id']); $s['webhook_configured']=!empty($s['webhook_secret_hash']); unset($s['webhook_secret_hash']);
        return ['tenant'=>['name'=>$c['tenant']['tenant_name'],'timezone'=>$c['tenant']['timezone']],'settings'=>$s,'can_manage'=>can($c,'settings.manage'),
            'audit'=>can($c,'audit.read')?rows('SELECT a.id,a.action,a.resource_type,a.resource_id,a.created_at,u.name actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id WHERE a.tenant_id=? ORDER BY a.id DESC LIMIT 200',[$c['tenant_id']]):[]];
    }
    if ($route==='settings' && $method==='POST') {
        // Atualização parcial: campos ausentes mantêm o valor atual.
        $c=permit('settings.manage'); $d=body(); $name=array_key_exists('name',$d)?text($d,'name',2,120):$c['tenant']['tenant_name']; $tz=array_key_exists('timezone',$d)?timezoneValue($d):$c['tenant']['timezone'];
        $s=tenantSettings($c['tenant_id']);
        $s['default_due_days']=integer($d['default_due_days']??$s['default_due_days'],0,120);
        $s['reminder_hours']=integer($d['reminder_hours']??$s['reminder_hours'],1,168);
        if (array_key_exists('reminder_template',$d)) $s['reminder_template']=text($d,'reminder_template',10,500);
        // Notificações nunca carregam conteúdo clínico: só variáveis administrativas.
        if (preg_match('/\{(?!nome\}|data\}|hora\}|unidade\})[^}]*\}/',$s['reminder_template'])) fail(422,'Use apenas as variáveis {nome}, {data}, {hora} e {unidade}.');
        if (array_key_exists('allow_negative_stock',$d)) { if (!isManager($c)) fail(403,'Somente gestores alteram a política de estoque.','forbidden'); $s['allow_negative_stock']=flag($d,'allow_negative_stock'); }
        if (array_key_exists('payout_freeze',$d)) $s['payout_freeze']=choice($d['payout_freeze'],['completion','payment']);
        $s['alert_days_due']=integer($d['alert_days_due']??$s['alert_days_due'],1,60);
        $s['alert_days_maintenance']=integer($d['alert_days_maintenance']??$s['alert_days_maintenance'],1,365);
        return write($c,function() use($c,$name,$tz,$s) {
            query('UPDATE tenants SET name=?,timezone=? WHERE id=?',[$name,$tz,$c['tenant_id']]);
            query('INSERT INTO mg_settings(tenant_id,settings_json) VALUES (?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),updated_at=?',[$c['tenant_id'],json($s),now()]);
            trail($c,'settings.updated','tenant',$c['tenant_id'],['fields'=>array_keys($s)]); return ['updated'=>true];
        });
    }
    // Segredo do webhook do gateway: gerado no servidor, mostrado uma vez e guardado cifrado (necessário para validar o HMAC).
    if ($route==='settings/webhook-secret' && $method==='POST') {
        $c=permit('settings.manage'); recentAuth($c); $secret=bin2hex(random_bytes(24)); $s=tenantSettings($c['tenant_id']); $s['webhook_secret_hash']=\VC\encrypt($secret,'mg_webhook:'.$c['tenant_id']);
        write($c,function() use($c,$s) { query('INSERT INTO mg_settings(tenant_id,settings_json) VALUES (?,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json),updated_at=?',[$c['tenant_id'],json($s),now()]); trail($c,'settings.webhook_secret_rotated','tenant',$c['tenant_id']); });
        return ['secret'=>$secret,'endpoint'=>'api/management-webhook.php?tenant='.$c['tenant_id']];
    }
    fail(404,'Operação não encontrada.');
}
