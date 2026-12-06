<?php
declare(strict_types=1);
// Agenda do Physio: unidades, salas, equipamentos, jornadas, modalidades e sessões agendadas.
// Conflitos (profissional, sala e equipamento, com capacidade) validados no servidor sob trava do tenant.
namespace VC\PH;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const TRANSITIONS=['scheduled'=>['confirmed','in_progress','completed','canceled','no_show'],'confirmed'=>['scheduled','in_progress','completed','canceled','no_show'],'in_progress'=>['completed','canceled'],'completed'=>[],'canceled'=>[],'no_show'=>[],'rescheduled'=>[]];

function appointmentEvent(array $c,int $id,string $action,array $details=[]): void {
    insert('ph_appointment_events',['tenant_id'=>$c['tenant_id'],'appointment_id'=>$id,'actor_id'=>$c['id'],'action'=>$action,'details'=>json($details)]);
}
/** Capacidade: um fisioterapeuta pode atender N pacientes simultâneos (ex.: ginásio). Bloqueio ocupa a capacidade toda. */
function assertFree(array $c,int $professional,?int $room,?int $equipment,string $start,string $end,?int $exclude=null): void {
    $st="'".implode("','",ACTIVE_STATUSES)."'"; $ex=$exclude?' AND id<>'.(int)$exclude:''; $t=$c['tenant_id'];
    $cap=(int)(scalar('SELECT capacity FROM ph_memberships WHERE tenant_id=? AND user_id=?',[$t,$professional])?:1);
    if (scalar("SELECT 1 FROM ph_appointments WHERE tenant_id=? AND professional_id=? AND kind='block' AND status IN ($st) AND start_at<? AND end_at>?$ex LIMIT 1",[$t,$professional,$end,$start])) fail(409,'O fisioterapeuta tem um bloqueio neste horário.','schedule_conflict');
    $n=(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status IN ($st) AND start_at<? AND end_at>?$ex",[$t,$professional,$end,$start]);
    if ($n>=$cap) fail(409,$cap>1?"O fisioterapeuta já atinge a capacidade de $cap atendimento(s) simultâneo(s) neste horário.":'O fisioterapeuta já tem uma sessão neste horário.','schedule_conflict');
    foreach (['room'=>$room,'equipment'=>$equipment] as $kind=>$res) {
        if (!$res) continue; $col=$kind.'_id';
        $r=row('SELECT name,capacity,maintenance_until,active FROM ph_resources WHERE tenant_id=? AND id=?',[$t,$res]);
        $used=(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND $col=? AND status IN ($st) AND start_at<? AND end_at>?$ex",[$t,$res,$end,$start]);
        if ($used>=(int)$r['capacity']) fail(409,($kind==='room'?'A sala ':'O equipamento ').$r['name'].' já está reservado(a) neste horário.','schedule_conflict');
        if ($kind==='equipment' && $r['maintenance_until'] && utcToLocal($c,$start)->format('Y-m-d')<=$r['maintenance_until']) fail(409,'O equipamento '.$r['name'].' está em manutenção até '.brDate($r['maintenance_until']).'.','resource_unavailable');
    }
}
function assertWorkHours(array $c,int $professional,string $start,string $end): void {
    $hours=rows('SELECT weekday,start_time,end_time FROM ph_work_hours WHERE tenant_id=? AND professional_id=?',[$c['tenant_id'],$professional]);
    if (!$hours) return;
    $s=utcToLocal($c,$start); $e=utcToLocal($c,$end);
    if ($s->format('Y-m-d')!==$e->modify('-1 second')->format('Y-m-d')) fail(422,'A sessão precisa começar e terminar no mesmo dia.');
    $wd=(int)$s->format('w'); $from=$s->format('H:i:s'); $to=$e->format('H:i:s')==='00:00:00'?'24:00:00':$e->format('H:i:s');
    foreach ($hours as $h) if ((int)$h['weekday']===$wd && $h['start_time']<=$from && $h['end_time']>=$to) return;
    fail(422,'O horário está fora da jornada ou em intervalo do fisioterapeuta.','outside_hours');
}
function resourceValue(array $c,mixed $id,string $kind): ?int {
    $id=idOrNull($id); if (!$id) return null;
    $r=owned($c,'ph_resources',$id,$kind==='room'?'Sala':'Equipamento'); if ($r['kind']!==$kind || !$r['active']) fail(422,($kind==='room'?'Sala':'Equipamento').' inválido(a) ou inativo(a).');
    return $id;
}
function appointmentInput(array $c,array $d): array {
    $kind=choice($d['kind']??'appointment',['appointment','block']);
    $pro=assertProfessional($c,$d['professional_id']??0);
    $room=resourceValue($c,$d['room_id']??null,'room'); $equipment=resourceValue($c,$d['equipment_id']??null,'equipment');
    $start=localToUtc($c,$d['start_local']??'','início');
    $modality=null; $patient=null; $package=null; $auth=null; $plan=null; $price=0; $duration=integer($d['duration_minutes']??0,0,720);
    if ($kind==='appointment') {
        $patient=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); if ($patient['status']!=='active') fail(422,'Paciente arquivado. Restaure o cadastro antes de agendar.');
        $modality=owned($c,'ph_modalities',$d['modality_id']??0,'Modalidade'); if (!$modality['active']) fail(422,'Modalidade inativa.');
        $allowed=array_map('intval',query('SELECT professional_id FROM ph_modality_professionals WHERE tenant_id=? AND modality_id=?',[$c['tenant_id'],$modality['id']])->fetchAll(\PDO::FETCH_COLUMN));
        if ($allowed && !in_array($pro,$allowed,true)) fail(422,'Este fisioterapeuta não está habilitado para a modalidade.');
        if ($modality['requires_room'] && !$room) fail(422,'Esta modalidade exige uma sala.');
        if ($modality['equipment_id'] && !$equipment) $equipment=(int)$modality['equipment_id'];
        if (!$duration) $duration=(int)$modality['duration_minutes'];
        $package=idOrNull($d['patient_package_id']??null); $auth=idOrNull($d['authorization_id']??null);
        if ($package && $auth) fail(422,'Use pacote ou autorização de convênio, não os dois na mesma sessão.');
        $price=($package||$auth)?0:((array_key_exists('price',$d)&&$d['price']!==''&&$d['price']!==null)?cents($d['price'],'valor'):dbCents($modality['price']));
        $plan=idOrNull($d['plan_id']??null);
        if ($plan) { $p=owned($c,'ph_treatment_plans',$plan,'Plano'); if ((int)$p['patient_id']!==(int)$patient['id']) fail(422,'O plano é de outro paciente.'); if (!in_array($p['status'],['active','draft'],true)) fail(422,'O plano não está ativo.'); }
    }
    if ($duration<5) fail(422,'Informe a duração em minutos.');
    $end=gmdate('Y-m-d H:i:s',strtotime($start.' UTC')+$duration*60);
    return ['kind'=>$kind,'professional_id'=>$pro,'room_id'=>$room,'equipment_id'=>$equipment,'start_at'=>$start,'end_at'=>$end,'patient_id'=>$patient?(int)$patient['id']:null,'modality_id'=>$modality?(int)$modality['id']:null,
        'patient_package_id'=>$package,'authorization_id'=>$auth,'plan_id'=>$plan,'price'=>dec($price),'notes'=>text($d,'notes',0,500)];
}
function checkLinks(array $c,array $v,?int $exclude=null): void {
    $local=utcToLocal($c,$v['start_at'])->format('Y-m-d');
    if ($v['patient_package_id']) packageCheckSchedulable($c,lockOwned($c,'ph_patient_packages',$v['patient_package_id'],'Pacote'),(int)$v['patient_id'],$v['modality_id'],$local,$exclude);
    if ($v['authorization_id']) authorizationCheckSchedulable($c,lockOwned($c,'ph_authorizations',$v['authorization_id'],'Autorização'),(int)$v['patient_id'],$local,$exclude);
}
function appointmentRows(array $c,string $where,array $args,string $limit='LIMIT 2000'): array {
    return rows("SELECT a.id,a.kind,a.series_key,a.patient_id,a.professional_id,a.modality_id,a.room_id,a.equipment_id,a.plan_id,a.patient_package_id,a.authorization_id,a.start_at,a.end_at,a.status,a.attendance,a.price,a.notes,a.rescheduled_from_id,a.reminder_sent_at,a.version,
        pt.name patient_name,pt.phone patient_phone,md.name modality_name,u.name professional_name,r.name room_name,e.name equipment_name,r.unit_id,(SELECT s.id FROM ph_sessions s WHERE s.tenant_id=a.tenant_id AND s.appointment_id=a.id) session_id
        FROM ph_appointments a LEFT JOIN ph_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id LEFT JOIN ph_modalities md ON md.tenant_id=a.tenant_id AND md.id=a.modality_id
        JOIN users u ON u.id=a.professional_id LEFT JOIN ph_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN ph_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND $where ORDER BY a.start_at $limit",array_merge([$c['tenant_id']],$args));
}
function reminderText(array $c,array $a): string {
    $tpl=tenantSettings($c['tenant_id'])['reminder_template']; $local=utcToLocal($c,$a['start_at']); $first=explode(' ',trim((string)$a['patient_name']))[0];
    return strtr($tpl,['{nome}'=>$first,'{data}'=>$local->format('d/m/Y'),'{hora}'=>$local->format('H:i'),'{ambiente}'=>$c['tenant']['tenant_name']]);
}
function modalityRows(array $c,bool $activeOnly): array {
    $items=rows('SELECT m.*,e.name equipment_name FROM ph_modalities m LEFT JOIN ph_resources e ON e.tenant_id=m.tenant_id AND e.id=m.equipment_id WHERE m.tenant_id=?'.($activeOnly?' AND m.active=1':'').' ORDER BY m.active DESC,m.category,m.name',[$c['tenant_id']]);
    $pros=rows('SELECT modality_id,professional_id FROM ph_modality_professionals WHERE tenant_id=?',[$c['tenant_id']]);
    foreach ($items as &$p) $p['professional_ids']=array_map('intval',array_column(array_filter($pros,fn($x)=>(int)$x['modality_id']===(int)$p['id']),'professional_id'));
    return $items;
}
function scheduleRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Unidades e recursos ----------
    if ($route==='units' && $method==='GET') return ['items'=>rows('SELECT id,name,active FROM ph_units WHERE tenant_id=? ORDER BY active DESC,name',[$t])];
    if (($route==='units' || preg_match('#^units/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,100); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$active) {
            if (empty($m[1])) { $id=insert('ph_units',['tenant_id'=>$t,'name'=>$name]); trail($c,'unit.created','ph_unit',$id); return ['id'=>$id]; }
            $u=lockOwned($c,'ph_units',(int)$m[1],'Unidade'); query('UPDATE ph_units SET name=?,active=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$t,$u['id']]); trail($c,'unit.updated','ph_unit',(int)$u['id']); return ['id'=>(int)$u['id']];
        });
    }
    if ($route==='resources' && $method==='GET') {
        if (!can($c,'schedule.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT r.*,u.name unit_name FROM ph_resources r LEFT JOIN ph_units u ON u.tenant_id=r.tenant_id AND u.id=r.unit_id WHERE r.tenant_id=? ORDER BY r.kind,r.active DESC,r.name',[$t])];
    }
    if (($route==='resources' || preg_match('#^resources/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'ph_units',$unit,'Unidade');
        $mu=dateValue($d['maintenance_until']??null,true); $next=dateValue($d['next_maintenance_on']??null,true);
        $v=['name'=>text($d,'name',2,100),'unit_id'=>$unit,'capacity'=>integer($d['capacity']??1,1,50),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0,'maintenance_until'=>$mu,'maintenance_note'=>text($d,'maintenance_note',0,300),'next_maintenance_on'=>$next];
        return write($c,function() use($c,$t,$m,$d,$v) {
            if (empty($m[1])) { $id=insert('ph_resources',$v+['tenant_id'=>$t,'kind'=>choice($d['kind']??'',['room','equipment'])]); trail($c,'resource.created','ph_resource',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'ph_resources',(int)$m[1],'Recurso'); $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE ph_resources SET $sets WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'resource.updated','ph_resource',(int)$o['id'],['maintenance_until'=>$v['maintenance_until'],'active'=>$v['active']]); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Modalidades ----------
    if ($route==='modalities' && $method==='GET') {
        if (!can($c,'modalities.manage') && !can($c,'schedule.read') && !can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>modalityRows($c,!can($c,'modalities.manage') || ($_GET['active']??'')==='1')];
    }
    if (($route==='modalities' || preg_match('#^modalities/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('modalities.manage'); $d=body();
        $eq=resourceValue($c,$d['equipment_id']??null,'equipment');
        $v=['name'=>text($d,'name',2,160),'category'=>text($d,'category',0,80),'description'=>text($d,'description',0,4000),'duration_minutes'=>integer($d['duration_minutes']??0,5,720),
            'price'=>dec(cents($d['price']??'0','preço')),'requires_room'=>flag($d,'requires_room')?1:0,'equipment_id'=>$eq,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        $pros=$d['professional_ids']??[]; if (!is_array($pros)) fail(422,'Profissionais inválidos.'); $valid=professionalIds($t); $pros=array_values(array_unique(array_map(fn($x)=>integer($x),$pros)));
        foreach ($pros as $p) if (!in_array($p,$valid,true)) fail(422,'Fisioterapeuta inválido para esta modalidade.');
        return write($c,function() use($c,$t,$m,$d,$v,$pros) {
            if (empty($m[1])) $id=insert('ph_modalities',$v+['tenant_id'=>$t]);
            else {
                $o=lockOwned($c,'ph_modalities',(int)$m[1],'Modalidade'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'A modalidade foi alterada por outra pessoa. Recarregue.','version_conflict');
                $id=(int)$o['id']; $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
                query("UPDATE ph_modalities SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$id]));
                query('DELETE FROM ph_modality_professionals WHERE tenant_id=? AND modality_id=?',[$t,$id]);
            }
            foreach ($pros as $p) insert('ph_modality_professionals',['tenant_id'=>$t,'modality_id'=>$id,'professional_id'=>$p]);
            trail($c,empty($m[1])?'modality.created':'modality.updated','ph_modality',$id,['price'=>$v['price']]); return ['id'=>$id];
        });
    }
    // ---------- Jornada ----------
    if ($route==='hours' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $pro=assertProfessional($c,$_GET['professional_id']??0);
        return ['items'=>rows("SELECT weekday,TIME_FORMAT(start_time,'%H:%i') start,TIME_FORMAT(end_time,'%H:%i') end FROM ph_work_hours WHERE tenant_id=? AND professional_id=? ORDER BY weekday,start_time",[$t,$pro])];
    }
    if ($route==='hours' && $method==='POST') {
        $d=body(); $pro=assertProfessional($c,$d['professional_id']??0);
        if (!can($c,'settings.manage') && !($pro===$c['id'] && can($c,'schedule.write'))) fail(403,'Somente gestores ou o próprio fisioterapeuta alteram a jornada.','forbidden');
        $slots=$d['slots']??[]; if (!is_array($slots) || count($slots)>42) fail(422,'Jornada inválida.'); $clean=[];
        foreach ($slots as $s) {
            if (!is_array($s)) fail(422,'Intervalo inválido.'); $wd=integer($s['weekday']??-1,0,6); $a=$s['start']??''; $b=$s['end']??'';
            if (!is_string($a)||!is_string($b)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$a)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$b)||$b<=$a) fail(422,'Use horários HH:MM com fim após o início.');
            foreach ($clean as $o) if ($o[0]===$wd && $o[1]<$b && $o[2]>$a) fail(422,'Há intervalos sobrepostos no mesmo dia.');
            $clean[]=[$wd,$a,$b];
        }
        return write($c,function() use($c,$t,$pro,$clean) {
            query('DELETE FROM ph_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$pro]);
            foreach ($clean as [$wd,$a,$b]) insert('ph_work_hours',['tenant_id'=>$t,'professional_id'=>$pro,'weekday'=>$wd,'start_time'=>$a.':00','end_time'=>$b.':00']);
            trail($c,'schedule.hours_updated','user',$pro,['intervals'=>count($clean)]); return ['saved'=>count($clean)];
        });
    }
    // ---------- Agendamentos ----------
    if ($route==='appointments' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        [$from,$to]=period($c,$_GET,62); [$a,$b]=dayBounds($c,$from,$to);
        $where='a.start_at<? AND a.end_at>?'; $args=[$b,$a];
        foreach (['professional_id'=>'a.professional_id','room_id'=>'a.room_id','equipment_id'=>'a.equipment_id','modality_id'=>'a.modality_id','patient_id'=>'a.patient_id','unit_id'=>'r.unit_id'] as $k=>$col) if (($_GET[$k]??'')!=='') { $where.=" AND $col=?"; $args[]=integer($_GET[$k]); }
        if (($_GET['status']??'')!=='') { $where.=' AND a.status=?'; $args[]=choice($_GET['status'],array_keys(TRANSITIONS)); }
        if (($_GET['include_inactive']??'')!=='1') $where.=" AND a.status<>'rescheduled'";
        return ['items'=>appointmentRows($c,$where,$args),'from'=>$from,'to'=>$to];
    }
    if ($route==='appointments' && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão para agendar.','forbidden');
        $d=body(); $v=appointmentInput($c,$d);
        // Recorrência semanal: todas as ocorrências são validadas antes; se uma conflitar, nenhuma é criada.
        $rec=$d['recurrence']??null; $starts=[$v['start_at']];
        if (is_array($rec) && $v['kind']==='appointment') {
            $days=$rec['weekdays']??[]; $count=integer($rec['count']??1,1,60);
            if (!is_array($days) || !$days) fail(422,'Escolha os dias da semana da recorrência.');
            $days=array_values(array_unique(array_map(fn($x)=>integer($x,0,6),$days)));
            $first=utcToLocal($c,$v['start_at']); $time=$first->format('H:i'); $starts=[]; $cursor=$first;
            for ($i=0; count($starts)<$count && $i<400; $i++, $cursor=$cursor->modify('+1 day')) if (in_array((int)$cursor->format('w'),$days,true)) $starts[]=localToUtc($c,$cursor->format('Y-m-d').'T'.$time);
            if (count($starts)<$count) fail(422,'Não foi possível gerar todas as ocorrências.');
        }
        $len=strtotime($v['end_at'].' UTC')-strtotime($v['start_at'].' UTC');
        return write($c,function() use($c,$t,$v,$starts,$len) {
            $series=count($starts)>1?bin2hex(random_bytes(16)):null; $ids=[];
            foreach ($starts as $i=>$s) {
                $row=$v; $row['start_at']=$s; $row['end_at']=gmdate('Y-m-d H:i:s',strtotime($s.' UTC')+$len);
                try {
                    checkLinks($c,$row);
                    if ($row['kind']==='appointment') assertWorkHours($c,$row['professional_id'],$row['start_at'],$row['end_at']);
                    assertFree($c,$row['professional_id'],$row['room_id'],$row['equipment_id'],$row['start_at'],$row['end_at']);
                } catch (\VC\ApiError $e) { if ($series) fail($e->status,'Ocorrência '.($i+1).' ('.utcToLocal($c,$s)->format('d/m/Y H:i').'): '.$e->getMessage().' Nenhuma sessão da série foi criada.',$e->slug); throw $e; }
                $id=insert('ph_appointments',$row+['tenant_id'=>$t,'created_by'=>$c['id'],'series_key'=>$series]);
                appointmentEvent($c,$id,'created',['start_at'=>$row['start_at'],'kind'=>$row['kind'],'series'=>$series?($i+1).'/'.count($starts):null]); $ids[]=$id;
            }
            trail($c,'appointment.created','ph_appointment',$ids[0],['kind'=>$v['kind'],'occurrences'=>count($ids)]);
            return ['id'=>$ids[0],'ids'=>$ids,'series_key'=>$series];
        });
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items) fail(404,'Agendamento não encontrado.','not_found'); $a=$items[0];
        $a['events']=rows('SELECT e.action,e.details,e.created_at,u.name actor_name FROM ph_appointment_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.appointment_id=? ORDER BY e.id',[$t,$a['id']]);
        $a['receivable_id']=can($c,'finance.read')?scalar('SELECT id FROM ph_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL ORDER BY id LIMIT 1',[$t,$a['id']]):null;
        $a['transitions']=TRANSITIONS[$a['status']]; $a['consumed']=consumedNet($c,(int)$a['id'])>0;
        $a['series_future']=$a['series_key']?(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND series_key=? AND start_at>=? AND status IN ('scheduled','confirmed')",[$t,$a['series_key'],$a['start_at']]):0;
        $a['plan_title']=$a['plan_id']?scalar('SELECT title FROM ph_treatment_plans WHERE tenant_id=? AND id=?',[$t,$a['plan_id']]):null;
        return $a;
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $a=lockOwned($c,'ph_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (in_array($a['status'],['completed','canceled','no_show','rescheduled'],true)) fail(422,'Agendamentos encerrados não podem ser editados.');
            $room=array_key_exists('room_id',$d)?resourceValue($c,$d['room_id'],'room'):($a['room_id']?(int)$a['room_id']:null);
            $eq=array_key_exists('equipment_id',$d)?resourceValue($c,$d['equipment_id'],'equipment'):($a['equipment_id']?(int)$a['equipment_id']:null);
            if ($room!==($a['room_id']?(int)$a['room_id']:null) || $eq!==($a['equipment_id']?(int)$a['equipment_id']:null)) assertFree($c,(int)$a['professional_id'],$room,$eq,$a['start_at'],$a['end_at'],(int)$a['id']);
            $plan=array_key_exists('plan_id',$d)?idOrNull($d['plan_id']):($a['plan_id']?(int)$a['plan_id']:null);
            if ($plan) { $p=owned($c,'ph_treatment_plans',$plan,'Plano'); if ((int)$p['patient_id']!==(int)$a['patient_id']) fail(422,'O plano é de outro paciente.'); }
            $price=($a['patient_package_id']||$a['authorization_id'])?'0.00':(array_key_exists('price',$d)?dec(cents($d['price'],'valor')):$a['price']);
            query('UPDATE ph_appointments SET notes=?,room_id=?,equipment_id=?,plan_id=?,price=?,version=version+1 WHERE tenant_id=? AND id=?',[text($d,'notes',0,500),$room,$eq,$plan,$price,$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'updated',['room_id'=>$room,'equipment_id'=>$eq,'price'=>$price]); trail($c,'appointment.updated','ph_appointment',(int)$a['id']); return ['updated'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); $status=choice($d['status']??'',['scheduled','confirmed','in_progress','completed','canceled','no_show']); $reason=text($d,'reason',0,300);
        if (!can($c,'schedule.write') && !($c['is_professional'] && in_array($status,['in_progress','completed'],true))) fail(403,'Sem permissão.','forbidden');
        $charge=flag($d,'create_receivable'); $series=flag($d,'apply_to_series');
        return write($c,function() use($c,$t,$m,$d,$status,$reason,$charge,$series) {
            $a=lockOwned($c,'ph_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if ($a['kind']!=='appointment') fail(422,'Bloqueios são removidos pela opção Remover bloqueio.');
            if (!in_array($status,TRANSITIONS[$a['status']],true)) fail(422,'Mudança de status não permitida a partir do estado atual.');
            if (in_array($status,['canceled','no_show'],true) && $reason==='') fail(422,'Informe o motivo.');
            if (!isManager($c) && $c['role']==='professional' && (int)$a['professional_id']!==$c['id'] && in_array($status,['in_progress','completed'],true)) fail(403,'Somente o fisioterapeuta da sessão conclui este horário.','forbidden');
            if (in_array($status,['completed','no_show'],true) && $a['start_at']>now()) fail(422,'Não é possível concluir ou registrar falta antes do horário.');
            $result=['status'=>$status];
            $attendance=match($status){'completed','in_progress'=>'present','no_show'=>'absent',default=>$a['attendance']};
            if (in_array($status,['completed','no_show','canceled'],true)) $result['consumed']=consumeFor($c,$a,$status);
            if ($status==='completed') {
                commissionOnCompletion($c,$a);
                if ($charge && !$a['patient_package_id'] && !$a['authorization_id'] && dbCents($a['price'])>0 && can($c,'finance.write') && !scalar('SELECT id FROM ph_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL',[$t,$a['id']])) {
                    $name=(string)scalar('SELECT name FROM ph_modalities WHERE tenant_id=? AND id=?',[$t,$a['modality_id']]); $local=utcToLocal($c,$a['start_at'])->format('Y-m-d');
                    $result['receivable_ids']=createReceivables($c,(int)$a['patient_id'],'Sessão: '.$name,dbCents($a['price']),0,1,$local,$local,(int)$a['id'],null,(int)$a['professional_id']);
                }
            }
            query('UPDATE ph_appointments SET status=?,attendance=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$attendance,$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'status',['from'=>$a['status'],'to'=>$status,'reason'=>$reason]); trail($c,'appointment.status','ph_appointment',(int)$a['id'],['from'=>$a['status'],'to'=>$status]);
            // Cancelamento da série: somente ocorrências futuras ainda abertas, sem consumo de pacote.
            if ($status==='canceled' && $series && $a['series_key']) {
                $n=0; foreach (rows("SELECT id FROM ph_appointments WHERE tenant_id=? AND series_key=? AND id<>? AND start_at>? AND status IN ('scheduled','confirmed') FOR UPDATE",[$t,$a['series_key'],$a['id'],$a['start_at']]) as $o) { query("UPDATE ph_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$o['id']]); appointmentEvent($c,(int)$o['id'],'status',['from'=>'scheduled','to'=>'canceled','reason'=>$reason,'series'=>true]); $n++; }
                $result['series_canceled']=$n;
            }
            return $result;
        });
    }
    if (preg_match('#^appointments/(\d+)/cancel-block$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) {
            $a=lockOwned($c,'ph_appointments',(int)$m[1],'Bloqueio'); if ($a['kind']!=='block' || $a['status']==='canceled') fail(422,'Bloqueio inválido.');
            query("UPDATE ph_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'block_removed'); trail($c,'appointment.block_removed','ph_appointment',(int)$a['id']); return ['removed'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/reopen$#',$route,$m) && $method==='POST') {
        if (!isManager($c)) fail(403,'Somente gestores podem reabrir uma sessão encerrada.','forbidden');
        $d=body(); $reason=text($d,'reason',5,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $a=lockOwned($c,'ph_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (!in_array($a['status'],['completed','no_show','canceled'],true)) fail(422,'Somente sessões concluídas, com falta ou canceladas podem ser reabertas.');
            if ($a['status']==='canceled' && $a['start_at']>now()) assertFree($c,(int)$a['professional_id'],$a['room_id']?(int)$a['room_id']:null,$a['equipment_id']?(int)$a['equipment_id']:null,$a['start_at'],$a['end_at'],(int)$a['id']);
            $restored=reverseFor($c,$a,$reason); $paid=commissionCancel($c,'appointment_id',(int)$a['id']);
            query("UPDATE ph_appointments SET status='confirmed',attendance='',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'reopened',['reason'=>$reason,'from'=>$a['status'],'restored'=>$restored]); trail($c,'appointment.reopened','ph_appointment',(int)$a['id'],['restored'=>$restored,'paid_commissions'=>$paid]);
            return ['reopened'=>true,'balance_restored'=>$restored,'paid_commissions_to_review'=>$paid];
        });
    }
    if (preg_match('#^appointments/(\d+)/reschedule$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body(); $reason=text($d,'reason',0,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $old=lockOwned($c,'ph_appointments',(int)$m[1],'Agendamento'); if ((int)$old['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (!in_array($old['status'],['scheduled','confirmed'],true) || $old['kind']!=='appointment') fail(422,'Somente horários agendados ou confirmados podem ser reagendados.');
            $v=appointmentInput($c,['kind'=>'appointment','patient_id'=>$old['patient_id'],'modality_id'=>$old['modality_id'],'professional_id'=>$d['professional_id']??$old['professional_id'],'room_id'=>array_key_exists('room_id',$d)?$d['room_id']:$old['room_id'],'equipment_id'=>array_key_exists('equipment_id',$d)?$d['equipment_id']:$old['equipment_id'],
                'start_local'=>$d['start_local']??'','duration_minutes'=>$d['duration_minutes']??intdiv(strtotime($old['end_at'].' UTC')-strtotime($old['start_at'].' UTC'),60),'price'=>$old['price'],'patient_package_id'=>$old['patient_package_id'],'authorization_id'=>$old['authorization_id'],'plan_id'=>$old['plan_id'],'notes'=>$old['notes']]);
            checkLinks($c,$v,(int)$old['id']); assertWorkHours($c,$v['professional_id'],$v['start_at'],$v['end_at']); assertFree($c,$v['professional_id'],$v['room_id'],$v['equipment_id'],$v['start_at'],$v['end_at'],(int)$old['id']);
            query("UPDATE ph_appointments SET status='rescheduled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$old['id']]);
            $id=insert('ph_appointments',$v+['tenant_id'=>$t,'created_by'=>$c['id'],'rescheduled_from_id'=>$old['id'],'series_key'=>$old['series_key']]);
            appointmentEvent($c,(int)$old['id'],'rescheduled',['to'=>$id,'reason'=>$reason]); appointmentEvent($c,$id,'created',['from'=>(int)$old['id'],'start_at'=>$v['start_at']]);
            trail($c,'appointment.rescheduled','ph_appointment',(int)$old['id'],['new_id'=>$id]); return ['id'=>$id];
        });
    }
    if (preg_match('#^appointments/(\d+)/reminder$#',$route,$m)) {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items || $items[0]['kind']!=='appointment') fail(404,'Agendamento não encontrado.','not_found'); $a=$items[0];
        $consent=scalar("SELECT granted FROM ph_consents WHERE tenant_id=? AND patient_id=? AND kind='whatsapp' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$a['patient_id']]);
        $text=reminderText($c,$a);
        if ($method==='GET') return ['text'=>$text,'whatsapp_url'=>$a['patient_phone']?waLink($a['patient_phone'],$text):'','consent'=>$consent===false?null:(bool)$consent,'sent_at'=>$a['reminder_sent_at']];
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$a) { query('UPDATE ph_appointments SET reminder_sent_at=? WHERE tenant_id=? AND id=?',[now(),$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'reminder_marked'); return ['marked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
