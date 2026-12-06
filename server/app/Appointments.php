<?php
declare(strict_types=1);
namespace VC;
function appointmentTime(array $d): array {
    $value=text($d,'start_local',16,16); $tz=new \DateTimeZone(context()['tenant']['timezone']);
    $start=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,$tz);
    if (!$start || $start->format('Y-m-d\TH:i')!==$value || substr($value,0,4)<'2000' || substr($value,0,4)>'2100') fail(422,'Data ou horário inválido.');
    return [$start,integer($d['duration_minutes']??50,15,240)];
}
function checkConflict(int $professional,\DateTimeImmutable $local,int $duration,?int $exclude=null): array {
    $start=$local->setTimezone(new \DateTimeZone('UTC')); $end=$start->modify("+$duration minutes");
    $args=[context()['tenant_id'],$professional,$end->format('Y-m-d H:i:s'),$start->format('Y-m-d H:i:s')];
    $sql="SELECT id FROM appointments WHERE tenant_id=? AND professional_id=? AND start_at<? AND end_at>? AND status NOT IN ('canceled','rescheduled')";
    if ($exclude) { $sql.=' AND id<>?'; $args[]=$exclude; }
    if (scalar($sql.' LIMIT 1',$args)) fail(409,'Já existe um atendimento ou bloqueio neste horário. Nenhuma alteração foi salva.','schedule_conflict');
    return [$start->format('Y-m-d H:i:s'),$end->format('Y-m-d H:i:s')];
}
function appointmentEvent(int $id,string $action,array $details): void { $c=context(); insert('appointment_events',['tenant_id'=>$c['tenant_id'],'appointment_id'=>$id,'actor_id'=>$c['id'],'action'=>$action,'details'=>json($details)]); audit('appointment.'.$action,'appointment',$id); }
function packageCapacity(int $id,int $patient,int $newCount=1): array {
    $package=owned('packages',$id); if ((int)$package['patient_id']!==$patient) fail(422,'O pacote pertence a outro paciente.');
    $used=(int)scalar("SELECT COUNT(*) FROM appointments WHERE tenant_id=? AND package_id=? AND status NOT IN ('canceled','rescheduled')",[context()['tenant_id'],$id]);
    if ($used+$newCount>(int)$package['total_sessions']) fail(409,'O pacote não tem sessões disponíveis para este agendamento.','package_exhausted'); return $package;
}
function appointmentsRoute(string $route,string $method): mixed {
    $c=permit('appointments');
    if ($route==='appointments' && $method==='GET') {
        [$where,$args]=scope('a'); [$from,$to]=period($_GET,366); [$begin,$end]=utcBounds($from,$to);
        $where.=' AND a.start_at>=? AND a.start_at<?'; array_push($args,$begin,$end);
        if (!empty($_GET['patient_id'])) { $p=owned('patients',integer($_GET['patient_id'])); $where.=' AND a.patient_id=?'; $args[]=$p['id']; }
        if (!empty($_GET['professional_id'])) { professional(integer($_GET['professional_id'])); $where.=' AND a.professional_id=?'; $args[]=integer($_GET['professional_id']); }
        $items=rows("SELECT a.*,p.name patient_name,u.name professional_name FROM appointments a LEFT JOIN patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id JOIN users u ON u.id=a.professional_id WHERE $where ORDER BY a.start_at LIMIT 2001",$args);
        if (count($items)>2000) fail(422,'Reduza o período para carregar a agenda.'); return ['items'=>$items,'timezone'=>$c['tenant']['timezone']];
    }
    if ($route==='appointments' && $method==='POST') {
        $d=body(); $kind=choice($d['kind']??'session',['session','block']); $patient=$kind==='session'?owned('patients',integer($d['patient_id']??0)):null;
        $pro=$patient?(int)$patient['professional_id']:integer($d['professional_id']??$c['id']); professional($pro);
        if ($patient && $patient['status']!=='active') fail(422,'Reative o paciente antes de agendar.');
        [$local,$duration]=appointmentTime($d); $count=integer($d['recurrence_count']??1,1,52); $weeks=integer($d['recurrence_weeks']??1,1,4);
        $modality=choice($d['modality']??'presencial',['presencial','online']); $note=text($d,'administrative_note',0,500); $package=empty($d['package_id'])?null:integer($d['package_id']);
        if ($kind==='block' && $package) fail(422,'Bloqueios não usam pacotes.');
        return tx($c['tenant_id'],function() use($c,$d,$kind,$patient,$pro,$local,$duration,$count,$weeks,$modality,$note,$package){
            if ($package) packageCapacity($package,(int)$patient['id'],$count); $ids=[]; $series=$count>1?bin2hex(random_bytes(16)):null;
            for($i=0;$i<$count;$i++) {
                $date=$local->modify('+'.($i*$weeks).' weeks'); [$start,$end]=checkConflict($pro,$date,$duration);
                $id=insert('appointments',['tenant_id'=>$c['tenant_id'],'professional_id'=>$pro,'patient_id'=>$patient['id']??null,'kind'=>$kind,'start_at'=>$start,'end_at'=>$end,'modality'=>$modality,'administrative_note'=>$note,'recurrence_id'=>$series,'package_id'=>$package]); $ids[]=$id;
                appointmentEvent($id,'created',['start_at'=>$start,'end_at'=>$end,'recurrence_id'=>$series]);
                if ($patient && !$package && ($d['create_invoice']??false)===true) {
                    $amount=integer($d['amount_cents']??$patient['session_price_cents'],0,100000000);
                    insert('invoices',['tenant_id'=>$c['tenant_id'],'patient_id'=>$patient['id'],'professional_id'=>$pro,'appointment_id'=>$id,'description'=>'Sessão avulsa','amount_cents'=>$amount,'due_date'=>$date->format('Y-m-d')]);
                }
            } return ['ids'=>$ids];
        });
    }
    if (preg_match('#^appointments/(\d+)(?:/(status|reschedule))?$#',$route,$m)) {
        $id=integer($m[1]); $item=owned('appointments',$id);
        if ($method==='GET' && empty($m[2])) return ['appointment'=>$item,'events'=>rows('SELECT e.*,u.name actor_name FROM appointment_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.appointment_id=? ORDER BY e.id',[$c['tenant_id'],$id])];
        if ($method!=='POST' || empty($m[2])) fail(405,'Operação não permitida.'); $d=body(); $version=integer($d['version']??0);
        return tx($c['tenant_id'],function() use($m,$id,$d,$version,$c){
            $item=owned('appointments',$id); if ((int)$item['version']!==$version) fail(409,'O atendimento mudou. Recarregue os detalhes.','stale_version');
            if (!in_array($item['status'],['scheduled','confirmed'],true)) fail(409,'Este atendimento já foi encerrado. O histórico deve ser preservado.');
            $reason=text($d,'reason',3,300);
            if ($m[2]==='status') {
                $options=$item['kind']==='block'?['canceled']:['confirmed','completed','canceled','missed']; $status=choice($d['status']??'',$options);
                if ($status===$item['status']) fail(409,'O atendimento já tem este status.');
                if (in_array($status,['completed','missed'],true) && $item['start_at']>now()) fail(422,'Aguarde o horário da sessão para registrar comparecimento.');
                query('UPDATE appointments SET status=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$c['tenant_id'],$id]); appointmentEvent($id,'status_changed',['from'=>$item['status'],'to'=>$status,'reason'=>$reason]); return ['id'=>$id];
            }
            [$date,$duration]=appointmentTime($d); [$start,$end]=checkConflict((int)$item['professional_id'],$date,$duration,$id);
            query("UPDATE appointments SET status='rescheduled',version=version+1 WHERE tenant_id=? AND id=?",[$c['tenant_id'],$id]);
            $new=insert('appointments',['tenant_id'=>$c['tenant_id'],'professional_id'=>$item['professional_id'],'patient_id'=>$item['patient_id'],'kind'=>$item['kind'],'start_at'=>$start,'end_at'=>$end,'modality'=>$item['modality'],'administrative_note'=>$item['administrative_note'],'previous_id'=>$id,'package_id'=>$item['package_id']]);
            query('UPDATE invoices SET appointment_id=? WHERE tenant_id=? AND appointment_id=?',[$new,$c['tenant_id'],$id]);
            appointmentEvent($id,'rescheduled',['new_id'=>$new,'reason'=>$reason,'old_start'=>$item['start_at'],'new_start'=>$start]); appointmentEvent($new,'created_from_reschedule',['previous_id'=>$id]); return ['id'=>$new];
        });
    }
    fail(404,'Operação não encontrada.');
}
