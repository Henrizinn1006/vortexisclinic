<?php
declare(strict_types=1);
// Pacotes de sessões: modelos, venda, saldo, consumo (na conclusão) e histórico.
namespace VC\AE;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

function expirePackages(array $c): void {
    query("UPDATE ae_client_packages SET status='expired',version=version+1 WHERE tenant_id=? AND status='active' AND expires_on IS NOT NULL AND expires_on<?",[$c['tenant_id'],today($c)]);
}
function packageRows(array $c,string $where,array $args): array {
    $items=rows("SELECT k.*,cl.name client_name,p.name procedure_name FROM ae_client_packages k JOIN ae_clients cl ON cl.tenant_id=k.tenant_id AND cl.id=k.client_id JOIN ae_procedures p ON p.tenant_id=k.tenant_id AND p.id=k.procedure_id WHERE k.tenant_id=? AND $where ORDER BY k.status='active' DESC,k.expires_on IS NULL,k.expires_on,k.id DESC LIMIT 500",array_merge([$c['tenant_id']],$args));
    foreach ($items as &$k) { $k['reserved']=packageReserved($c,(int)$k['id']); $k['remaining']=(int)$k['total_sessions']-(int)$k['used_sessions']; $k['available']=$k['remaining']-$k['reserved']; }
    return $items;
}
function packagesRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='packages/plans' && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT pp.*,p.name procedure_name FROM ae_package_plans pp JOIN ae_procedures p ON p.tenant_id=pp.tenant_id AND p.id=pp.procedure_id WHERE pp.tenant_id=? ORDER BY pp.active DESC,pp.name',[$t])];
    }
    if (($route==='packages/plans' || preg_match('#^packages/plans/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('procedures.manage'); $d=body();
        $v=['name'=>text($d,'name',2,160),'procedure_id'=>(int)owned($c,'ae_procedures',$d['procedure_id']??0,'Procedimento')['id'],'sessions'=>integer($d['sessions']??0,1,200),'price'=>dec(cents($d['price']??'','preço')),
            'validity_days'=>($d['validity_days']??'')===''?null:integer($d['validity_days'],1,3650),'cancellation_policy'=>text($d,'cancellation_policy',0,500),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('ae_package_plans',$v+['tenant_id'=>$t]); trail($c,'package.plan_created','ae_package_plan',$id); return ['id'=>$id]; }
            $old=lockOwned($c,'ae_package_plans',(int)$m[1],'Modelo de pacote'); $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE ae_package_plans SET $sets WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$old['id']])); trail($c,'package.plan_updated','ae_package_plan',(int)$old['id']); return ['id'=>(int)$old['id']];
        });
    }
    if ($route==='packages' && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        write($c,fn()=>expirePackages($c));
        $where='1=1'; $args=[];
        if (($_GET['client_id']??'')!=='') { $where.=' AND k.client_id=?'; $args[]=integer($_GET['client_id']); }
        if (($_GET['status']??'')!=='') { $where.=' AND k.status=?'; $args[]=choice($_GET['status'],['active','completed','expired','canceled']); }
        return ['items'=>packageRows($c,$where,$args)];
    }
    if ($route==='packages' && $method==='POST') {
        $c=permit('packages.write'); $d=body(); $client=owned($c,'ae_clients',$d['client_id']??0,'Cliente'); if ($client['status']!=='active') fail(422,'Cliente arquivado.');
        $plan=idOrNull($d['plan_id']??null);
        if ($plan) { $pl=owned($c,'ae_package_plans',$plan,'Modelo de pacote'); if (!$pl['active']) fail(422,'Modelo inativo.'); $procedure=(int)$pl['procedure_id']; $name=$pl['name']; $sessions=(int)$pl['sessions']; $price=dbCents($pl['price']); $validity=$pl['validity_days']; $policy=$pl['cancellation_policy']; }
        else { $procedure=(int)owned($c,'ae_procedures',$d['procedure_id']??0,'Procedimento')['id']; $name=text($d,'name',2,160); $sessions=integer($d['sessions']??0,1,200); $price=cents($d['price']??'','preço'); $validity=($d['validity_days']??'')===''?null:integer($d['validity_days'],1,3650); $policy=text($d,'cancellation_policy',0,500); }
        if (array_key_exists('price',$d) && $plan && $d['price']!=='' && $d['price']!==null) $price=cents($d['price'],'preço');
        if ($policy==='') $policy=tenantSettings($t)['package_cancellation_policy'];
        $purchased=dateValue($d['purchased_on']??today($c)); $expires=$validity?(new \DateTimeImmutable($purchased))->modify('+'.(int)$validity.' days')->format('Y-m-d'):null;
        $charge=flag($d,'create_receivable'); $installments=integer($d['installments']??1,1,24); $discount=cents($d['discount']??'0','desconto'); $firstDue=dateValue($d['first_due']??$purchased);
        $professional=idOrNull($d['professional_id']??null); if ($professional) assertProfessional($c,$professional);
        return write($c,function() use($c,$t,$client,$plan,$procedure,$name,$sessions,$price,$purchased,$expires,$policy,$charge,$installments,$discount,$firstDue,$professional) {
            $id=insert('ae_client_packages',['tenant_id'=>$t,'client_id'=>$client['id'],'plan_id'=>$plan,'procedure_id'=>$procedure,'name'=>$name,'total_sessions'=>$sessions,'price'=>dec($price),'purchased_on'=>$purchased,'expires_on'=>$expires,'cancellation_policy'=>$policy,'created_by'=>$c['id']]);
            $receivables=[];
            if ($charge && $price>0) $receivables=createReceivables($c,(int)$client['id'],'Pacote: '.$name,$price,$discount,$installments,$firstDue,$purchased,null,$id,$professional,$discount>0?'Desconto na venda do pacote':'');
            trail($c,'package.sold','ae_client_package',$id,['sessions'=>$sessions,'price'=>dec($price)]); return ['id'=>$id,'receivable_ids'=>$receivables];
        });
    }
    if (preg_match('#^packages/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden'); $k=packageRows($c,'k.id=?',[(int)$m[1]]); if (!$k) fail(404,'Pacote não encontrado.','not_found');
        $k=$k[0]; $k['history']=rows('SELECT s.kind,s.quantity,s.reason,s.created_at,a.start_at,u.name actor_name FROM ae_package_sessions s JOIN ae_appointments a ON a.tenant_id=s.tenant_id AND a.id=s.appointment_id JOIN users u ON u.id=s.actor_id WHERE s.tenant_id=? AND s.client_package_id=? ORDER BY s.id',[$t,$k['id']]);
        $k['appointments']=rows("SELECT id,start_at,status FROM ae_appointments WHERE tenant_id=? AND client_package_id=? AND status IN ('scheduled','confirmed','in_progress') ORDER BY start_at",[$t,$k['id']]);
        if (can($c,'finance.read')) $k['receivables']=rows('SELECT r.id,r.description,r.amount,r.discount,r.due_date,r.canceled_at,(SELECT COALESCE(SUM(p.amount),0) FROM ae_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ae_receivables r WHERE r.tenant_id=? AND r.client_package_id=? ORDER BY r.installment_no',[$t,$k['id']]);
        return $k;
    }
    if (preg_match('#^packages/(\d+)/(cancel|extend)$#',$route,$m) && $method==='POST') {
        $c=permit('packages.write'); $d=body(); $reason=text($d,'reason',5,500);
        if ($m[2]==='extend' && !isManager($c)) fail(403,'Somente gestores alteram a validade do pacote.','forbidden');
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $k=lockOwned($c,'ae_client_packages',(int)$m[1],'Pacote'); if ((int)$k['version']!==integer($d['version']??0)) fail(409,'O pacote foi alterado. Recarregue.','version_conflict');
            if ($m[2]==='cancel') {
                if (!in_array($k['status'],['active','expired'],true)) fail(422,'Este pacote não pode ser cancelado.');
                if (packageReserved($c,(int)$k['id'])>0) fail(409,'Cancele ou desvincule os agendamentos futuros deste pacote antes.');
                query("UPDATE ae_client_packages SET status='canceled',canceled_reason=?,version=version+1 WHERE tenant_id=? AND id=?",[$reason,$t,$k['id']]);
                trail($c,'package.canceled','ae_client_package',(int)$k['id'],['remaining'=>(int)$k['total_sessions']-(int)$k['used_sessions']]);
                return ['status'=>'canceled','note'=>'Revise no financeiro as parcelas em aberto e eventuais reembolsos conforme a política do pacote.'];
            }
            $exp=dateValue($d['expires_on']??null,true); if ($exp && $exp<$k['purchased_on']) fail(422,'A validade não pode ser anterior à compra.');
            $status=$k['status']; if ($status==='expired' && (!$exp || $exp>=today($c))) $status=(int)$k['used_sessions']>=(int)$k['total_sessions']?'completed':'active';
            query('UPDATE ae_client_packages SET expires_on=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$exp,$status,$t,$k['id']]);
            trail($c,'package.validity_changed','ae_client_package',(int)$k['id'],['from'=>$k['expires_on'],'to'=>$exp,'reason'=>$reason]); return ['status'=>$status];
        });
    }
    fail(404,'Operação não encontrada.');
}
