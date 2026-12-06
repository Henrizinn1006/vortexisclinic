<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/Auth.php';
require_once __DIR__.'/Billing.php';
require_once __DIR__.'/PlatformContent.php';

function adminRecentAuth(array $c): void {
    if (strtotime($c['reauthenticated_at'].' UTC')<time()-600) fail(428,'Confirme sua senha antes de gerenciar administradores.','reauth_required');
}
function adminInvitation(array $d,?array $actor): array {
    $name=text($d,'name',2,100);$email=strtolower(text($d,'email',3,254));
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
    return tx(null,function() use($name,$email,$actor) {
        query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');
        $user=row('SELECT id,platform_role,active FROM users WHERE email=?',[$email]);
        if ($user && !$user['active']) fail(409,'Esta conta está desativada. Revise seu acesso antes de convidar.');
        if (($user['platform_role']??'')==='platform_admin') fail(409,'Este e-mail já possui acesso administrativo.');
        query('UPDATE admin_invites SET revoked_at=? WHERE email=? AND accepted_at IS NULL AND revoked_at IS NULL',[now(),$email]);
        $token=bin2hex(random_bytes(32));$expires=gmdate('Y-m-d H:i:s',time()+172800);
        $id=insert('admin_invites',['name'=>$name,'email'=>$email,'token_hash'=>hash('sha256',$token),'expires_at'=>$expires,'created_by'=>$actor['id']??null]);
        audit('admin.invited','admin_invite',$id,['email'=>$email],$actor??['id'=>null,'tenant_id'=>null]);
        return ['id'=>$id,'email'=>$email,'expires_at'=>$expires,'url'=>rtrim(config()['origin'],'/').(config()['base_path']??'').'/admin/#convite/'.$token];
    });
}
function adminInviteRoute(string $route): array {
    $d=body();authLimit('admin-invite-ip',$_SERVER['REMOTE_ADDR']??'',20);
    $token=text($d,'token',64,64);$hash=hash('sha256',$token);
    $invite=row('SELECT * FROM admin_invites WHERE token_hash=?',[$hash]);
    if (!$invite || $invite['revoked_at'] || $invite['accepted_at'] || $invite['expires_at']<=now()) fail(422,'Este convite é inválido, expirou ou já foi utilizado.','invalid_invite');
    $existing=row('SELECT * FROM users WHERE email=?',[$invite['email']]);
    if ($route==='auth/admin-invite-info') return ['name'=>$invite['name'],'email'=>$invite['email'],'existing_account'=>(bool)$existing,'expires_at'=>$invite['expires_at']];
    $name=text($d,'name',2,100);$password=null;
    if ($existing) {
        authLimit('admin-invite-user',$invite['email'],8);
        if (!$existing['active'] || !is_string($d['password']??null) || !password_verify($d['password'],$existing['password_hash'])) fail(401,'Confirme a senha atual desta conta.','invalid_credentials');
    } else $password=passwordValue($d);
    $user=tx(null,function() use($invite,$name,$existing,$password) {
        query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');
        $fresh=row('SELECT * FROM admin_invites WHERE id=? FOR UPDATE',[$invite['id']]);
        if ($fresh['accepted_at'] || $fresh['revoked_at'] || $fresh['expires_at']<=now()) fail(409,'Este convite não está mais disponível.');
        if ($existing) {
            $current=row('SELECT id,active,password_hash FROM users WHERE id=? FOR UPDATE',[$existing['id']]);
            if (!$current || !$current['active'] || !hash_equals($existing['password_hash'],$current['password_hash'])) fail(409,'A conta foi atualizada. Confirme novamente sua senha.');
            $id=(int)$existing['id'];query("UPDATE users SET platform_role='platform_admin',updated_at=? WHERE id=?",[now(),$id]);
        } else $id=insert('users',['name'=>$name,'email'=>$invite['email'],'password_hash'=>passwordHash($password),'platform_role'=>'platform_admin']);
        query('UPDATE admin_invites SET accepted_at=? WHERE id=?',[now(),$invite['id']]);
        audit('admin.invite_accepted','user',$id,[],['id'=>$id,'tenant_id'=>null]);return ['id'=>$id];
    });
    createLogin($user,null);return ['csrf'=>$_SESSION['csrf']];
}
/** Contagem de membros ativos conforme o produto da conta. */
function memberCountCase(): string {
    $sql='CASE t.product';
    foreach (SUITE_PRODUCTS as $slug=>$p) $sql.=" WHEN '$slug' THEN (SELECT COUNT(*) FROM {$p['prefix']}_memberships m WHERE m.tenant_id=t.id AND m.status='active')";
    return $sql.' ELSE (SELECT COUNT(*) FROM tenant_users tu WHERE tu.tenant_id=t.id AND tu.active=1) END';
}
function productControlsOut(array $p): array {
    $out=[];
    foreach (SUITE_PRODUCTS as $x) { $k=$x['prefix']; $out+=[$k.'_monthly_cents'=>$p[$k.'_monthly_cents']??null,$k.'_annual_cents'=>$p[$k.'_annual_cents']??null,$k.'_grace_days'=>(int)($p[$k.'_grace_days']??7),$k.'_readonly_after_expiry'=>(bool)($p[$k.'_readonly_after_expiry']??true)]; }
    return $out;
}
function productControlsIn(array $d,array $prev): array {
    $out=[];
    foreach (SUITE_PRODUCTS as $x) {
        $k=$x['prefix'];
        foreach (['monthly','annual'] as $plan) { $f=$k.'_'.$plan.'_cents'; $out[$f]=array_key_exists($f,$d)?($d[$f]===null?null:integer($d[$f],1,100000000)):($prev[$f]??null); }
        $out[$k.'_grace_days']=array_key_exists($k.'_grace_days',$d)?integer($d[$k.'_grace_days'],0,60):(int)($prev[$k.'_grace_days']??7);
        $out[$k.'_readonly_after_expiry']=array_key_exists($k.'_readonly_after_expiry',$d)?($d[$k.'_readonly_after_expiry']===true):(bool)($prev[$k.'_readonly_after_expiry']??true);
    }
    return $out;
}
function productAccess(array $tenant): array {
    $product=$tenant['product']??'therapy';
    if (suiteProduct($product)) $a=(productFunction($product,'Core','access'))((int)$tenant['id']);
    else return billingAccess((int)$tenant['id']);
    return ['active'=>!$a['blocked'] && !$a['read_only'],'source'=>$a['source'],'until'=>$a['until'],'status'=>$a['status'],'label'=>$a['label']];
}
function adminRoute(string $route,string $method): mixed {
    $c=permit('platform');
    if ($route==='admin/overview' && $method==='GET') return [
        'metrics'=>['accounts'=>(int)scalar('SELECT COUNT(*) FROM tenants'),'active_accounts'=>(int)scalar("SELECT COUNT(*) FROM tenants WHERE status='active'"),
            'admins'=>(int)scalar("SELECT COUNT(*) FROM users WHERE platform_role='platform_admin' AND active=1"),
            'tokens'=>(int)scalar('SELECT COUNT(*) FROM billing_tokens WHERE revoked_at IS NULL'),
            'received_cents'=>(int)scalar("SELECT COALESCE(SUM(amount_cents),0) FROM billing_payments WHERE status='approved' AND created_at>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-01')")],
        'payments_ready'=>billingReady(),'enforced'=>(bool)billingConfig()['enforce_access'],'environment'=>config()['environment'],
        'systems'=>rows('SELECT * FROM managed_systems ORDER BY id'),
        'activity'=>rows('SELECT a.action,a.resource_type,a.resource_id,a.created_at,u.name actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id WHERE a.tenant_id IS NULL ORDER BY a.id DESC LIMIT 12')];
    if ($route==='admin/accounts' && $method==='GET') {
        $q=text($_GET,'q',0,100);$filter=text($_GET,'status',0,20);if ($filter!=='') choice($filter,['active','suspended']);
        $product=text($_GET,'product',0,30);if ($product!=='') choice($product,productSlugs());
        $page=integer($_GET['page']??1,1,100000);$where='(t.name LIKE ? OR u.email LIKE ?)';$args=['%'.$q.'%','%'.$q.'%'];
        if ($filter!=='') {$where.=' AND t.status=?';$args[]=$filter;}
        if ($product!=='') {$where.=' AND t.product=?';$args[]=$product;}
        $count=(int)scalar("SELECT COUNT(*) FROM tenants t JOIN users u ON u.id=t.owner_user_id WHERE $where",$args);$offset=($page-1)*25;
        $items=rows("SELECT t.id,t.name,t.status,t.product,t.created_at,t.commercial_note,u.name owner_name,u.email owner_email,".memberCountCase()." members FROM tenants t JOIN users u ON u.id=t.owner_user_id WHERE $where ORDER BY t.id DESC LIMIT 25 OFFSET $offset",$args);
        foreach ($items as &$item) $item['access']=productAccess($item);
        return ['items'=>$items,'total'=>$count,'page'=>$page];
    }
    if (preg_match('#^admin/accounts/(\d+)$#',$route,$m) && $method==='GET') {
        $id=integer($m[1]);$tenant=row('SELECT t.id,t.name,t.status,t.product,t.commercial_note,t.created_at,u.name owner_name,u.email owner_email FROM tenants t JOIN users u ON u.id=t.owner_user_id WHERE t.id=?',[$id]);
        if (!$tenant) fail(404,'Conta não encontrada.');
        // Administração vê vínculos e assinatura, nunca registros clínicos.
        $sp=suiteProduct((string)$tenant['product']);
        $members=$sp?rows("SELECT u.name,u.email,m.role role_id,m.status='active' active FROM {$sp['prefix']}_memberships m JOIN users u ON u.id=m.user_id WHERE m.tenant_id=?",[$id]):rows('SELECT u.name,u.email,tu.role_id,tu.active FROM tenant_users tu JOIN users u ON u.id=tu.user_id WHERE tu.tenant_id=?',[$id]);
        return ['account'=>$tenant,'access'=>productAccess($tenant),'members'=>$members,
            'orders'=>rows('SELECT id,plan,method,status,amount_cents,created_at FROM billing_orders WHERE tenant_id=? ORDER BY created_at DESC LIMIT 30',[$id]),
            'tokens'=>rows('SELECT t.label,t.duration,t.revoked_at,r.starts_at,r.ends_at FROM billing_redemptions r JOIN billing_tokens t ON t.id=r.token_id WHERE r.tenant_id=? ORDER BY r.id DESC',[$id])];
    }
    if (preg_match('#^admin/site/(home|therapists)(/publish)?$#',$route,$m)) {
        $page=$m[1];$r=row('SELECT * FROM admin_content WHERE page=?',[$page]);
        if ($method==='GET' && empty($m[2])) return ['page'=>$page,'draft'=>$r?json_decode($r['draft_json'],true):siteDefaults($page),'version'=>(int)($r['version']??0),'published_at'=>$r['published_at']??null];
        if ($method==='POST') {
            $d=body();$version=integer($d['version']??-1,0);$publish=!empty($m[2]);$content=$publish?null:siteValidate($page,$d['content']??[]);
            return tx(null,function() use($c,$page,$version,$publish,$content) {
                query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');$current=row('SELECT * FROM admin_content WHERE page=? FOR UPDATE',[$page]);
                if ((int)($current['version']??0)!==$version) fail(409,'A página foi alterada por outro administrador. Recarregue antes de salvar.','version_conflict');
                if ($publish) {
                    if (!$current) fail(422,'Salve o rascunho antes de publicar.');
                    query('UPDATE admin_content SET published_json=draft_json,published_at=?,published_by=?,version=version+1 WHERE page=?',[now(),$c['id'],$page]);
                } elseif ($current) query('UPDATE admin_content SET draft_json=?,version=version+1,updated_by=?,updated_at=? WHERE page=?',[json($content),$c['id'],now(),$page]);
                else insert('admin_content',['page'=>$page,'draft_json'=>json($content),'updated_by'=>$c['id']]);
                audit($publish?'admin.site_published':'admin.site_draft_saved','site',null,['page'=>$page],$c);return ['version'=>$version+1];
            });
        }
    }
    if ($route==='admin/systems' && $method==='GET') return ['items'=>rows('SELECT * FROM managed_systems ORDER BY id')];
    if (($route==='admin/systems' || preg_match('#^admin/systems/(\d+)$#',$route,$m)) && $method==='POST') {
        $id=$route==='admin/systems'?null:(int)$m[1];$d=body();$name=text($d,'name',2,100);$description=text($d,'description',0,500);
        $launch=adminSafeUrl(text($d,'launch_url',1,500),true,false);$landing=adminSafeUrl(text($d,'landing_url',0,500));
        $status=choice($d['status']??'',['active','maintenance']);$visible=($d['visible']??false)===true;$message=text($d,'maintenance_message',5,300);
        $version=integer($d['version']??0,0);
        return tx(null,function() use($c,$id,$d,$name,$description,$launch,$landing,$status,$visible,$message,$version) {
            query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');
            if ($id) {
                $old=row('SELECT * FROM managed_systems WHERE id=? FOR UPDATE',[$id]);if (!$old) fail(404,'Sistema não encontrado.');
                if ((int)$old['version']!==$version) fail(409,'O sistema foi alterado por outro administrador. Recarregue.','version_conflict');
                if ($old['slug']==='clinic' && ($launch!=='sistema/' || $landing!=='sistema-para-terapeutas/')) fail(422,'Os caminhos do sistema integrado são fixos.');
                if (($sp=suiteProduct((string)$old['slug'])) && ($launch!==$sp['launch'] || $landing!==$sp['landing'])) fail(422,'Os caminhos do sistema integrado são fixos.');
                query('UPDATE managed_systems SET name=?,description=?,launch_url=?,landing_url=?,status=?,visible=?,maintenance_message=?,version=version+1,updated_at=? WHERE id=?',[$name,$description,$launch,$landing,$status,$visible?1:0,$message,now(),$id]);
            } else {
                $slug=text($d,'slug',2,60);if (!preg_match('/^[a-z][a-z0-9-]+$/D',$slug) || in_array($slug,['clinic',...productSlugs()],true)) fail(422,'Use um identificador único com letras minúsculas, números e hífen.');
                $id=insert('managed_systems',['slug'=>$slug,'name'=>$name,'description'=>$description,'launch_url'=>$launch,'landing_url'=>$landing,'status'=>$status,'visible'=>$visible?1:0,'maintenance_message'=>$message]);
            }
            audit('admin.system_saved','managed_system',$id,['status'=>$status,'visible'=>$visible],$c);return ['id'=>$id];
        });
    }
    if ($route==='admin/settings' && $method==='GET') {
        $r=row('SELECT version,updated_at FROM admin_controls WHERE id=1');
        $p=platformControls();
        return $r+['registration_enabled'=>platformRegistrationEnabled(),'monthly_cents'=>billingPlan('monthly')['amount_cents'],'annual_cents'=>billingPlan('annual')['amount_cents'],'enforce_access'=>(bool)billingConfig()['enforce_access'],'payments_ready'=>billingReady(),
]+productControlsOut($p);
    }
    if ($route==='admin/settings' && $method==='POST') {
        $d=body();$version=integer($d['version']??0);$monthly=integer($d['monthly_cents']??0,1,100000000);$annual=integer($d['annual_cents']??0,1,100000000);
        $registration=($d['registration_enabled']??false)===true;$enforce=($d['enforce_access']??false)===true;
        // Produtos integrados: preços opcionais (sem valor inventado), carência e somente leitura. Campos ausentes mantêm o valor salvo.
        $productValues=productControlsIn($d,platformControls());
        if ($enforce!==((bool)billingConfig()['enforce_access']) && ($d['confirm_access_change']??false)!==true) fail(422,'Confirme a mudança de cobrança: ela afeta o acesso das contas.');
        return tx(null,function() use($c,$version,$monthly,$annual,$registration,$enforce,$productValues) {
            $old=row('SELECT version FROM admin_controls WHERE id=1 FOR UPDATE');if ((int)$old['version']!==$version) fail(409,'As configurações foram alteradas. Recarregue.','version_conflict');
            $values=['registration_enabled'=>$registration,'monthly_cents'=>$monthly,'annual_cents'=>$annual,'enforce_access'=>$enforce]+$productValues;
            query('UPDATE admin_controls SET settings_json=?,version=version+1,updated_at=?,updated_by=? WHERE id=1',[json($values),now(),$c['id']]);
            audit('admin.settings_saved','platform',null,$values,$c);return ['saved'=>true];
        });
    }
    if ($route==='admin/team' && $method==='GET') return ['admins'=>rows("SELECT id,name,email,active,created_at FROM users WHERE platform_role='platform_admin' ORDER BY id"),
        'invites'=>rows('SELECT id,name,email,expires_at,accepted_at,revoked_at,created_at FROM admin_invites ORDER BY id DESC LIMIT 100')];
    if ($route==='admin/team/invite' && $method==='POST') { adminRecentAuth($c);return adminInvitation(body(),$c); }
    if (preg_match('#^admin/team/invites/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        adminRecentAuth($c);return tx(null,function() use($c,$m) { query('UPDATE admin_invites SET revoked_at=? WHERE id=? AND accepted_at IS NULL',[now(),$m[1]]);audit('admin.invite_revoked','admin_invite',(int)$m[1],[],$c);return ['revoked'=>true]; });
    }
    if (preg_match('#^admin/team/(\d+)/remove$#',$route,$m) && $method==='POST') {
        adminRecentAuth($c);$id=integer($m[1]);if ($id===$c['id']) fail(422,'Você não pode remover seu próprio acesso administrativo.');
        return tx(null,function() use($c,$id) {
            query('SELECT id FROM platform_state WHERE id=1 FOR UPDATE');
            $u=row("SELECT id FROM users WHERE id=? AND platform_role='platform_admin' FOR UPDATE",[$id]);if (!$u) fail(404,'Administrador não encontrado.');
            if ((int)scalar("SELECT COUNT(*) FROM users WHERE platform_role='platform_admin' AND active=1")<=1) fail(409,'Mantenha pelo menos um administrador ativo.');
            query('UPDATE users SET platform_role=NULL,updated_at=? WHERE id=?',[now(),$id]);query('UPDATE user_sessions SET revoked_at=? WHERE user_id=? AND tenant_id IS NULL',[now(),$id]);
            audit('admin.access_removed','user',$id,[],$c);return ['removed'=>true];
        });
    }
    if ($route==='admin/audit' && $method==='GET') {
        $page=integer($_GET['page']??1,1,100000);$offset=($page-1)*50;
        return ['page'=>$page,'total'=>(int)scalar('SELECT COUNT(*) FROM audit_logs WHERE tenant_id IS NULL'),
            'items'=>rows("SELECT a.id,a.action,a.resource_type,a.resource_id,a.created_at,a.details,u.name actor_name FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id WHERE a.tenant_id IS NULL ORDER BY a.id DESC LIMIT 50 OFFSET $offset")];
    }
    fail(404,'Operação administrativa não encontrada.');
}
