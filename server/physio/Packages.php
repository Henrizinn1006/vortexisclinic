<?php
declare(strict_types=1);
// Pacotes de sessões e convênios: modelos, venda, saldo, política de falta/cancelamento, autorizações e histórico.
namespace VC\PH;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

function expirePackages(array $c): void {
    query("UPDATE ph_patient_packages SET status='expired',version=version+1 WHERE tenant_id=? AND status='active' AND expires_on IS NOT NULL AND expires_on<?",[$c['tenant_id'],today($c)]);
}
function packageRows(array $c,string $where,array $args): array {
    $items=rows("SELECT k.*,pt.name patient_name,p.name modality_name FROM ph_patient_packages k JOIN ph_patients pt ON pt.tenant_id=k.tenant_id AND pt.id=k.patient_id JOIN ph_modalities p ON p.tenant_id=k.tenant_id AND p.id=k.modality_id WHERE k.tenant_id=? AND $where ORDER BY k.status='active' DESC,k.expires_on IS NULL,k.expires_on,k.id DESC LIMIT 500",array_merge([$c['tenant_id']],$args));
    foreach ($items as &$k) { $k['reserved']=reserved($c,'patient_package_id',(int)$k['id']); $k['remaining']=(int)$k['total_sessions']-(int)$k['used_sessions']; $k['available']=$k['remaining']-$k['reserved']; }
    return $items;
}
function packagesRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='packages/plans' && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT pp.*,p.name modality_name FROM ph_package_plans pp JOIN ph_modalities p ON p.tenant_id=pp.tenant_id AND p.id=pp.modality_id WHERE pp.tenant_id=? ORDER BY pp.active DESC,pp.name',[$t])];
    }
    if (($route==='packages/plans' || preg_match('#^packages/plans/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('modalities.manage'); $d=body();
        $v=['name'=>text($d,'name',2,160),'modality_id'=>(int)owned($c,'ph_modalities',$d['modality_id']??0,'Modalidade')['id'],'sessions'=>integer($d['sessions']??0,1,200),'price'=>dec(cents($d['price']??'','preço')),
            'validity_days'=>($d['validity_days']??'')===''?null:integer($d['validity_days'],1,3650),'cancellation_policy'=>text($d,'cancellation_policy',0,500),'consume_on_no_show'=>flag($d,'consume_on_no_show')?1:0,'late_cancel_hours'=>($d['late_cancel_hours']??'')===''?null:integer($d['late_cancel_hours'],1,168),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('ph_package_plans',$v+['tenant_id'=>$t]); trail($c,'package.plan_created','ph_package_plan',$id); return ['id'=>$id]; }
            $old=lockOwned($c,'ph_package_plans',(int)$m[1],'Modelo de pacote'); $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE ph_package_plans SET $sets WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$old['id']])); trail($c,'package.plan_updated','ph_package_plan',(int)$old['id']); return ['id'=>(int)$old['id']];
        });
    }
    if ($route==='packages' && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        write($c,fn()=>expirePackages($c));
        $where='1=1'; $args=[];
        if (($_GET['patient_id']??'')!=='') { $where.=' AND k.patient_id=?'; $args[]=integer($_GET['patient_id']); }
        if (($_GET['status']??'')!=='') { $where.=' AND k.status=?'; $args[]=choice($_GET['status'],['active','completed','expired','canceled']); }
        return ['items'=>packageRows($c,$where,$args)];
    }
    if ($route==='packages' && $method==='POST') {
        $c=permit('packages.write'); $d=body(); $patient=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); if ($patient['status']!=='active') fail(422,'Paciente arquivado.');
        $plan=idOrNull($d['plan_id']??null);
        if ($plan) { $pl=owned($c,'ph_package_plans',$plan,'Modelo de pacote'); if (!$pl['active']) fail(422,'Modelo inativo.'); $modality=(int)$pl['modality_id']; $name=$pl['name']; $sessions=(int)$pl['sessions']; $price=dbCents($pl['price']); $validity=$pl['validity_days']; $policy=$pl['cancellation_policy']; $noShow=(int)$pl['consume_on_no_show']; $late=$pl['late_cancel_hours']; }
        else { $modality=(int)owned($c,'ph_modalities',$d['modality_id']??0,'Modalidade')['id']; $name=text($d,'name',2,160); $sessions=integer($d['sessions']??0,1,200); $price=cents($d['price']??'','preço'); $validity=($d['validity_days']??'')===''?null:integer($d['validity_days'],1,3650); $policy=text($d,'cancellation_policy',0,500); $noShow=flag($d,'consume_on_no_show')?1:0; $late=($d['late_cancel_hours']??'')===''?null:integer($d['late_cancel_hours'],1,168); }
        if (array_key_exists('price',$d) && $plan && $d['price']!=='' && $d['price']!==null) $price=cents($d['price'],'preço');
        if ($policy==='') $policy=tenantSettings($t)['package_cancellation_policy'];
        $purchased=dateValue($d['purchased_on']??today($c)); $expires=$validity?(new \DateTimeImmutable($purchased))->modify('+'.(int)$validity.' days')->format('Y-m-d'):null;
        $charge=flag($d,'create_receivable'); $installments=integer($d['installments']??1,1,24); $discount=cents($d['discount']??'0','desconto'); $firstDue=dateValue($d['first_due']??$purchased);
        $professional=idOrNull($d['professional_id']??null); if ($professional) assertProfessional($c,$professional);
        return write($c,function() use($c,$t,$patient,$plan,$modality,$name,$sessions,$price,$purchased,$expires,$policy,$charge,$installments,$discount,$firstDue,$professional,$noShow,$late) {
            $id=insert('ph_patient_packages',['tenant_id'=>$t,'patient_id'=>$patient['id'],'plan_id'=>$plan,'modality_id'=>$modality,'name'=>$name,'total_sessions'=>$sessions,'price'=>dec($price),'purchased_on'=>$purchased,'expires_on'=>$expires,'cancellation_policy'=>$policy,'consume_on_no_show'=>$noShow,'late_cancel_hours'=>$late,'created_by'=>$c['id']]);
            $receivables=[];
            if ($charge && $price>0) $receivables=createReceivables($c,(int)$patient['id'],'Pacote: '.$name,$price,$discount,$installments,$firstDue,$purchased,null,$id,$professional,$discount>0?'Desconto na venda do pacote':'');
            trail($c,'package.sold','ph_patient_package',$id,['sessions'=>$sessions,'price'=>dec($price)]); return ['id'=>$id,'receivable_ids'=>$receivables];
        });
    }
    if (preg_match('#^packages/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden'); $k=packageRows($c,'k.id=?',[(int)$m[1]]); if (!$k) fail(404,'Pacote não encontrado.','not_found');
        $k=$k[0]; $k['history']=rows('SELECT s.kind,s.reason_code,s.quantity,s.reason,s.created_at,a.start_at,u.name actor_name FROM ph_package_sessions s JOIN ph_appointments a ON a.tenant_id=s.tenant_id AND a.id=s.appointment_id JOIN users u ON u.id=s.actor_id WHERE s.tenant_id=? AND s.patient_package_id=? ORDER BY s.id',[$t,$k['id']]);
        $k['appointments']=rows("SELECT id,start_at,status FROM ph_appointments WHERE tenant_id=? AND patient_package_id=? AND status IN ('scheduled','confirmed','in_progress') ORDER BY start_at",[$t,$k['id']]);
        if (can($c,'finance.read')) $k['receivables']=rows('SELECT r.id,r.description,r.amount,r.discount,r.due_date,r.canceled_at,(SELECT COALESCE(SUM(p.amount),0) FROM ph_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ph_receivables r WHERE r.tenant_id=? AND r.patient_package_id=? ORDER BY r.installment_no',[$t,$k['id']]);
        return $k;
    }
    if (preg_match('#^packages/(\d+)/(cancel|extend)$#',$route,$m) && $method==='POST') {
        $c=permit('packages.write'); $d=body(); $reason=text($d,'reason',5,500);
        if ($m[2]==='extend' && !isManager($c)) fail(403,'Somente gestores alteram a validade do pacote.','forbidden');
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $k=lockOwned($c,'ph_patient_packages',(int)$m[1],'Pacote'); if ((int)$k['version']!==integer($d['version']??0)) fail(409,'O pacote foi alterado. Recarregue.','version_conflict');
            if ($m[2]==='cancel') {
                if (!in_array($k['status'],['active','expired'],true)) fail(422,'Este pacote não pode ser cancelado.');
                if (reserved($c,'patient_package_id',(int)$k['id'])>0) fail(409,'Cancele ou desvincule os agendamentos futuros deste pacote antes.');
                query("UPDATE ph_patient_packages SET status='canceled',canceled_reason=?,version=version+1 WHERE tenant_id=? AND id=?",[$reason,$t,$k['id']]);
                trail($c,'package.canceled','ph_patient_package',(int)$k['id'],['remaining'=>(int)$k['total_sessions']-(int)$k['used_sessions']]);
                return ['status'=>'canceled','note'=>'Revise no financeiro as parcelas em aberto e eventuais reembolsos conforme a política do pacote.'];
            }
            $exp=dateValue($d['expires_on']??null,true); if ($exp && $exp<$k['purchased_on']) fail(422,'A validade não pode ser anterior à compra.');
            $status=$k['status']; if ($status==='expired' && (!$exp || $exp>=today($c))) $status=(int)$k['used_sessions']>=(int)$k['total_sessions']?'completed':'active';
            query('UPDATE ph_patient_packages SET expires_on=?,status=?,version=version+1 WHERE tenant_id=? AND id=?',[$exp,$status,$t,$k['id']]);
            trail($c,'package.validity_changed','ph_patient_package',(int)$k['id'],['from'=>$k['expires_on'],'to'=>$exp,'reason'=>$reason]); return ['status'=>$status];
        });
    }
    if (str_starts_with($route,'insurance')) return insuranceRoute($c,$route,$method);
    fail(404,'Operação não encontrada.');
}
/** Convênios: controle manual de autorizações, guias, sessões autorizadas e faturamento. Sem integração TISS. */
function insuranceRoute(array $c,string $route,string $method): mixed {
    $m=[]; $t=$c['tenant_id'];
    if ($route==='insurance/insurers' && $method==='GET') { if (!can($c,'packages.read') && !can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,name,ans_code,active FROM ph_insurers WHERE tenant_id=? ORDER BY active DESC,name',[$t])]; }
    if (($route==='insurance/insurers' || preg_match('#^insurance/insurers/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $v=['name'=>text($d,'name',2,160),'ans_code'=>text($d,'ans_code',0,20),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        if ($v['ans_code']!=='' && !preg_match('/^\d{1,20}$/D',$v['ans_code'])) fail(422,'O registro ANS deve conter apenas números.');
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('ph_insurers',$v+['tenant_id'=>$t]); trail($c,'insurance.insurer_created','ph_insurer',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'ph_insurers',(int)$m[1],'Convênio'); query('UPDATE ph_insurers SET name=?,ans_code=?,active=? WHERE tenant_id=? AND id=?',[$v['name'],$v['ans_code'],$v['active'],$t,$o['id']]); trail($c,'insurance.insurer_updated','ph_insurer',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    if ($route==='insurance/authorizations' && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        query("UPDATE ph_authorizations SET status='expired',version=version+1 WHERE tenant_id=? AND status='active' AND valid_until IS NOT NULL AND valid_until<?",[$t,today($c)]);
        $where='a.tenant_id=?'; $args=[$t];
        if (($_GET['patient_id']??'')!=='') { $where.=' AND a.patient_id=?'; $args[]=integer($_GET['patient_id']); }
        if (($_GET['status']??'')!=='') { $where.=' AND a.status=?'; $args[]=choice($_GET['status'],['active','completed','expired','canceled']); }
        if (($_GET['billing_status']??'')!=='') { $where.=' AND a.billing_status=?'; $args[]=choice($_GET['billing_status'],['pending','billed','paid','denied','partial']); }
        $items=rows("SELECT a.*,i.name insurer_name,pt.name patient_name FROM ph_authorizations a JOIN ph_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id WHERE $where ORDER BY a.status='active' DESC,a.valid_until IS NULL,a.valid_until LIMIT 500",$args);
        foreach ($items as &$a) { $a['reserved']=reserved($c,'authorization_id',(int)$a['id']); $a['available']=(int)$a['authorized_sessions']-(int)$a['used_sessions']-$a['reserved']; }
        return ['items'=>$items,'note'=>'Controle manual. Não há envio TISS nem integração com operadoras.'];
    }
    if ($route==='insurance/authorizations' && $method==='POST') {
        $c=permit('packages.write'); $d=body(); $patient=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); $ins=owned($c,'ph_insurers',$d['insurer_id']??0,'Convênio'); if (!$ins['active']) fail(422,'Convênio inativo.');
        $from=dateValue($d['valid_from']??today($c)); $until=dateValue($d['valid_until']??null,true); if ($until && $until<$from) fail(422,'A validade final deve ser posterior à inicial.');
        $v=['tenant_id'=>$t,'patient_id'=>$patient['id'],'insurer_id'=>$ins['id'],'authorization_number'=>text($d,'authorization_number',0,60),'guide_number'=>text($d,'guide_number',0,60),'authorized_sessions'=>integer($d['authorized_sessions']??0,1,500),'valid_from'=>$from,'valid_until'=>$until,'session_value'=>dec(cents($d['session_value']??'0','valor por sessão')),'created_by'=>$c['id']];
        return write($c,function() use($c,$v) { $id=insert('ph_authorizations',$v); trail($c,'insurance.authorization_created','ph_authorization',$id,['sessions'=>$v['authorized_sessions']]); return ['id'=>$id]; });
    }
    if (preg_match('#^insurance/authorizations/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'packages.read')) fail(403,'Sem permissão.','forbidden'); $a=owned($c,'ph_authorizations',$m[1],'Autorização');
        $a['history']=rows('SELECT s.kind,s.quantity,s.reason,s.created_at,ap.start_at,u.name actor_name FROM ph_package_sessions s JOIN ph_appointments ap ON ap.tenant_id=s.tenant_id AND ap.id=s.appointment_id JOIN users u ON u.id=s.actor_id WHERE s.tenant_id=? AND s.authorization_id=? ORDER BY s.id',[$t,$a['id']]);
        $a['reserved']=reserved($c,'authorization_id',(int)$a['id']); return $a;
    }
    if (preg_match('#^insurance/authorizations/(\d+)/(billing|cancel)$#',$route,$m) && $method==='POST') {
        $d=body(); if ($m[2]==='billing' && !can($c,'finance.write') && !can($c,'packages.write')) fail(403,'Sem permissão.','forbidden'); if ($m[2]==='cancel') permit('packages.write');
        return write($c,function() use($c,$t,$m,$d) {
            $a=lockOwned($c,'ph_authorizations',(int)$m[1],'Autorização'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A autorização foi alterada. Recarregue.','version_conflict');
            if ($m[2]==='billing') { $st=choice($d['billing_status']??'',['pending','billed','paid','denied','partial']); query('UPDATE ph_authorizations SET billing_status=?,billing_note=?,version=version+1 WHERE tenant_id=? AND id=?',[$st,text($d,'billing_note',0,300),$t,$a['id']]); trail($c,'insurance.billing_status','ph_authorization',(int)$a['id'],['from'=>$a['billing_status'],'to'=>$st]); return ['billing_status'=>$st]; }
            if (reserved($c,'authorization_id',(int)$a['id'])>0) fail(409,'Há sessões agendadas com esta autorização. Desvincule-as antes.');
            query("UPDATE ph_authorizations SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]); trail($c,'insurance.authorization_canceled','ph_authorization',(int)$a['id'],['reason'=>text($d,'reason',5,300)]); return ['status'=>'canceled'];
        });
    }
    fail(404,'Operação não encontrada.');
}
