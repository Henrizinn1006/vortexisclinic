<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/Finance.php';
function reportData(array $input): array {
    [$from,$to]=period($input);[$begin,$end]=utcBounds($from,$to);[$where,$args]=scope('a');$tenant=context()['tenant_id'];
    $patient=empty($input['patient_id'])?null:integer($input['patient_id']);if($patient){owned('patients',$patient);$where.=' AND a.patient_id=?';$args[]=$patient;}
    $appointments=rows("SELECT a.id,a.professional_id,a.start_at,a.status,u.name professional_name FROM appointments a JOIN users u ON u.id=a.professional_id WHERE $where AND a.kind='session' AND a.start_at>=? AND a.start_at<? ORDER BY a.start_at LIMIT 20001",array_merge($args,[$begin,$end]));
    if(count($appointments)>20000)fail(422,'Reduza o período do relatório.');
    [$pw,$pa]=scope('pay');if($patient){$pw.=' AND pay.patient_id=?';$pa[]=$patient;}
    $payments=rows("SELECT pay.id,pay.paid_date,pay.amount_cents,pay.method,p.name patient_name FROM payments pay JOIN patients p ON p.tenant_id=pay.tenant_id AND p.id=pay.patient_id WHERE $pw AND pay.reversed_at IS NULL AND pay.paid_date>=? AND pay.paid_date<=? ORDER BY pay.paid_date LIMIT 20001",array_merge($pa,[$from,$to]));
    if(count($payments)>20000)fail(422,'Reduza o período financeiro.');
    $series=[];$cursor=new \DateTimeImmutable(substr($from,0,7).'-01');$last=substr($to,0,7);
    while($cursor->format('Y-m')<=$last){$key=$cursor->format('Y-m');$series[$key]=['month'=>$key,'completed'=>0,'canceled'=>0,'missed'=>0,'received_cents'=>0];$cursor=$cursor->modify('+1 month');}
    $professionals=[];$totals=['completed'=>0,'canceled'=>0,'missed'=>0,'scheduled'=>0,'confirmed'=>0,'rescheduled'=>0];$tz=new \DateTimeZone(context()['tenant']['timezone']);
    foreach($appointments as $a){$month=(new \DateTimeImmutable($a['start_at'],new \DateTimeZone('UTC')))->setTimezone($tz)->format('Y-m');$totals[$a['status']]++;if(isset($series[$month][$a['status']]))$series[$month][$a['status']]++;
        if(!isset($professionals[$a['professional_id']]))$professionals[$a['professional_id']]=['id'=>(int)$a['professional_id'],'name'=>$a['professional_name'],'completed'=>0,'total'=>0];$professionals[$a['professional_id']]['total']++;if($a['status']==='completed')$professionals[$a['professional_id']]['completed']++;
    }
    foreach($payments as $p)$series[substr($p['paid_date'],0,7)]['received_cents']+=(int)$p['amount_cents'];
    [$patientWhere,$patientArgs]=scope();if($patient){$patientWhere.=' AND id=?';$patientArgs[]=$patient;}
    $invoices=invoiceRows($patient);
    return ['period'=>[$from,$to],'series'=>array_values($series),'professionals'=>array_values($professionals),'payments'=>$payments,'invoices'=>$invoices,'metrics'=>array_merge($totals,['active_patients'=>(int)scalar("SELECT COUNT(*) FROM patients WHERE $patientWhere AND status='active'",$patientArgs),'new_patients'=>(int)scalar("SELECT COUNT(*) FROM patients WHERE $patientWhere AND created_at>=? AND created_at<?",array_merge($patientArgs,[$begin,$end])),'received_cents'=>array_sum(array_column($payments,'amount_cents')),'pending_cents'=>array_sum(array_column($invoices,'balance_cents')),'pending_invoices'=>count(array_filter($invoices,fn($i)=>$i['balance_cents']>0))])];
}
function reportsRoute(string $route,string $method): mixed {
    $c=permit($route==='dashboard'?'patients':'reports');if($method!=='GET')fail(405,'Método não permitido.');
    if($route==='dashboard'){
        $today=localToday();$month=substr($today,0,8).'01';$report=reportData(['from'=>$month,'to'=>$today]);$six=(new \DateTimeImmutable($month))->modify('-5 months')->format('Y-m-d');$chart=reportData(['from'=>$six,'to'=>$today]);
        [$where,$args]=scope('a');[$start,$end]=utcBounds($today,$today);
        $report['metrics']['today_sessions']=(int)scalar("SELECT COUNT(*) FROM appointments a WHERE $where AND a.kind='session' AND a.status IN ('scheduled','confirmed') AND a.start_at>=? AND a.start_at<?",array_merge($args,[$start,$end]));
        $report['metrics']['upcoming_week']=(int)scalar("SELECT COUNT(*) FROM appointments a WHERE $where AND a.kind='session' AND a.status IN ('scheduled','confirmed') AND a.start_at>=? AND a.start_at<?",array_merge($args,[now(),gmdate('Y-m-d H:i:s',time()+7*86400)]));
        $upcoming=rows("SELECT a.id,a.patient_id,a.professional_id,a.start_at,a.end_at,a.modality,a.status,p.name patient_name,u.name professional_name FROM appointments a JOIN patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id JOIN users u ON u.id=a.professional_id WHERE $where AND a.kind='session' AND a.status IN ('scheduled','confirmed') AND a.start_at>=? ORDER BY a.start_at LIMIT 6",array_merge($args,[now()]));
        return ['metrics'=>$report['metrics'],'series'=>$chart['series'],'upcoming'=>$upcoming,'date'=>$today];
    }
    $report=reportData($_GET);
    if($route==='reports')return $report;
    if($route==='reports/export'){
        recentAuth();$format=choice($_GET['format']??'csv',['csv','pdf']);$type=choice($_GET['type']??'activity',['activity','finance']);
        $items=[];
        if($type==='activity'){$columns=['Mês','Realizadas','Canceladas','Faltas','Recebido (R$)'];foreach($report['series'] as $m)$items[]=[$m['month'],$m['completed'],$m['canceled'],$m['missed'],number_format($m['received_cents']/100,2,',','.')];}
        else{$columns=['Data','Paciente','Forma','Recebido (R$)'];foreach($report['payments'] as $p)$items[]=[$p['paid_date'],$p['patient_name'],$p['method'],number_format($p['amount_cents']/100,2,',','.')];}
        tx($c['tenant_id'],fn()=>audit('report.exported','report',null,['type'=>$type,'format'=>$format,'period'=>$report['period']]));require_once __DIR__.'/Export.php';
        if($format==='csv')csvDownload($columns,$items,'relatorio-'.$type.'.csv');
        pdfDownload($type==='activity'?'Atendimentos e evolução financeira':'Recebimentos por período',$columns,$items,'relatorio-'.$type.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
