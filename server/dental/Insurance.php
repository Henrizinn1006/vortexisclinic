<?php
declare(strict_types=1);
// Convênios (opcional): operadoras, elegibilidade informada, autorizações e guias, situação do faturamento e repasse recebido.
// Integração TISS/eletrônica com operadoras não está implementada: os dados são informados pela clínica.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const AUTH_STATUS=['active'=>'Vigente','completed'=>'Utilizada','expired'=>'Vencida','canceled'=>'Cancelada'];
const BILLING_STATUS=['pending'=>'A faturar','billed'=>'Faturada','paid'=>'Paga','partial'=>'Paga parcialmente','denied'=>'Glosada'];

function insuranceRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    $read=fn()=>can($c,'insurance.manage')||can($c,'finance.read')?true:fail(403,'Sem permissão para convênios.','forbidden');
    if ($route==='insurers' && $method==='GET') { if (!can($c,'patients.read') && !can($c,'insurance.manage')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,name,ans_code,active FROM dt_insurers WHERE tenant_id=? ORDER BY active DESC,name',[$t])]; }
    if (($route==='insurers' || preg_match('#^insurers/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'insurance.manage')) fail(403,'Sem permissão para convênios.','forbidden'); $d=body();
        $v=['name'=>text($d,'name',2,160),'ans_code'=>text($d,'ans_code',0,20),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v) {
            if (scalar('SELECT 1 FROM dt_insurers WHERE tenant_id=? AND name=? AND id<>?',[$t,$v['name'],(int)($m[1]??0)])) fail(409,'Convênio já cadastrado.');
            if (empty($m[1])) { $id=insert('dt_insurers',$v+['tenant_id'=>$t]); trail($c,'insurer.created','dt_insurer',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'dt_insurers',(int)$m[1],'Convênio'); query('UPDATE dt_insurers SET name=?,ans_code=?,active=? WHERE tenant_id=? AND id=?',[$v['name'],$v['ans_code'],$v['active'],$t,$o['id']]); trail($c,'insurer.updated','dt_insurer',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    if ($route==='insurance/authorizations' && $method==='GET') {
        $read(); $where='a.tenant_id=?'; $args=[$t];
        foreach (['patient_id','insurer_id'] as $k) if (($_GET[$k]??'')!=='') { $where.=" AND a.$k=?"; $args[]=integer($_GET[$k]); }
        if (($_GET['billing_status']??'')!=='') { $where.=' AND a.billing_status=?'; $args[]=choice($_GET['billing_status'],array_keys(BILLING_STATUS)); }
        if (($_GET['status']??'')!=='') { $where.=' AND a.status=?'; $args[]=choice($_GET['status'],array_keys(AUTH_STATUS)); }
        write($c,fn()=>query("UPDATE dt_insurance_authorizations SET status='expired',version=version+1 WHERE tenant_id=? AND status='active' AND valid_until IS NOT NULL AND valid_until<?",[$t,today($c)]));
        return ['items'=>rows("SELECT a.*,pt.name patient_name,i.name insurer_name FROM dt_insurance_authorizations a JOIN dt_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id JOIN dt_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id WHERE $where ORDER BY a.valid_from DESC,a.id DESC LIMIT 1000",$args),'status_labels'=>AUTH_STATUS,'billing_labels'=>BILLING_STATUS];
    }
    if (($route==='insurance/authorizations' || preg_match('#^insurance/authorizations/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'insurance.manage')) fail(403,'Sem permissão para convênios.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            if (empty($m[1])) {
                $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); $ins=owned($c,'dt_insurers',$d['insurer_id']??($p['insurer_id']??0),'Convênio'); if (!$ins['active']) fail(422,'Convênio inativo.');
                $from=dateValue($d['valid_from']??today($c)); $until=dateValue($d['valid_until']??null,true); if ($until && $until<$from) fail(422,'A validade final é anterior à inicial.');
                $id=insert('dt_insurance_authorizations',['tenant_id'=>$t,'patient_id'=>$p['id'],'insurer_id'=>$ins['id'],'authorization_number'=>text($d,'authorization_number',0,60),'guide_number'=>text($d,'guide_number',0,60),
                    'eligibility_note'=>text($d,'eligibility_note',0,300),'description'=>text($d,'description',2,300),'amount'=>dec(cents($d['amount']??'0','valor')),'valid_from'=>$from,'valid_until'=>$until,'created_by'=>$c['id']]);
                trail($c,'insurance.authorization_created','dt_insurance_authorization',$id); return ['id'=>$id];
            }
            $a=lockOwned($c,'dt_insurance_authorizations',(int)$m[1],'Autorização'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A autorização foi alterada. Recarregue.','version_conflict');
            $status=choice($d['status']??$a['status'],array_keys(AUTH_STATUS)); $billing=choice($d['billing_status']??$a['billing_status'],array_keys(BILLING_STATUS));
            $paid=array_key_exists('paid_amount',$d)?cents($d['paid_amount'],'valor recebido'):dbCents($a['paid_amount']);
            if ($paid>dbCents($a['amount']) && dbCents($a['amount'])>0) fail(422,'O valor recebido não pode passar do valor autorizado.');
            if ($billing==='paid' && $paid<dbCents($a['amount'])) fail(422,'Para "Paga", informe o valor recebido integral; use "Paga parcialmente" se houver diferença.');
            if ($billing==='denied' && text($d,'billing_note',0,300)==='') fail(422,'Informe o motivo da glosa.');
            query('UPDATE dt_insurance_authorizations SET status=?,billing_status=?,billing_note=?,paid_amount=?,authorization_number=?,guide_number=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$billing,text($d,'billing_note',0,300),dec($paid),text($d,'authorization_number',0,60)?:$a['authorization_number'],text($d,'guide_number',0,60)?:$a['guide_number'],$t,$a['id']]);
            trail($c,'insurance.authorization_updated','dt_insurance_authorization',(int)$a['id'],['status'=>[$a['status'],$status],'billing'=>[$a['billing_status'],$billing],'paid'=>dec($paid)]); return ['updated'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
