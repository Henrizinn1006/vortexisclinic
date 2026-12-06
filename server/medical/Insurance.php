<?php
declare(strict_types=1);
// Convênios e guias: registros administrativos. Não há integração com operadoras (TISS/eletrônico) nem simulação de envio:
// "enviada" significa que a clínica enviou por fora do sistema. Pagamento e glosa são informados pela clínica.
namespace VC\MD;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const GUIDE_KINDS=['consulta'=>'Consulta','sadt'=>'SP/SADT','honorario'=>'Honorário','outro'=>'Outro'];
const GUIDE_STATUS=['open'=>'Aberta','sent'=>'Enviada (fora do sistema)','paid'=>'Paga','partial'=>'Paga parcialmente','denied'=>'Glosada','canceled'=>'Cancelada'];

function insuranceRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='insurers' && $method==='GET') { if (!can($c,'patients.read') && !can($c,'services.manage')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,name,registry,payment_days,active FROM md_insurers WHERE tenant_id=? ORDER BY active DESC,name',[$t])]; }
    if (($route==='insurers' || preg_match('#^insurers/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('services.manage'); $d=body(); $v=['name'=>text($d,'name',2,160),'registry'=>text($d,'registry',0,20),'payment_days'=>integer($d['payment_days']??30,0,365),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v) {
            if (scalar('SELECT 1 FROM md_insurers WHERE tenant_id=? AND name=? AND id<>?',[$t,$v['name'],(int)($m[1]??0)])) fail(409,'Convênio já cadastrado.');
            if (empty($m[1])) { $id=insert('md_insurers',$v+['tenant_id'=>$t]); trail($c,'insurer.created','md_insurer',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'md_insurers',(int)$m[1],'Convênio'); query('UPDATE md_insurers SET name=?,registry=?,payment_days=?,active=? WHERE tenant_id=? AND id=?',[$v['name'],$v['registry'],$v['payment_days'],$v['active'],$t,$o['id']]); trail($c,'insurer.updated','md_insurer',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    if ($route==='guides' && $method==='GET') {
        if (!can($c,'finance.read')) fail(403,'Sem permissão.','forbidden'); $w='g.tenant_id=?'; $a=[$t];
        foreach (['insurer_id','patient_id'] as $k) if (($_GET[$k]??'')!=='') { $w.=" AND g.$k=?"; $a[]=integer($_GET[$k]); }
        if (($_GET['status']??'')!=='') { $w.=' AND g.status=?'; $a[]=choice($_GET['status'],array_keys(GUIDE_STATUS)); }
        return ['items'=>rows("SELECT g.*,p.name patient_name,i.name insurer_name,a.start_at FROM md_insurance_guides g JOIN md_patients p ON p.tenant_id=g.tenant_id AND p.id=g.patient_id JOIN md_insurers i ON i.tenant_id=g.tenant_id AND i.id=g.insurer_id LEFT JOIN md_appointments a ON a.tenant_id=g.tenant_id AND a.id=g.appointment_id WHERE $w ORDER BY g.id DESC LIMIT 500",$a),'statuses'=>GUIDE_STATUS,'kinds'=>GUIDE_KINDS,
            'note'=>'Registro administrativo. O sistema não transmite guias às operadoras.'];
    }
    // Guia: uma por atendimento (chave única). Valor vem do agendamento quando houver.
    if ($route==='guides' && $method==='POST') {
        if (!can($c,'finance.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        $p=owned($c,'md_patients',$d['patient_id']??0,'Paciente'); $ins=owned($c,'md_insurers',$d['insurer_id']??($p['insurer_id']??0),'Convênio'); if (!$ins['active']) fail(422,'Convênio inativo.');
        $appt=idOrNull($d['appointment_id']??null); $amount=array_key_exists('amount',$d)&&$d['amount']!==''?cents($d['amount'],'valor'):null;
        return write($c,function() use($c,$t,$p,$ins,$appt,$amount,$d) {
            if ($appt) { $a=lockOwned($c,'md_appointments',$appt,'Agendamento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O agendamento é de outro paciente.');
                if (scalar('SELECT id FROM md_insurance_guides WHERE tenant_id=? AND appointment_id=?',[$t,$appt])) fail(409,'Já existe guia para este atendimento.'); $amount??=dbCents($a['price']); }
            $id=insert('md_insurance_guides',['tenant_id'=>$t,'patient_id'=>$p['id'],'insurer_id'=>$ins['id'],'appointment_id'=>$appt,'kind'=>choice($d['kind']??'consulta',array_keys(GUIDE_KINDS)),'number'=>text($d,'number',0,40),'authorization_code'=>text($d,'authorization_code',0,40),'amount'=>dec($amount??0),'note'=>text($d,'note',0,300),'created_by'=>$c['id']]);
            trail($c,'guide.created','md_insurance_guide',$id,['insurer_id'=>(int)$ins['id'],'appointment_id'=>$appt]); return ['id'=>$id];
        });
    }
    // Situação da guia: enviada, paga, paga parcialmente, glosada (motivo obrigatório) ou cancelada. Pagamento gera recebimento no financeiro.
    if (preg_match('#^guides/(\d+)$#',$route,$m) && $method==='POST') {
        if (!can($c,'finance.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $g=lockOwned($c,'md_insurance_guides',(int)$m[1],'Guia'); if ((int)$g['version']!==integer($d['version']??0)) fail(409,'A guia foi alterada. Recarregue.','version_conflict');
            if (in_array($g['status'],['paid','canceled'],true)) fail(422,'Guia encerrada.');
            $status=choice($d['status']??$g['status'],array_keys(GUIDE_STATUS)); $paid=array_key_exists('paid_amount',$d)?cents($d['paid_amount'],'valor pago'):dbCents($g['paid_amount']);
            if ($paid>dbCents($g['amount'])) fail(422,'O valor pago não pode passar do valor da guia.');
            if ($status==='paid' && $paid!==dbCents($g['amount'])) fail(422,'Para "Paga", informe o valor integral; use "Paga parcialmente" se houver diferença.');
            if ($status==='partial' && ($paid<=0 || $paid>=dbCents($g['amount']))) fail(422,'Pagamento parcial precisa de valor entre zero e o total.');
            $reason=text($d,'denial_reason',0,300); if ($status==='denied' && $reason==='') fail(422,'Informe o motivo da glosa.');
            $receivable=$g['receivable_id']?(int)$g['receivable_id']:null; $newPaid=$paid-dbCents($g['paid_amount']);
            if (in_array($status,['paid','partial'],true) && $newPaid>0) {
                // Recebimento do convênio entra no financeiro como cobrança + pagamento (idempotente pela guia e valor acumulado).
                if (!$receivable) { $on=today($c); $receivable=createReceivables($c,(int)$g['patient_id'],'Convênio: guia '.($g['number']?:'#'.$g['id']),dbCents($g['amount']),0,1,$on,$on,$g['appointment_id']?(int)$g['appointment_id']:null,null,null)[0]; query('UPDATE md_receivables SET insurer_id=? WHERE tenant_id=? AND id=?',[$g['insurer_id'],$t,$receivable]); }
                insert('md_payments',['tenant_id'=>$t,'receivable_id'=>$receivable,'amount'=>dec($newPaid),'method'=>'convenio','paid_on'=>dateValue($d['paid_on']??today($c)),'note'=>'Guia '.($g['number']?:'#'.$g['id']),'idempotency_key'=>'guide:'.$g['id'].':'.$paid,'created_by'=>$c['id']]);
            }
            query('UPDATE md_insurance_guides SET status=?,paid_amount=?,denial_reason=?,number=?,authorization_code=?,sent_on=?,closed_on=?,receivable_id=?,version=version+1 WHERE tenant_id=? AND id=?',
                [$status,dec($paid),$reason,array_key_exists('number',$d)?text($d,'number',0,40):$g['number'],array_key_exists('authorization_code',$d)?text($d,'authorization_code',0,40):$g['authorization_code'],$status==='sent'?today($c):$g['sent_on'],in_array($status,['paid','denied','canceled'],true)?today($c):null,$receivable,$t,$g['id']]);
            trail($c,'guide.updated','md_insurance_guide',(int)$g['id'],['status'=>[$g['status'],$status],'paid'=>dec($paid)]); return ['status'=>$status];
        });
    }
    fail(404,'Operação não encontrada.');
}
