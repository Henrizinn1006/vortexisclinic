<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/Auth.php';
function owner(): array { $c=permit('settings');if((int)$c['tenant']['owner_user_id']!==$c['id'])fail(403,'Somente o responsável pela conta pode gerenciar a equipe.');return $c; }
function settingsRoute(string $route,string $method): mixed {
    if(str_starts_with($route,'platform')){
        $c=permit('platform');
        if($route==='platform'&&$method==='GET')return ['tenants'=>rows('SELECT t.id,t.name,t.status,t.product,t.created_at,t.commercial_note,(SELECT COUNT(*) FROM tenant_users tu WHERE tu.tenant_id=t.id AND tu.active=1) members FROM tenants t ORDER BY t.id DESC LIMIT 1000'),'metrics'=>['accounts'=>(int)scalar('SELECT COUNT(*) FROM tenants'),'active'=>(int)scalar("SELECT COUNT(*) FROM tenants WHERE status='active'")]];
        if(preg_match('#^platform/tenants/(\d+)$#',$route,$m)&&$method==='POST'){
            $id=integer($m[1]);$d=body();$status=choice($d['status']??'',['active','suspended']);$note=text($d,'commercial_note',0,500);if(!row('SELECT id FROM tenants WHERE id=?',[$id]))fail(404,'Conta não encontrada.');
            return tx($id,function()use($id,$status,$note,$c){query('UPDATE tenants SET status=?,commercial_note=? WHERE id=?',[$status,$note,$id]);if($status==='suspended')query('UPDATE user_sessions SET revoked_at=? WHERE tenant_id=? AND revoked_at IS NULL',[now(),$id]);audit('platform.account_updated','tenant',$id,['status'=>$status],$c);return ['updated'=>true];});
        }
        if($route==='platform/tenants'&&$method==='POST'){
            $d=body();$name=text($d,'name',2,100);$workspace=text($d,'workspace',2,120);$email=strtolower(text($d,'email',3,254));$password=passwordValue($d);if(!filter_var($email,FILTER_VALIDATE_EMAIL))fail(422,'E-mail inválido.');
            $product=choice($d['product']??'therapy',productSlugs());
            if($p=suiteProduct($product)){
                $create=productFunction($product,'Account','createWorkspace');
                return tx(null,function()use($name,$workspace,$email,$password,$c,$product,$p,$create){if(scalar('SELECT id FROM users WHERE email=?',[$email]))fail(409,'Já existe uma conta com este e-mail. Peça para a pessoa criar o ambiente pelo '.$p['name'].'.');$user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password),'must_change_password'=>1]);$tenant=$create($user,$workspace,config()['timezone']);audit('platform.account_created','tenant',$tenant,['product'=>$product],$c);return ['id'=>$tenant];});
            }
            return tx(null,function()use($name,$workspace,$email,$password,$c){$user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password),'must_change_password'=>1]);$tenant=insert('tenants',['name'=>$workspace,'owner_user_id'=>$user,'timezone'=>config()['timezone']]);insert('tenant_users',['tenant_id'=>$tenant,'user_id'=>$user,'role_id'=>'therapist']);audit('platform.account_created','tenant',$tenant,[],$c);return ['id'=>$tenant];});
        }
        fail(404,'Operação não encontrada.');
    }
    $c=context(true);if(!$c['tenant_id'])fail(403,'Esta operação pertence a uma conta clínica.');
    if($route==='settings'&&$method==='GET'){
        $isOwner=(int)$c['tenant']['owner_user_id']===$c['id'];
        $members=$isOwner?rows('SELECT u.id,u.name,u.email,tu.role_id,tu.active,tu.professional_registration FROM tenant_users tu JOIN users u ON u.id=tu.user_id WHERE tu.tenant_id=? ORDER BY u.name',[$c['tenant_id']]):[];
        foreach($members as &$member)$member['scope']=array_map('intval',query('SELECT professional_id FROM assistant_scopes WHERE tenant_id=? AND assistant_id=?',[$c['tenant_id'],$member['id']])->fetchAll(\PDO::FETCH_COLUMN));
        return ['name'=>$c['name'],'email'=>$c['email'],'tenant_name'=>$c['tenant']['name'],'timezone'=>$c['tenant']['timezone'],'retention_note'=>$c['tenant']['retention_note'],'retention_policy'=>config()['retention_policy'],'is_owner'=>$isOwner,'members'=>$members,'audit'=>$isOwner?rows('SELECT id,action,resource_type,resource_id,created_at,entry_hash FROM audit_logs WHERE tenant_id=? ORDER BY id DESC LIMIT 100',[$c['tenant_id']]):[]];
    }
    if($method!=='POST')fail(404,'Operação não encontrada.');$d=body();
    if($route==='settings/profile'){
        $name=text($d,'name',2,100);return tx($c['tenant_id'],function()use($c,$name){query('UPDATE users SET name=?,updated_at=? WHERE id=?',[$name,now(),$c['id']]);audit('profile.updated','user',$c['id']);return ['updated'=>true];});
    }
    $c=owner();$tenant=$c['tenant_id'];
    if($route==='settings/workspace'){
        $name=text($d,'name',2,120);$tz=text($d,'timezone',1,60);if(!in_array($tz,\DateTimeZone::listIdentifiers(),true))fail(422,'Fuso horário inválido.');$retention=text($d,'retention_note',0,1000);
        return tx($tenant,function()use($tenant,$name,$tz,$retention){query('UPDATE tenants SET name=?,timezone=?,retention_note=? WHERE id=?',[$name,$tz,$retention,$tenant]);audit('settings.updated','tenant',$tenant,['fields'=>['name','timezone','retention_note']]);return ['updated'=>true];});
    }
    if($route==='settings/members'){
        $name=text($d,'name',2,100);$email=strtolower(text($d,'email',3,254));if(!filter_var($email,FILTER_VALIDATE_EMAIL))fail(422,'E-mail inválido.');$role=choice($d['role']??'',['assistant','therapist']);$password=passwordValue($d);$ids=$d['professional_ids']??[];if(!is_array($ids))fail(422,'Selecione os profissionais autorizados.');$ids=array_values(array_unique(array_map(fn($v)=>integer($v),$ids)));
        return tx($tenant,function()use($tenant,$name,$email,$role,$password,$ids){
            if($role==='assistant'&&!$ids)fail(422,'Selecione ao menos um profissional para o assistente.');
            foreach($ids as $id)if(!scalar("SELECT user_id FROM tenant_users WHERE tenant_id=? AND user_id=? AND role_id='therapist' AND active=1",[$tenant,$id]))fail(422,'Profissional inválido.');
            $user=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password),'must_change_password'=>1]);insert('tenant_users',['tenant_id'=>$tenant,'user_id'=>$user,'role_id'=>$role]);
            if($role==='assistant')foreach($ids as $id)insert('assistant_scopes',['tenant_id'=>$tenant,'assistant_id'=>$user,'professional_id'=>$id]);audit('member.created','user',$user,['role'=>$role,'scope'=>$ids]);return ['id'=>$user];
        });
    }
    if(preg_match('#^settings/members/(\d+)$#',$route,$m)){
        $id=integer($m[1]);if($id===$c['id'])fail(422,'O responsável não pode desativar o próprio acesso.');$member=row('SELECT * FROM tenant_users WHERE tenant_id=? AND user_id=?',[$tenant,$id]);if(!$member)fail(404,'Usuário não encontrado.');$active=($d['active']??false)===true;
        return tx($tenant,function()use($tenant,$id,$active,$d,$member){
            query('UPDATE tenant_users SET active=? WHERE tenant_id=? AND user_id=?',[$active?1:0,$tenant,$id]);query('UPDATE user_sessions SET revoked_at=? WHERE tenant_id=? AND user_id=? AND revoked_at IS NULL',[now(),$tenant,$id]);
            if($member['role_id']==='assistant'&&isset($d['professional_ids'])){
                if(!is_array($d['professional_ids']))fail(422,'Escopos inválidos.');$ids=array_values(array_unique(array_map(fn($v)=>integer($v),$d['professional_ids'])));if($active&&!$ids)fail(422,'Assistente ativo precisa de um escopo.');
                foreach($ids as $pro)if(!scalar("SELECT user_id FROM tenant_users WHERE tenant_id=? AND user_id=? AND role_id='therapist' AND active=1",[$tenant,$pro]))fail(422,'Profissional inválido.');
                query('DELETE FROM assistant_scopes WHERE tenant_id=? AND assistant_id=?',[$tenant,$id]);foreach($ids as $pro)insert('assistant_scopes',['tenant_id'=>$tenant,'assistant_id'=>$id,'professional_id'=>$pro]);
            }
            audit('member.updated','user',$id,['active'=>$active]);return ['updated'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
