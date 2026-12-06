<?php
declare(strict_types=1);
// Agenda integrada e recepção. Estados: solicitado, confirmado, aguardando, em atendimento, realizado, faltou e cancelado,
// com transições autorizadas e histórico. Conflitos de profissional (inclusive nos produtos vinculados), sala e equipamento
// validados no servidor dentro da transação com trava do tenant. Cancelados continuam nos relatórios.
namespace VC\MG;

require_once __DIR__.'/Catalog.php';
require_once __DIR__.'/Integrations.php';
require_once __DIR__.'/Finance.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

/** Transições permitidas: estado atual => [ação => novo estado]. */
const TRANSITIONS=[
    'requested'=>['confirm'=>'confirmed','check_in'=>'waiting','cancel'=>'canceled','no_show'=>'no_show'],
    'confirmed'=>['check_in'=>'waiting','cancel'=>'canceled','no_show'=>'no_show'],
    'waiting'=>['start'=>'in_service','cancel'=>'canceled'],
    'in_service'=>['complete'=>'completed'],
    'completed'=>[], 'canceled'=>[],
    'no_show'=>['reopen'=>'confirmed'],
];
function history(array $c,int $appt,?string $from,string $to,string $action,string $reason=''): void {
    insert('mg_appointment_status_history',['tenant_id'=>$c['tenant_id'],'appointment_id'=>$appt,'from_status'=>$from,'to_status'=>$to,'action'=>$action,'reason'=>$reason,'actor_id'=>$c['id']]);
}
/** Profissional atende na unidade? (vínculo com todas ou com a unidade escolhida) */
function professionalInUnit(array $c,int $pro,int $unit): bool {
    $m=row('SELECT all_units FROM mg_memberships WHERE tenant_id=? AND user_id=?',[$c['tenant_id'],$pro]);
    return $m && ((bool)$m['all_units'] || (bool)scalar('SELECT 1 FROM mg_membership_units WHERE tenant_id=? AND user_id=? AND unit_id=?',[$c['tenant_id'],$pro,$unit]));
}
/** Dentro de alguma faixa? Sem faixas cadastradas = sem restrição. */
function withinHours(array $c,string $sql,array $args,string $start,string $end): bool {
    $rows=rows($sql,$args); if (!$rows) return true;
    $ls=utcToLocal($c,$start); $le=utcToLocal($c,$end); if ($ls->format('Y-m-d')!==$le->format('Y-m-d')) return false;
    $wd=(int)$ls->format('w'); $s=$ls->format('H:i:s'); $e=$le->format('H:i:s');
    foreach ($rows as $r) if ((int)$r['weekday']===$wd && $r['start_time']<=$s && $r['end_time']>=$e) return true;
    return false;
}
/** Todas as validações de conflito. Chamada dentro de write() (trava do tenant), portanto segura contra concorrência. */
function checkSlot(array $c,array $v,?int $exclude=null): void {
    $t=$c['tenant_id']; $ex=$exclude?' AND id<>'.(int)$exclude:''; $st="'requested','confirmed','waiting','in_service','completed'";
    $local=utcToLocal($c,$v['start_at'])->format('Y-m-d');
    if (scalar('SELECT 1 FROM mg_holidays WHERE tenant_id=? AND holiday_on=? AND (unit_id IS NULL OR unit_id=?)',[$t,$local,$v['unit_id']])) fail(409,'Data marcada como feriado nesta unidade.','holiday');
    if (!withinHours($c,'SELECT weekday,start_time,end_time FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id IS NULL',[$t,$v['unit_id']],$v['start_at'],$v['end_at'])) fail(409,'Fora do horário de funcionamento da unidade.','outside_hours');
    if ($v['kind']==='appointment') {
        if (!professionalInUnit($c,$v['professional_id'],$v['unit_id'])) fail(422,'O profissional não atende nesta unidade.','professional_unit');
        if (!withinHours($c,'SELECT weekday,start_time,end_time FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id=?',[$t,$v['unit_id'],$v['professional_id']],$v['start_at'],$v['end_at'])) fail(409,'Fora da jornada do profissional nesta unidade.','outside_hours');
    }
    // Profissional: bloqueios sempre impedem; atendimentos só podem se sobrepor como encaixe autorizado.
    $busy=row("SELECT id,kind FROM mg_appointments WHERE tenant_id=? AND professional_id=? AND status IN ($st) AND start_at<? AND end_at>?$ex ORDER BY kind='block' DESC LIMIT 1",[$t,$v['professional_id'],$v['end_at'],$v['start_at']]);
    if ($busy && ($busy['kind']==='block' || $v['kind']==='block' || !$v['is_fit_in'])) fail(409,$busy['kind']==='block'?'O profissional tem um bloqueio neste horário.':'O profissional já tem atendimento neste horário. Use encaixe, se for o caso.','schedule_conflict');
    if (!$v['is_fit_in'] && ($e=externalBusy($c,$v['professional_id'],$v['start_at'],$v['end_at']))) fail(409,'O profissional já tem atendimento neste horário no '.(\VC\SUITE_PRODUCTS[$e['origin']]['name']??'Vortexis Therapy').'.','schedule_conflict');
    foreach (['room_id'=>'A sala','equipment_id'=>'O equipamento'] as $col=>$label) {
        if (!$v[$col]) continue;
        $r=row('SELECT * FROM mg_resources WHERE tenant_id=? AND id=?',[$t,$v[$col]]);
        if (!$r['active'] || (int)$r['unit_id']!==$v['unit_id']) fail(422,"$label não pertence à unidade ou está inativo(a).");
        if ($r['availability']==='unavailable' || ($r['availability']==='maintenance' && (!$r['maintenance_until'] || $local<=$r['maintenance_until']))) fail(409,"$label {$r['name']} está indisponível ou em manutenção.",'resource_unavailable');
        if (!withinHours($c,'SELECT weekday,start_time,end_time FROM mg_resource_hours WHERE tenant_id=? AND resource_id=?',[$t,$r['id']],$v['start_at'],$v['end_at'])) fail(409,"$label {$r['name']} não está disponível neste horário.",'resource_unavailable');
        $used=(int)scalar("SELECT COUNT(*) FROM mg_appointments WHERE tenant_id=? AND (room_id=? OR equipment_id=?) AND status IN ($st) AND start_at<? AND end_at>?$ex",[$t,$r['id'],$r['id'],$v['end_at'],$v['start_at']]);
        if ($used>=(int)$r['capacity']) fail(409,"$label {$r['name']} já está reservado(a) neste horário.",'resource_conflict');
    }
}
function appointmentInput(array $c,array $d): array {
    $kind=choice($d['kind']??'appointment',['appointment','block']); $unit=assertUnit($c,$d['unit_id']??0); $pro=assertProfessional($c,$d['professional_id']??0);
    $service=null; $spec=idOrNull($d['specialty_id']??null); $duration=integer($d['duration_minutes']??0,0,720);
    if ($kind==='appointment') {
        $s=owned($c,'mg_services',$d['service_id']??0,'Serviço'); if (!$s['active']) fail(422,'Serviço inativo.'); $service=(int)$s['id']; $spec=$s['specialty_id']?(int)$s['specialty_id']:$spec;
        if (!$duration) $duration=(int)$s['duration_minutes']+(int)$s['interval_minutes'];
        if ($s['requires_room'] && !idOrNull($d['room_id']??null)) fail(422,'Este serviço exige sala.','validation',['room_id'=>'Obrigatório.']);
    } elseif ($duration<5) fail(422,'Informe a duração do bloqueio.');
    if ($spec) owned($c,'mg_specialties',$spec,'Especialidade');
    $start=localToUtc($c,$d['start_local']??null,'início');
    $room=idOrNull($d['room_id']??null); $eq=idOrNull($d['equipment_id']??null);
    foreach ([$room,$eq] as $r) if ($r) owned($c,'mg_resources',$r,'Recurso');
    if ($room && owned($c,'mg_resources',$room)['kind']!=='room') fail(422,'Sala inválida.'); if ($eq && owned($c,'mg_resources',$eq)['kind']!=='equipment') fail(422,'Equipamento inválido.');
    $patient=null; $insurer=null;
    if ($kind==='appointment') { $p=owned($c,'mg_patients',$d['patient_id']??0,'Paciente'); if ($p['status']!=='active') fail(422,'Paciente arquivado.'); $patient=(int)$p['id'];
        $insurer=array_key_exists('insurer_id',$d)?idOrNull($d['insurer_id']):($p['insurer_id']?(int)$p['insurer_id']:null); if ($insurer) owned($c,'mg_insurers',$insurer,'Convênio'); }
    $fit=$kind==='appointment' && flag($d,'is_fit_in');
    $note=text($d,'admin_note',0,300);
    return ['kind'=>$kind,'unit_id'=>$unit,'professional_id'=>$pro,'patient_id'=>$patient,'service_id'=>$service,'specialty_id'=>$spec,'room_id'=>$room,'equipment_id'=>$eq,'insurer_id'=>$insurer,
        'start_at'=>$start,'end_at'=>gmdate('Y-m-d H:i:s',strtotime($start.' UTC')+$duration*60),'is_fit_in'=>$fit?1:0,'admin_note'=>$note,'fit_reason'=>$fit?text($d,'fit_in_reason',5,300):''];
}
function createAppointment(array $c,array $v,?string $series=null,string $action='created'): int {
    checkSlot($c,$v);
    $price=$v['kind']==='appointment'?priceFor($c,$v['service_id'],$v['unit_id'],$v['professional_id'],$v['insurer_id'],utcToLocal($c,$v['start_at'])->format('Y-m-d'))['cents']:0;
    $row=array_diff_key($v,['fit_reason'=>1])+['tenant_id'=>$c['tenant_id'],'uid'=>uid(),'series_key'=>$series,'price'=>dec($price),'status'=>$v['kind']==='block'?'confirmed':'requested','created_by'=>$c['id']];
    $id=insert('mg_appointments',$row);
    history($c,$id,null,$row['status'],$action,$v['fit_reason']);
    trail($c,'appointment.'.$action,'mg_appointment',$id,['kind'=>$v['kind'],'fit_in'=>(bool)$v['is_fit_in'],'series'=>(bool)$series]);
    return $id;
}
/** Linha administrativa: o que recepção e gestão precisam, nada clínico. Profissional vê o próprio horário. */
function appointmentRows(array $c,string $where,array $args): array {
    return rows("SELECT a.id,a.uid,'management' origin,a.kind,a.series_key,a.unit_id,u.name unit_name,a.patient_id,p.name patient_name,p.phone patient_phone,a.professional_id,us.name professional_name,a.specialty_id,sp.name specialty_name,
        a.service_id,s.name service_name,a.room_id,r.name room_name,a.equipment_id,e.name equipment_name,a.insurer_id,i.name insurer_name,a.start_at,a.end_at,a.status,a.is_fit_in,a.arrived_at,a.price,a.admin_note,a.version
        FROM mg_appointments a JOIN mg_units u ON u.tenant_id=a.tenant_id AND u.id=a.unit_id JOIN users us ON us.id=a.professional_id LEFT JOIN mg_patients p ON p.tenant_id=a.tenant_id AND p.id=a.patient_id
        LEFT JOIN mg_specialties sp ON sp.tenant_id=a.tenant_id AND sp.id=a.specialty_id LEFT JOIN mg_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id LEFT JOIN mg_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id
        LEFT JOIN mg_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id LEFT JOIN mg_insurers i ON i.tenant_id=a.tenant_id AND i.id=a.insurer_id WHERE $where ORDER BY a.start_at,a.id LIMIT 3000",$args);
}
function scheduleFilter(array $c,array $q): array {
    [$from,$to]=period($c,$q,93); [$a,$b]=dayBounds($c,$from,$to); [$uw,$ua]=unitScope($c,'a.unit_id');
    $where="a.tenant_id=? AND a.start_at<? AND a.end_at>? AND $uw"; $args=array_merge([$c['tenant_id'],$b,$a],$ua);
    foreach (['unit_id','room_id','professional_id','specialty_id'] as $k) if (($q[$k]??'')!=='') { $where.=" AND a.$k=?"; $args[]=integer($q[$k]); }
    // Profissional sem permissão de agendar vê somente a própria agenda.
    if ($c['role']==='professional' && !can($c,'schedule.write')) { $where.=' AND a.professional_id=?'; $args[]=$c['id']; }
    return [$from,$to,$a,$b,$where,$args];
}
/** Efeitos ao realizar: consumo de pacote (idempotente), lançamento a receber e repasse congelado. */
function onComplete(array $c,array $a): void {
    if ($a['kind']!=='appointment') return;
    if ($a['package_id']) {
        $k=lockOwned($c,'mg_packages',(int)$a['package_id'],'Pacote');
        if (!scalar('SELECT 1 FROM mg_package_usage WHERE tenant_id=? AND appointment_id=?',[$c['tenant_id'],$a['id']])) {
            if ($k['status']!=='active' || (int)$k['used']>=(int)$k['sessions'] || $k['expires_on']<utcToLocal($c,$a['start_at'])->format('Y-m-d')) fail(409,'Pacote sem saldo, vencido ou cancelado.','package_unavailable');
            insert('mg_package_usage',['tenant_id'=>$c['tenant_id'],'package_id'=>$k['id'],'appointment_id'=>$a['id']]); query('UPDATE mg_packages SET used=used+1 WHERE tenant_id=? AND id=?',[$c['tenant_id'],$k['id']]);
        }
    } elseif (dbCents($a['price'])>0) createEntryForAppointment($c,$a);
    if (tenantSettings($c['tenant_id'])['payout_freeze']==='completion') accrueForAppointment($c,$a);
}

function scheduleRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id']; $get=$method==='GET';
    $need=function(string $p) use($c) { if (!can($c,$p)) fail(403,'Você não tem permissão para esta operação.','forbidden'); };
    if ($route==='appointments' && $get) {
        if (!can($c,'schedule.read') && !can($c,'reception.operate')) fail(403,'Sem permissão.','forbidden');
        [$from,$to,$a,$b,$where,$args]=scheduleFilter($c,$_GET);
        $items=appointmentRows($c,$where,$args);
        // Eventos dos produtos vinculados: somente leitura, com origem e identificador estável.
        $pro=($c['role']==='professional' && !can($c,'schedule.write'))?$c['id']:(($_GET['professional_id']??'')!==''?integer($_GET['professional_id']):null);
        $ext=($_GET['external']??'1')==='0'?[]:array_values(array_filter(externalEvents($c,$a,$b,$pro),fn($e)=>(($_GET['unit_id']??'')===''||$e['unit_id']===integer($_GET['unit_id'])) && (($_GET['specialty_id']??'')===''||$e['specialty_id']===integer($_GET['specialty_id'])) && ($_GET['room_id']??'')===''));
        return ['items'=>$items,'external'=>$ext,'from'=>$from,'to'=>$to,'statuses'=>STATUSES];
    }
    if ($route==='appointments' && $method==='POST') {
        $need('schedule.write'); $d=body(); $v=appointmentInput($c,$d);
        if ($v['is_fit_in'] && !isManager($c) && !can($c,'reception.operate')) fail(403,'Encaixe exige permissão da recepção ou da gestão.','forbidden');
        $pkg=idOrNull($d['package_id']??null);
        $rec=is_array($d['recurrence']??null)?$d['recurrence']:null;
        return write($c,function() use($c,$t,$v,$rec,$pkg) {
            if ($pkg) { $k=owned($c,'mg_packages',$pkg,'Pacote'); if ((int)$k['patient_id']!==$v['patient_id'] || (int)$k['service_id']!==$v['service_id'] || $k['status']!=='active') fail(422,'Pacote não corresponde ao paciente e serviço.'); }
            if (!$rec) { $id=createAppointment($c,$v); if ($pkg) query('UPDATE mg_appointments SET package_id=? WHERE tenant_id=? AND id=?',[$pkg,$t,$id]); return ['id'=>$id]; }
            // Recorrência semanal: tudo ou nada (qualquer conflito desfaz a série inteira).
            $days=array_values(array_unique(array_map('intval',is_array($rec['weekdays']??null)?$rec['weekdays']:[]))); $count=integer($rec['count']??0,2,52);
            if (!$days || array_filter($days,fn($x)=>$x<0||$x>6)) fail(422,'Escolha os dias da semana da recorrência.');
            $series=uid(); $ids=[]; $len=strtotime($v['end_at'].' UTC')-strtotime($v['start_at'].' UTC'); $cur=utcToLocal($c,$v['start_at']);
            for ($i=0;count($ids)<$count && $i<400;$i++) {
                $day=$cur->modify("+$i days"); if (!in_array((int)$day->format('w'),$days,true)) continue;
                $s=$day->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $ids[]=createAppointment($c,['start_at'=>$s,'end_at'=>gmdate('Y-m-d H:i:s',strtotime($s.' UTC')+$len)]+$v,$series,'created_series');
            }
            return ['ids'=>$ids,'series_key'=>$series];
        });
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $get) {
        if (!can($c,'schedule.read') && !can($c,'reception.operate')) fail(403,'Sem permissão.','forbidden');
        $x=appointmentRows($c,'a.tenant_id=? AND a.id=?',[$t,(int)$m[1]])[0]??fail(404,'Agendamento não encontrado.','not_found'); if (!unitAllowed($c,(int)$x['unit_id'])) fail(404,'Agendamento não encontrado.','not_found');
        if ($c['role']==='professional' && !can($c,'schedule.write') && (int)$x['professional_id']!==$c['id']) fail(404,'Agendamento não encontrado.','not_found');
        $x['history']=rows('SELECT h.from_status,h.to_status,h.action,h.reason,h.created_at,u.name actor_name FROM mg_appointment_status_history h JOIN users u ON u.id=h.actor_id WHERE h.tenant_id=? AND h.appointment_id=? ORDER BY h.id',[$t,$x['id']]);
        $x['actions']=array_keys(TRANSITIONS[$x['status']]); $x['billing']=can($c,'finance.read')?rows('SELECT id,amount,status,due_date FROM mg_billing_entries WHERE tenant_id=? AND appointment_id=?',[$t,$x['id']]):null;
        return $x;
    }
    // Transições de estado (recepção: confirmar, chegada, iniciar; profissional: iniciar/realizar os próprios).
    if (preg_match('#^appointments/(\d+)/(confirm|check_in|start|complete|cancel|no_show|reopen)$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2];
        return write($c,function() use($c,$t,$m,$d,$action) {
            $a=lockOwned($c,'mg_appointments',(int)$m[1],'Agendamento'); if (!unitAllowed($c,(int)$a['unit_id'])) fail(404,'Agendamento não encontrado.','not_found');
            if ((int)($d['version']??0)!==(int)$a['version']) fail(409,'O agendamento foi alterado por outra pessoa. Recarregue.','version_conflict');
            $own=(int)$a['professional_id']===$c['id'];
            $ok=match($action) { 'confirm','check_in'=>can($c,'schedule.write')||can($c,'reception.operate'), 'start','complete'=>can($c,'reception.operate')||$own, 'cancel'=>can($c,'schedule.write'), 'no_show'=>can($c,'reception.operate')||can($c,'schedule.write'), 'reopen'=>isManager($c) };
            if (!$ok) fail(403,'Você não pode fazer esta alteração.','forbidden');
            $to=TRANSITIONS[$a['status']][$action]??fail(422,'Transição não permitida a partir de "'.STATUSES[$a['status']].'".','invalid_transition');
            if ($a['kind']==='block' && $action!=='cancel') fail(422,'Bloqueios só podem ser cancelados.');
            if (in_array($action,['check_in','start','complete','no_show'],true) && strtotime($a['start_at'].' UTC')>time()+12*3600) fail(422,'Este registro só pode ser feito no dia do atendimento.');
            if ($action==='no_show' && strtotime($a['start_at'].' UTC')>time()) fail(422,'Falta só pode ser registrada depois do horário marcado.');
            $reason=in_array($action,['cancel','reopen'],true)?text($d,'reason',3,300):text($d,'reason',0,300);
            $arrived=$action==='check_in'?now():$a['arrived_at'];
            query('UPDATE mg_appointments SET status=?,arrived_at=?,version=version+1 WHERE tenant_id=? AND id=?',[$to,$arrived,$t,$a['id']]);
            history($c,(int)$a['id'],$a['status'],$to,$action,$reason);
            if ($to==='completed') onComplete($c,array_merge($a,['status'=>$to]));
            // Série: cancelar desta ocorrência em diante, sem apagar o histórico.
            $n=0; if ($action==='cancel' && flag($d,'series') && $a['series_key']) foreach (rows("SELECT id,status FROM mg_appointments WHERE tenant_id=? AND series_key=? AND start_at>? AND status IN ('requested','confirmed') FOR UPDATE",[$t,$a['series_key'],$a['start_at']]) as $s) { query("UPDATE mg_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$s['id']]); history($c,(int)$s['id'],$s['status'],'canceled','cancel_series',$reason); $n++; }
            trail($c,'appointment.'.$action,'mg_appointment',(int)$a['id'],['from'=>$a['status'],'to'=>$to,'series_canceled'=>$n]);
            return ['status'=>$to,'series_canceled'=>$n];
        });
    }
    // Remarcação: novo horário validado, o antigo fica cancelado com vínculo (histórico preservado).
    if (preg_match('#^appointments/(\d+)/reschedule$#',$route,$m) && $method==='POST') {
        $need('schedule.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $a=lockOwned($c,'mg_appointments',(int)$m[1],'Agendamento'); if (!unitAllowed($c,(int)$a['unit_id'])) fail(404,'Agendamento não encontrado.','not_found');
            if ((int)($d['version']??0)!==(int)$a['version']) fail(409,'O agendamento foi alterado por outra pessoa. Recarregue.','version_conflict');
            if (!in_array($a['status'],['requested','confirmed'],true) || $a['kind']!=='appointment') fail(422,'Só horários solicitados ou confirmados podem ser remarcados.');
            $base=['unit_id'=>$d['unit_id']??$a['unit_id'],'professional_id'=>$d['professional_id']??$a['professional_id'],'patient_id'=>$a['patient_id'],'service_id'=>$a['service_id'],'room_id'=>array_key_exists('room_id',$d)?$d['room_id']:$a['room_id'],
                'equipment_id'=>array_key_exists('equipment_id',$d)?$d['equipment_id']:$a['equipment_id'],'insurer_id'=>$a['insurer_id'],'start_local'=>$d['start_local']??null,'admin_note'=>$a['admin_note'],'duration_minutes'=>(strtotime($a['end_at'].' UTC')-strtotime($a['start_at'].' UTC'))/60];
            $v=appointmentInput($c,$base); $reason=text($d,'reason',3,300);
            query("UPDATE mg_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]); history($c,(int)$a['id'],$a['status'],'canceled','rescheduled',$reason);
            $id=createAppointment($c,$v,$a['series_key'],'rescheduled'); query('UPDATE mg_appointments SET rescheduled_from_id=?,package_id=? WHERE tenant_id=? AND id=?',[$a['id'],$a['package_id'],$t,$id]);
            return ['id'=>$id];
        });
    }
    // ---------- Recepção ----------
    if ($route==='reception' && $get) {
        $need('reception.operate'); $unit=assertUnit($c,$_GET['unit_id']??0); $day=dateValue($_GET['date']??today($c)); [$a,$b]=dayBounds($c,$day,$day);
        $items=appointmentRows($c,"a.tenant_id=? AND a.unit_id=? AND a.kind='appointment' AND a.start_at>=? AND a.start_at<?",[$t,$unit,$a,$b]);
        // Fila: aguardando por ordem de chegada; demais por horário. Sem dados clínicos.
        $queue=array_values(array_filter($items,fn($x)=>$x['status']==='waiting')); usort($queue,fn($x,$y)=>strcmp($x['arrived_at'],$y['arrived_at']));
        return ['date'=>$day,'unit_id'=>$unit,'queue'=>$queue,'expected'=>array_values(array_filter($items,fn($x)=>in_array($x['status'],['requested','confirmed'],true))),
            'in_service'=>array_values(array_filter($items,fn($x)=>$x['status']==='in_service')),'done'=>array_values(array_filter($items,fn($x)=>in_array($x['status'],['completed','no_show','canceled'],true))),
            'external'=>array_values(array_filter(externalEvents($c,$a,$b),fn($e)=>$e['unit_id']===$unit))];
    }
    // Disponibilidade: horários livres do profissional (e da sala) em um dia, considerando jornada, bloqueios e produtos vinculados.
    if ($route==='availability' && $get) {
        if (!can($c,'reception.operate') && !can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        $unit=assertUnit($c,$_GET['unit_id']??0); $pro=assertProfessional($c,$_GET['professional_id']??0); $svc=owned($c,'mg_services',$_GET['service_id']??0,'Serviço'); $day=dateValue($_GET['date']??today($c));
        $room=idOrNull($_GET['room_id']??null); $len=(int)$svc['duration_minutes']+(int)$svc['interval_minutes']; $wd=(int)(new \DateTimeImmutable($day))->format('w');
        $ranges=rows('SELECT TIME_FORMAT(start_time,"%H:%i") s,TIME_FORMAT(end_time,"%H:%i") e FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id=? AND weekday=?',[$t,$unit,$pro,$wd]) ?: rows('SELECT TIME_FORMAT(start_time,"%H:%i") s,TIME_FORMAT(end_time,"%H:%i") e FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id IS NULL AND weekday=?',[$t,$unit,$wd]);
        $free=[];
        foreach ($ranges as $r) for ($cur=strtotime("$day {$r['s']}"),$end=strtotime("$day {$r['e']}");$cur+$len*60<=$end;$cur+=15*60) {
            $v=['kind'=>'appointment','unit_id'=>$unit,'professional_id'=>$pro,'room_id'=>$room,'equipment_id'=>null,'is_fit_in'=>0,'start_at'=>localToUtc($c,date('Y-m-d\TH:i',$cur))];
            $v['end_at']=gmdate('Y-m-d H:i:s',strtotime($v['start_at'].' UTC')+$len*60);
            if (strtotime($v['start_at'].' UTC')<time()) continue;
            try { checkSlot($c,$v); $free[]=date('H:i',$cur); } catch (\VC\ApiError) {}
            if (count($free)>=48) break 2;
        }
        return ['date'=>$day,'slots'=>$free,'duration'=>$len,'note'=>$ranges?null:'Cadastre a jornada do profissional (ou o horário da unidade) para calcular a disponibilidade.'];
    }
    // ---------- Lista de espera ----------
    if ($route==='waitlist' && $get) { if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); [$w,$a]=unitScope($c,'w.unit_id');
        return ['items'=>rows("SELECT w.*,p.name patient_name,p.phone,u.name unit_name,s.name specialty_name,us.name professional_name FROM mg_waitlist w JOIN mg_patients p ON p.tenant_id=w.tenant_id AND p.id=w.patient_id LEFT JOIN mg_units u ON u.tenant_id=w.tenant_id AND u.id=w.unit_id LEFT JOIN mg_specialties s ON s.tenant_id=w.tenant_id AND s.id=w.specialty_id LEFT JOIN users us ON us.id=w.professional_id WHERE w.tenant_id=? AND w.status='waiting' AND (w.unit_id IS NULL OR $w) ORDER BY FIELD(w.priority,'high','normal','low'),w.id",array_merge([$t],$a))]; }
    if ($route==='waitlist' && $method==='POST') {
        $need('schedule.write'); $d=body(); $p=(int)owned($c,'mg_patients',$d['patient_id']??0,'Paciente')['id']; $unit=idOrNull($d['unit_id']??null); if ($unit) assertUnit($c,$unit); $spec=idOrNull($d['specialty_id']??null); if ($spec) owned($c,'mg_specialties',$spec,'Especialidade'); $pro=idOrNull($d['professional_id']??null); if ($pro) assertProfessional($c,$pro);
        return write($c,function() use($c,$t,$p,$unit,$spec,$pro,$d) { if (scalar("SELECT 1 FROM mg_waitlist WHERE tenant_id=? AND patient_id=? AND specialty_id<=>? AND status='waiting'",[$t,$p,$spec])) fail(409,'Paciente já está na lista de espera desta especialidade.');
            $id=insert('mg_waitlist',['tenant_id'=>$t,'patient_id'=>$p,'unit_id'=>$unit,'specialty_id'=>$spec,'professional_id'=>$pro,'priority'=>choice($d['priority']??'normal',['low','normal','high']),'preference'=>text($d,'preference',0,300),'created_by'=>$c['id']]); trail($c,'waitlist.added','mg_waitlist',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^waitlist/(\d+)/(schedule|cancel)$#',$route,$m) && $method==='POST') {
        $need('schedule.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $w=lockOwned($c,'mg_waitlist',(int)$m[1],'Item'); if ($w['status']!=='waiting') fail(422,'Item já encerrado.'); $appt=null;
            if ($m[2]==='schedule') { $a=owned($c,'mg_appointments',$d['appointment_id']??0,'Agendamento'); if ((int)$a['patient_id']!==(int)$w['patient_id']) fail(422,'O agendamento é de outro paciente.'); $appt=(int)$a['id']; }
            query('UPDATE mg_waitlist SET status=?,appointment_id=? WHERE tenant_id=? AND id=?',[$m[2]==='schedule'?'scheduled':'canceled',$appt,$t,$w['id']]); trail($c,'waitlist.'.$m[2],'mg_waitlist',(int)$w['id']); return ['status'=>$m[2]]; });
    }
    // ---------- Encaminhamentos internos ----------
    if ($route==='referrals' && $get) { $need('referrals'); $mine=$c['role']==='professional'&&!can($c,'schedule.write');
        return ['items'=>rows('SELECT r.id,r.patient_id,p.name patient_name,r.from_professional_id,uf.name from_name,r.to_specialty_id,s.name specialty_name,r.to_professional_id,ut.name to_name,r.priority,r.note,r.status,r.appointment_id,r.created_at FROM mg_referrals r JOIN mg_patients p ON p.tenant_id=r.tenant_id AND p.id=r.patient_id JOIN users uf ON uf.id=r.from_professional_id JOIN mg_specialties s ON s.tenant_id=r.tenant_id AND s.id=r.to_specialty_id LEFT JOIN users ut ON ut.id=r.to_professional_id WHERE r.tenant_id=?'.($mine?' AND (r.from_professional_id=? OR r.to_professional_id=?)':'').' ORDER BY r.status=\'open\' DESC,r.id DESC LIMIT 300',$mine?[$t,$c['id'],$c['id']]:[$t]),
            'note'=>'Encaminhamento é administrativo: não libera acesso a prontuários nem a dados de outros produtos. Não registre informação clínica.']; }
    if ($route==='referrals' && $method==='POST') {
        $need('referrals'); $d=body(); $p=(int)owned($c,'mg_patients',$d['patient_id']??0,'Paciente')['id']; $spec=(int)owned($c,'mg_specialties',$d['to_specialty_id']??0,'Especialidade')['id'];
        $from=$c['is_professional']?$c['id']:assertProfessional($c,$d['from_professional_id']??0); $to=idOrNull($d['to_professional_id']??null); if ($to) assertProfessional($c,$to);
        return write($c,function() use($c,$t,$p,$spec,$from,$to,$d) { $id=insert('mg_referrals',['tenant_id'=>$t,'patient_id'=>$p,'from_professional_id'=>$from,'to_specialty_id'=>$spec,'to_professional_id'=>$to,'priority'=>choice($d['priority']??'normal',['low','normal','high']),'note'=>text($d,'note',0,300)]); trail($c,'referral.created','mg_referral',$id,['to_specialty_id'=>$spec]); return ['id'=>$id]; });
    }
    if (preg_match('#^referrals/(\d+)/(schedule|decline|cancel)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) { $r=lockOwned($c,'mg_referrals',(int)$m[1],'Encaminhamento'); if ($r['status']!=='open') fail(422,'Encaminhamento já encerrado.');
            $ok=match($m[2]) { 'schedule'=>can($c,'schedule.write'), 'decline'=>(int)$r['to_professional_id']===$c['id']||isManager($c), 'cancel'=>(int)$r['from_professional_id']===$c['id']||isManager($c) }; if (!$ok) fail(403,'Sem permissão.','forbidden');
            $appt=null; if ($m[2]==='schedule') { $a=owned($c,'mg_appointments',$d['appointment_id']??0,'Agendamento'); if ((int)$a['patient_id']!==(int)$r['patient_id']) fail(422,'O agendamento é de outro paciente.'); $appt=(int)$a['id']; }
            $st=['schedule'=>'scheduled','decline'=>'declined','cancel'=>'canceled'][$m[2]]; query('UPDATE mg_referrals SET status=?,appointment_id=?,updated_at=? WHERE tenant_id=? AND id=?',[$st,$appt,now(),$t,$r['id']]); trail($c,'referral.'.$st,'mg_referral',(int)$r['id']); return ['status'=>$st]; });
    }
    // Lembrete manual sem conteúdo clínico (gera o texto; o envio por provedor é opcional via fila).
    if (preg_match('#^appointments/(\d+)/reminder$#',$route,$m) && $method==='POST') {
        if (!can($c,'reception.operate') && !can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        $a=appointmentRows($c,'a.tenant_id=? AND a.id=?',[$t,(int)$m[1]])[0]??fail(404,'Agendamento não encontrado.','not_found'); if (!unitAllowed($c,(int)$a['unit_id'])) fail(404,'Agendamento não encontrado.','not_found');
        $l=utcToLocal($c,$a['start_at']); $msg=strtr(tenantSettings($t)['reminder_template'],['{nome}'=>explode(' ',(string)$a['patient_name'])[0],'{data}'=>$l->format('d/m/Y'),'{hora}'=>$l->format('H:i'),'{unidade}'=>$a['unit_name']]);
        write($c,fn()=>trail($c,'appointment.reminder','mg_appointment',(int)$a['id']));
        return ['message'=>$msg,'whatsapp'=>$a['patient_phone']?waLink($a['patient_phone'],$msg):null];
    }
    fail(404,'Operação não encontrada.');
}
