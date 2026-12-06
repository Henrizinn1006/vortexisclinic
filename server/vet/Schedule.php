<?php
declare(strict_types=1);
// Agenda do Vet: unidades, feriados, lista de espera, jornadas, serviços, modalidade (consultório, remoto, visita domiciliar, escolar
// ou comunitária, quando autorizada) e atendimentos agendadas. Conflitos (profissional, sala, equipamento e recursos reservados, com capacidade)
// validados no servidor sob trava do tenant. Endereço do animal nunca é copiado para a agenda.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Resources.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const MODES=['presencial'=>'Presencial'];   // teleconsulta fora do MVP
/** Fluxo: solicitado/agendado -> confirmado -> aguardando (check-in na recepção) -> em atendimento (veterinário abre o atendimento) -> concluído (só após documentar). */
const TRANSITIONS=['scheduled'=>['confirmed','waiting','canceled','no_show'],'confirmed'=>['scheduled','waiting','canceled','no_show'],'waiting'=>['in_progress','canceled','no_show'],'in_progress'=>['completed'],'completed'=>[],'canceled'=>[],'no_show'=>[],'rescheduled'=>[]];

function appointmentEvent(array $c,int $id,string $action,array $details=[]): void {
    insert('vt_appointment_events',['tenant_id'=>$c['tenant_id'],'appointment_id'=>$id,'actor_id'=>$c['id'],'action'=>$action,'details'=>json($details)]);
}
/** Capacidade: um veterinário(a) pode atender N animais simultâneos (ex.: atendimento em grupo). Bloqueio ocupa a capacidade toda. */
function assertFree(array $c,int $professional,?int $room,?int $equipment,string $start,string $end,?int $exclude=null): void {
    $st="'".implode("','",ACTIVE_STATUSES)."'"; $ex=$exclude?' AND id<>'.(int)$exclude:''; $t=$c['tenant_id'];
    $cap=(int)(scalar('SELECT capacity FROM vt_memberships WHERE tenant_id=? AND user_id=?',[$t,$professional])?:1);
    if (scalar("SELECT 1 FROM vt_appointments WHERE tenant_id=? AND professional_id=? AND kind='block' AND status IN ($st) AND start_at<? AND end_at>?$ex LIMIT 1",[$t,$professional,$end,$start])) fail(409,'O veterinário(a) tem um bloqueio neste horário.','schedule_conflict');
    // Intervalo mínimo entre atendimentos (configuração do ambiente) também conta como ocupado.
    $gap=(int)tenantSettings($t)['default_interval_minutes'];
    $n=(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND professional_id=? AND kind='appointment' AND status IN ($st) AND start_at<DATE_ADD(?,INTERVAL $gap MINUTE) AND DATE_ADD(end_at,INTERVAL $gap MINUTE)>?$ex",[$t,$professional,$end,$start]);
    if ($n>=$cap) fail(409,$cap>1?"O(a) veterinário(a) já atinge a capacidade de $cap atendimento(s) simultâneo(s) neste horário.":'O(a) veterinário(a) já tem um atendimento neste horário.','schedule_conflict');
    // Sala e equipamento usam a mesma regra dos recursos compartilhados: agendamentos, reservas e empréstimos somam na capacidade.
    foreach ([$room,$equipment] as $res) if ($res) assertResourceFree($c,row('SELECT * FROM vt_resources WHERE tenant_id=? AND id=?',[$t,$res]),$start,$end,1,$exclude);
}
function assertWorkHours(array $c,int $professional,string $start,string $end): void {
    $hours=rows('SELECT weekday,start_time,end_time FROM vt_work_hours WHERE tenant_id=? AND professional_id=?',[$c['tenant_id'],$professional]);
    if (!$hours) return;
    $s=utcToLocal($c,$start); $e=utcToLocal($c,$end);
    if ($s->format('Y-m-d')!==$e->modify('-1 second')->format('Y-m-d')) fail(422,'O atendimento precisa começar e terminar no mesmo dia.');
    $wd=(int)$s->format('w'); $from=$s->format('H:i:s'); $to=$e->format('H:i:s')==='00:00:00'?'24:00:00':$e->format('H:i:s');
    foreach ($hours as $h) if ((int)$h['weekday']===$wd && $h['start_time']<=$from && $h['end_time']>=$to) return;
    fail(422,'O horário está fora da jornada ou em intervalo do veterinário(a).','outside_hours');
}
/** Sala (kind room) ou equipamento principal do horário (equipamento, material ou tecnologia assistiva). */
function resourceValue(array $c,mixed $id,string $kind): ?int {
    $id=idOrNull($id); if (!$id) return null;
    $r=owned($c,'vt_resources',$id,$kind==='room'?'Sala':'Equipamento');
    $ok=$kind==='room'?$r['kind']==='room':in_array($r['kind'],['equipment','material','assistive'],true);
    if (!$ok || !$r['active']) fail(422,($kind==='room'?'Sala':'Equipamento').' inválido(a) ou inativo(a).');
    return $id;
}
function appointmentInput(array $c,array $d): array {
    $kind=choice($d['kind']??'appointment',['appointment','block']);
    $pro=assertProfessional($c,$d['professional_id']??0);
    $room=resourceValue($c,$d['room_id']??null,'room'); $equipment=resourceValue($c,$d['equipment_id']??null,'equipment');
    $start=localToUtc($c,$d['start_local']??'','início');
    $service=null; $patient=null; $package=null; $location=''; $mode='presencial'; $url=''; $price=0; $isReturn=false; $duration=integer($d['duration_minutes']??0,0,720);
    if ($kind==='appointment') {
        $patient=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); if ($patient['status']!=='active') fail(422,'Animal arquivado. Restaure o cadastro antes de agendar.');
        $service=owned($c,'vt_services',$d['service_id']??0,'Serviço'); if (!$service['active']) fail(422,'Serviço inativo.');
        $allowed=array_map('intval',query('SELECT professional_id FROM vt_service_professionals WHERE tenant_id=? AND service_id=?',[$c['tenant_id'],$service['id']])->fetchAll(\PDO::FETCH_COLUMN));
        if ($allowed && !in_array($pro,$allowed,true)) fail(422,'Este veterinário(a) não está habilitado para o serviço.');
        if ($service['requires_room'] && !$room) fail(422,'Este serviço exige uma sala.');
        if ($service['equipment_id'] && !$equipment) $equipment=(int)$service['equipment_id'];
        if (!$duration) $duration=(int)$service['duration_minutes'];
        $package=idOrNull($d['animal_package_id']??null);
        $mode='presencial'; $location='';
        $isReturn=flag($d,'is_return');
        $price=$package?0:((array_key_exists('price',$d)&&$d['price']!==''&&$d['price']!==null)?cents($d['price'],'valor'):dbCents($service['price']));
    }
    if ($duration<5) fail(422,'Informe a duração em minutos.');
    $end=gmdate('Y-m-d H:i:s',strtotime($start.' UTC')+$duration*60);
    return ['kind'=>$kind,'professional_id'=>$pro,'room_id'=>$room,'equipment_id'=>$equipment,'start_at'=>$start,'end_at'=>$end,'animal_id'=>$patient?(int)$patient['id']:null,'service_id'=>$service?(int)$service['id']:null,
        'animal_package_id'=>$package,'is_return'=>$isReturn?1:0,'location'=>$location,'mode'=>$mode,'meeting_url'=>$url,'price'=>dec($price),'notes'=>text($d,'notes',0,500)];
}
function checkLinks(array $c,array $v,?int $exclude=null): void {
    $local=utcToLocal($c,$v['start_at'])->format('Y-m-d');
    // Feriados cadastrados bloqueiam atendimentos (gerais ou da unidade da sala). Bloqueios de agenda continuam permitidos.
    if ($v['kind']==='appointment') { $unit=$v['room_id']?scalar('SELECT unit_id FROM vt_resources WHERE tenant_id=? AND id=?',[$c['tenant_id'],$v['room_id']]):null;
        $h=row('SELECT name FROM vt_holidays WHERE tenant_id=? AND holiday_on=? AND (unit_id IS NULL OR unit_id <=> ?) LIMIT 1',[$c['tenant_id'],$local,$unit]); if ($h) fail(409,'Data marcada como feriado: '.$h['name'].'.','holiday'); }
    if ($v['animal_package_id']) packageCheckSchedulable($c,lockOwned($c,'vt_animal_packages',$v['animal_package_id'],'Pacote'),(int)$v['animal_id'],$v['service_id'],$local,$exclude);
}
function appointmentRows(array $c,string $where,array $args,string $limit='LIMIT 2000'): array {
    return rows("SELECT a.id,a.kind,a.series_key,a.animal_id,a.professional_id,a.service_id,a.room_id,a.equipment_id,a.animal_package_id,a.is_return,a.arrived_at,a.mode,a.location,a.meeting_url,a.start_at,a.end_at,a.status,a.attendance,a.price,a.notes,a.rescheduled_from_id,a.reminder_sent_at,a.version,
        pt.name animal_name,(SELECT g.phone FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=a.tenant_id AND l.animal_id=a.animal_id AND l.revoked_at IS NULL AND l.can_receive_info=1 ORDER BY l.is_primary DESC,l.id LIMIT 1) tutor_phone,(SELECT g.name FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=a.tenant_id AND l.animal_id=a.animal_id AND l.revoked_at IS NULL ORDER BY l.is_primary DESC,l.id LIMIT 1) tutor_name,md.name service_name,u.name professional_name,r.name room_name,e.name equipment_name,r.unit_id,(SELECT x.id FROM vt_encounters x WHERE x.tenant_id=a.tenant_id AND x.appointment_id=a.id LIMIT 1) encounter_id,(SELECT x.status FROM vt_encounters x WHERE x.tenant_id=a.tenant_id AND x.appointment_id=a.id LIMIT 1) encounter_status
        FROM vt_appointments a LEFT JOIN vt_animals pt ON pt.tenant_id=a.tenant_id AND pt.id=a.animal_id LEFT JOIN vt_services md ON md.tenant_id=a.tenant_id AND md.id=a.service_id
        JOIN users u ON u.id=a.professional_id LEFT JOIN vt_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id LEFT JOIN vt_resources e ON e.tenant_id=a.tenant_id AND e.id=a.equipment_id WHERE a.tenant_id=? AND $where ORDER BY a.start_at $limit",array_merge([$c['tenant_id']],$args));
}
/** Lembrete sem detalhes clínicos: só primeiro nome do tutor, nome do animal, data, hora e clínica. */
function reminderText(array $c,array $a): string {
    $tpl=tenantSettings($c['tenant_id'])['reminder_template']; $local=utcToLocal($c,$a['start_at']); $first=explode(' ',trim((string)($a['tutor_name']??'')))[0];
    return strtr($tpl,['{nome}'=>$first,'{animal}'=>$a['animal_name'],'{data}'=>$local->format('d/m/Y'),'{hora}'=>$local->format('H:i'),'{ambiente}'=>$c['tenant']['tenant_name']]);
}
function serviceRows(array $c,bool $activeOnly): array {
    $items=rows('SELECT m.*,e.name equipment_name FROM vt_services m LEFT JOIN vt_resources e ON e.tenant_id=m.tenant_id AND e.id=m.equipment_id WHERE m.tenant_id=?'.($activeOnly?' AND m.active=1':'').' ORDER BY m.active DESC,m.category,m.name',[$c['tenant_id']]);
    $pros=rows('SELECT service_id,professional_id FROM vt_service_professionals WHERE tenant_id=?',[$c['tenant_id']]);
    foreach ($items as &$p) $p['professional_ids']=array_map('intval',array_column(array_filter($pros,fn($x)=>(int)$x['service_id']===(int)$p['id']),'professional_id'));
    return $items;
}
function scheduleRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Unidades e recursos ----------
    if ($route==='units' && $method==='GET') return ['items'=>rows('SELECT id,name,active FROM vt_units WHERE tenant_id=? ORDER BY active DESC,name',[$t])];
    if (($route==='units' || preg_match('#^units/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,100); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$active) {
            if (empty($m[1])) { $id=insert('vt_units',['tenant_id'=>$t,'name'=>$name]); trail($c,'unit.created','vt_unit',$id); return ['id'=>$id]; }
            $u=lockOwned($c,'vt_units',(int)$m[1],'Unidade'); query('UPDATE vt_units SET name=?,active=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$t,$u['id']]); trail($c,'unit.updated','vt_unit',(int)$u['id']); return ['id'=>(int)$u['id']];
        });
    }
    // ---------- Tipo de atendimentos ----------
    if ($route==='services' && $method==='GET') {
        if (!can($c,'services.manage') && !can($c,'schedule.read') && !can($c,'packages.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>serviceRows($c,!can($c,'services.manage') || ($_GET['active']??'')==='1')];
    }
    if (($route==='services' || preg_match('#^services/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('services.manage'); $d=body();
        $eq=resourceValue($c,$d['equipment_id']??null,'equipment');
        $v=['name'=>text($d,'name',2,160),'category'=>text($d,'category',0,80),'description'=>text($d,'description',0,4000),'duration_minutes'=>integer($d['duration_minutes']??0,5,720),
            'price'=>dec(cents($d['price']??'0','preço')),'requires_room'=>flag($d,'requires_room')?1:0,'equipment_id'=>$eq,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        $pros=$d['professional_ids']??[]; if (!is_array($pros)) fail(422,'Profissionais inválidos.'); $valid=professionalIds($t); $pros=array_values(array_unique(array_map(fn($x)=>integer($x),$pros)));
        foreach ($pros as $p) if (!in_array($p,$valid,true)) fail(422,'Veterinário(a) inválido para esto tipo de atendimento.');
        return write($c,function() use($c,$t,$m,$d,$v,$pros) {
            if (empty($m[1])) $id=insert('vt_services',$v+['tenant_id'=>$t]);
            else {
                $o=lockOwned($c,'vt_services',(int)$m[1],'Tipo de atendimento'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'O tipo de atendimento foi alterado por outra pessoa. Recarregue.','version_conflict');
                $id=(int)$o['id']; $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
                query("UPDATE vt_services SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$id]));
                query('DELETE FROM vt_service_professionals WHERE tenant_id=? AND service_id=?',[$t,$id]);
            }
            foreach ($pros as $p) insert('vt_service_professionals',['tenant_id'=>$t,'service_id'=>$id,'professional_id'=>$p]);
            trail($c,empty($m[1])?'service.created':'service.updated','vt_service',$id,['price'=>$v['price']]); return ['id'=>$id];
        });
    }
    // ---------- Jornada ----------
    if ($route==='hours' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $pro=assertProfessional($c,$_GET['professional_id']??0);
        return ['items'=>rows("SELECT weekday,TIME_FORMAT(start_time,'%H:%i') start,TIME_FORMAT(end_time,'%H:%i') end FROM vt_work_hours WHERE tenant_id=? AND professional_id=? ORDER BY weekday,start_time",[$t,$pro])];
    }
    if ($route==='hours' && $method==='POST') {
        $d=body(); $pro=assertProfessional($c,$d['professional_id']??0);
        if (!can($c,'settings.manage') && !($pro===$c['id'] && can($c,'schedule.write'))) fail(403,'Somente gestores ou o próprio veterinário(a) alteram a jornada.','forbidden');
        $slots=$d['slots']??[]; if (!is_array($slots) || count($slots)>42) fail(422,'Jornada inválida.'); $clean=[];
        foreach ($slots as $s) {
            if (!is_array($s)) fail(422,'Intervalo inválido.'); $wd=integer($s['weekday']??-1,0,6); $a=$s['start']??''; $b=$s['end']??'';
            if (!is_string($a)||!is_string($b)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$a)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$b)||$b<=$a) fail(422,'Use horários HH:MM com fim após o início.');
            foreach ($clean as $o) if ($o[0]===$wd && $o[1]<$b && $o[2]>$a) fail(422,'Há intervalos sobrepostos no mesmo dia.');
            $clean[]=[$wd,$a,$b];
        }
        return write($c,function() use($c,$t,$pro,$clean) {
            query('DELETE FROM vt_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$pro]);
            foreach ($clean as [$wd,$a,$b]) insert('vt_work_hours',['tenant_id'=>$t,'professional_id'=>$pro,'weekday'=>$wd,'start_time'=>$a.':00','end_time'=>$b.':00']);
            trail($c,'schedule.hours_updated','user',$pro,['intervals'=>count($clean)]); return ['saved'=>count($clean)];
        });
    }
    // ---------- Agendamentos ----------
    if ($route==='appointments' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        [$from,$to]=period($c,$_GET,62); [$a,$b]=dayBounds($c,$from,$to);
        $where='a.start_at<? AND a.end_at>?'; $args=[$b,$a];
        foreach (['professional_id'=>'a.professional_id','room_id'=>'a.room_id','equipment_id'=>'a.equipment_id','service_id'=>'a.service_id','animal_id'=>'a.animal_id','unit_id'=>'r.unit_id'] as $k=>$col) if (($_GET[$k]??'')!=='') { $where.=" AND $col=?"; $args[]=integer($_GET[$k]); }
        if (($_GET['status']??'')!=='') { $where.=' AND a.status=?'; $args[]=choice($_GET['status'],array_keys(TRANSITIONS)); }
        if (($_GET['include_inactive']??'')!=='1') $where.=" AND a.status<>'rescheduled'";
        return ['items'=>appointmentRows($c,$where,$args),'from'=>$from,'to'=>$to,'modes'=>MODES];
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
                } catch (\VC\ApiError $e) { if ($series) fail($e->status,'Ocorrência '.($i+1).' ('.utcToLocal($c,$s)->format('d/m/Y H:i').'): '.$e->getMessage().' Nenhuma atendimento da série foi criada.',$e->slug); throw $e; }
                $id=insert('vt_appointments',$row+['tenant_id'=>$t,'created_by'=>$c['id'],'series_key'=>$series]); if ($row['animal_id']) addCareTeam($c,(int)$row['animal_id'],(int)$row['professional_id']);
                appointmentEvent($c,$id,'created',['start_at'=>$row['start_at'],'kind'=>$row['kind'],'series'=>$series?($i+1).'/'.count($starts):null]); $ids[]=$id;
            }
            trail($c,'appointment.created','vt_appointment',$ids[0],['kind'=>$v['kind'],'occurrences'=>count($ids)]);
            return ['id'=>$ids[0],'ids'=>$ids,'series_key'=>$series];
        });
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items) fail(404,'Agendamento não encontrado.','not_found'); $a=$items[0];
        $a['events']=rows('SELECT e.action,e.details,e.created_at,u.name actor_name FROM vt_appointment_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.appointment_id=? ORDER BY e.id',[$t,$a['id']]);
        $a['receivable_id']=can($c,'finance.read')?scalar('SELECT id FROM vt_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL ORDER BY id LIMIT 1',[$t,$a['id']]):null;
        $a['transitions']=TRANSITIONS[$a['status']]; $a['consumed']=consumedNet($c,(int)$a['id'])>0;
        $a['series_future']=$a['series_key']?(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND series_key=? AND start_at>=? AND status IN ('scheduled','confirmed')",[$t,$a['series_key'],$a['start_at']]):0;
        return $a;
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $a=lockOwned($c,'vt_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (in_array($a['status'],['completed','canceled','no_show','rescheduled'],true)) fail(422,'Agendamentos encerrados não podem ser editados.');
            $room=array_key_exists('room_id',$d)?resourceValue($c,$d['room_id'],'room'):($a['room_id']?(int)$a['room_id']:null);
            $eq=array_key_exists('equipment_id',$d)?resourceValue($c,$d['equipment_id'],'equipment'):($a['equipment_id']?(int)$a['equipment_id']:null);
            if ($room!==($a['room_id']?(int)$a['room_id']:null) || $eq!==($a['equipment_id']?(int)$a['equipment_id']:null)) assertFree($c,(int)$a['professional_id'],$room,$eq,$a['start_at'],$a['end_at'],(int)$a['id']);
            $price=$a['animal_package_id']?'0.00':(array_key_exists('price',$d)?dec(cents($d['price'],'valor')):$a['price']);
            $url=array_key_exists('meeting_url',$d)?text($d,'meeting_url',0,500):$a['meeting_url']; if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || !str_starts_with($url,'https://'))) fail(422,'Use um link https:// para a sala virtual.');
            query('UPDATE vt_appointments SET notes=?,room_id=?,equipment_id=?,meeting_url=?,price=?,version=version+1 WHERE tenant_id=? AND id=?',[text($d,'notes',0,500),$a['mode']==='online'?null:$room,$a['mode']==='online'?null:$eq,$url,$price,$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'updated',['room_id'=>$room,'equipment_id'=>$eq,'price'=>$price]); trail($c,'appointment.updated','vt_appointment',(int)$a['id']); return ['updated'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); $status=choice($d['status']??'',['scheduled','confirmed','waiting','in_progress','completed','canceled','no_show']); $reason=text($d,'reason',0,300);
        // Recepção: confirmar, chegada (aguardando), falta, cancelar. Abrir e concluir o atendimento é do veterinário do atendimento.
        if (in_array($status,['in_progress','completed'],true)) { if (!$c['is_professional'] || !can($c,'clinical.write')) fail(403,'Somente o(a) veterinário(a) abre e conclui o atendimento.','forbidden'); if (!$c['mfa_ok']) fail(428,'Confirme o segundo fator.','mfa_required'); }
        elseif ($status==='waiting') { if (!can($c,'reception.operate')) fail(403,'Sem permissão para registrar chegada.','forbidden'); }
        elseif (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        $charge=flag($d,'create_receivable'); $series=flag($d,'apply_to_series');
        return write($c,function() use($c,$t,$m,$d,$status,$reason,$charge,$series) {
            $a=lockOwned($c,'vt_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if ($a['kind']!=='appointment') fail(422,'Bloqueios são removidos pela opção Remover bloqueio.');
            if (!in_array($status,TRANSITIONS[$a['status']],true)) fail(422,'Mudança de status não permitida a partir do estado atual.');
            if (in_array($status,['canceled','no_show'],true) && $reason==='') fail(422,'Informe o motivo.');
            if ((int)$a['professional_id']!==$c['id'] && in_array($status,['in_progress','completed'],true)) fail(403,'Somente o veterinário(a) do atendimento conclui este horário.','forbidden');
            if (in_array($status,['completed','no_show'],true) && $a['start_at']>now()) fail(422,'Não é possível concluir ou registrar falta antes do horário.');
            $result=['status'=>$status];
            if ($status==='waiting' && strtotime($a['start_at'].' UTC')>time()+12*3600) fail(422,'A chegada só pode ser registrada no dia do atendimento.');
            // Encerramento após documentação: o atendimento clínica (prontuário) precisa estar finalizada.
            if ($status==='completed' && scalar("SELECT status FROM vt_encounters WHERE tenant_id=? AND appointment_id=?",[$t,$a['id']])!=='final') fail(422,'Finalize o registro do atendimento no prontuário antes de concluir o atendimento.','encounter_required');
            $attendance=match($status){'completed','in_progress','waiting'=>'present','no_show'=>'absent',default=>$a['attendance']};
            if (in_array($status,['completed','no_show','canceled'],true)) $result['consumed']=consumeFor($c,$a,$status);
            // Falta só gera cobrança se a regra contratual estiver ativa nas configurações e a pessoa pedir.
            if ($status==='no_show' && $charge && tenantSettings($t)['charge_no_show'] && !$a['animal_package_id'] && dbCents($a['price'])>0 && can($c,'finance.write') && !scalar('SELECT id FROM vt_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL',[$t,$a['id']])) {
                $local=utcToLocal($c,$a['start_at'])->format('Y-m-d'); $result['receivable_ids']=createReceivables($c,(int)$a['animal_id'],'Falta (regra contratual)',dbCents($a['price']),0,1,$local,$local,(int)$a['id'],null,(int)$a['professional_id']);
            }
            if ($status==='completed') {
                commissionOnCompletion($c,$a);
                if ($charge && !$a['animal_package_id'] && dbCents($a['price'])>0 && can($c,'finance.write') && !scalar('SELECT id FROM vt_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL',[$t,$a['id']])) {
                    $name=(string)scalar('SELECT name FROM vt_services WHERE tenant_id=? AND id=?',[$t,$a['service_id']]); $local=utcToLocal($c,$a['start_at'])->format('Y-m-d');
                    $result['receivable_ids']=createReceivables($c,(int)$a['animal_id'],'Atendimento: '.$name,dbCents($a['price']),0,1,$local,$local,(int)$a['id'],null,(int)$a['professional_id']);
                }
            }
            query('UPDATE vt_appointments SET status=?,attendance=?,arrived_at=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$attendance,$status==='waiting'?now():$a['arrived_at'],$t,$a['id']]);
            if (in_array($status,['canceled','no_show'],true)) query("UPDATE vt_reservations SET status='canceled' WHERE tenant_id=? AND appointment_id=? AND status='reserved'",[$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'status',['from'=>$a['status'],'to'=>$status,'reason'=>$reason]); trail($c,'appointment.status','vt_appointment',(int)$a['id'],['from'=>$a['status'],'to'=>$status]);
            // Cancelamento da série: somente ocorrências futuras ainda abertas, sem consumo de pacote.
            if ($status==='canceled' && $series && $a['series_key']) {
                $n=0; foreach (rows("SELECT id FROM vt_appointments WHERE tenant_id=? AND series_key=? AND id<>? AND start_at>? AND status IN ('scheduled','confirmed') FOR UPDATE",[$t,$a['series_key'],$a['id'],$a['start_at']]) as $o) { query("UPDATE vt_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$o['id']]); appointmentEvent($c,(int)$o['id'],'status',['from'=>'scheduled','to'=>'canceled','reason'=>$reason,'series'=>true]); $n++; }
                $result['series_canceled']=$n;
            }
            return $result;
        });
    }
    // ---------- Feriados ----------
    if ($route==='holidays' && $method==='GET') { if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT h.id,h.holiday_on,h.name,h.unit_id,u.name unit_name FROM vt_holidays h LEFT JOIN vt_units u ON u.tenant_id=h.tenant_id AND u.id=h.unit_id WHERE h.tenant_id=? AND h.holiday_on>=? ORDER BY h.holiday_on LIMIT 200',[$t,(new \DateTimeImmutable(today($c)))->modify('-30 days')->format('Y-m-d')])]; }
    if ($route==='holidays' && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $on=dateValue($d['holiday_on']??null); $name=text($d,'name',2,120); $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'vt_units',$unit,'Unidade');
        return write($c,function() use($c,$t,$on,$name,$unit) { $n=(int)scalar("SELECT COUNT(*) FROM vt_appointments a LEFT JOIN vt_resources r ON r.tenant_id=a.tenant_id AND r.id=a.room_id WHERE a.tenant_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed') AND DATE(CONVERT_TZ(a.start_at,'+00:00','-03:00'))=?".($unit?' AND r.unit_id='.(int)$unit:''),[$t,$on]);
            $id=insert('vt_holidays',['tenant_id'=>$t,'holiday_on'=>$on,'name'=>$name,'unit_id'=>$unit]); trail($c,'holiday.created','vt_holiday',$id); return ['id'=>$id,'conflicts'=>$n]; });
    }
    if (preg_match('#^holidays/(\d+)/delete$#',$route,$m) && $method==='POST') { $c=permit('settings.manage'); return write($c,function() use($c,$t,$m) { $h=lockOwned($c,'vt_holidays',(int)$m[1],'Feriado'); query('DELETE FROM vt_holidays WHERE tenant_id=? AND id=?',[$t,$h['id']]); trail($c,'holiday.deleted','vt_holiday',(int)$h['id'],['on'=>$h['holiday_on']]); return ['deleted'=>true]; }); }
    // ---------- Lista de espera ----------
    if ($route==='waitlist' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $st=choice($_GET['status']??'waiting',['waiting','scheduled','canceled']);
        return ['items'=>rows("SELECT w.id,w.animal_id,pt.name animal_name,w.professional_id,u.name professional_name,w.service_id,s.name service_name,w.preference,w.priority,w.status,w.appointment_id,w.created_at FROM vt_waitlist w JOIN vt_animals pt ON pt.tenant_id=w.tenant_id AND pt.id=w.animal_id LEFT JOIN users u ON u.id=w.professional_id LEFT JOIN vt_services s ON s.tenant_id=w.tenant_id AND s.id=w.service_id WHERE w.tenant_id=? AND w.status=? ORDER BY FIELD(w.priority,'high','normal','low'),w.created_at",[$t,$st])];
    }
    if ($route==='waitlist' && $method==='POST') {
        $c=permit('schedule.write'); $d=body(); $p=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); $pro=idOrNull($d['professional_id']??null)?assertProfessional($c,$d['professional_id']):null; $svc=idOrNull($d['service_id']??null); if ($svc) owned($c,'vt_services',$svc,'Serviço');
        $v=['animal_id'=>$p['id'],'professional_id'=>$pro,'service_id'=>$svc,'preference'=>text($d,'preference',0,300),'priority'=>choice($d['priority']??'normal',['low','normal','high'])];
        return write($c,function() use($c,$t,$v) { if (scalar("SELECT 1 FROM vt_waitlist WHERE tenant_id=? AND animal_id=? AND status='waiting'",[$t,$v['animal_id']])) fail(409,'O animal já está na lista de espera.'); $id=insert('vt_waitlist',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'waitlist.added','vt_waitlist',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^waitlist/(\d+)/(schedule|cancel)$#',$route,$m) && $method==='POST') {
        $c=permit('schedule.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $w=lockOwned($c,'vt_waitlist',(int)$m[1],'Espera'); if ($w['status']!=='waiting') fail(422,'Item já encerrado.');
            $appt=null; if ($m[2]==='schedule') { $a=owned($c,'vt_appointments',$d['appointment_id']??0,'Agendamento'); if ((int)$a['animal_id']!==(int)$w['animal_id']) fail(422,'O agendamento é de outro animal.'); $appt=(int)$a['id']; }
            query('UPDATE vt_waitlist SET status=?,appointment_id=?,closed_at=? WHERE tenant_id=? AND id=?',[$m[2]==='schedule'?'scheduled':'canceled',$appt,now(),$t,$w['id']]); trail($c,'waitlist.'.$m[2],'vt_waitlist',(int)$w['id']); return ['status'=>$m[2]==='schedule'?'scheduled':'canceled']; });
    }
    if (preg_match('#^appointments/(\d+)/cancel-block$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) {
            $a=lockOwned($c,'vt_appointments',(int)$m[1],'Bloqueio'); if ($a['kind']!=='block' || $a['status']==='canceled') fail(422,'Bloqueio inválido.');
            query("UPDATE vt_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'block_removed'); trail($c,'appointment.block_removed','vt_appointment',(int)$a['id']); return ['removed'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/reopen$#',$route,$m) && $method==='POST') {
        if (!isManager($c)) fail(403,'Somente gestores podem reabrir um atendimento encerrada.','forbidden');
        $d=body(); $reason=text($d,'reason',5,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $a=lockOwned($c,'vt_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (!in_array($a['status'],['completed','no_show','canceled'],true)) fail(422,'Somente atendimentos concluídas, com falta ou canceladas podem ser reabertas.');
            if ($a['status']==='canceled' && $a['start_at']>now()) assertFree($c,(int)$a['professional_id'],$a['room_id']?(int)$a['room_id']:null,$a['equipment_id']?(int)$a['equipment_id']:null,$a['start_at'],$a['end_at'],(int)$a['id']);
            $restored=reverseFor($c,$a,$reason); $paid=commissionCancel($c,'appointment_id',(int)$a['id']);
            query("UPDATE vt_appointments SET status='confirmed',attendance='',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'reopened',['reason'=>$reason,'from'=>$a['status'],'restored'=>$restored]); trail($c,'appointment.reopened','vt_appointment',(int)$a['id'],['restored'=>$restored,'paid_commissions'=>$paid]);
            return ['reopened'=>true,'balance_restored'=>$restored,'paid_commissions_to_review'=>$paid];
        });
    }
    if (preg_match('#^appointments/(\d+)/reschedule$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body(); $reason=text($d,'reason',0,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $old=lockOwned($c,'vt_appointments',(int)$m[1],'Agendamento'); if ((int)$old['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (!in_array($old['status'],['scheduled','confirmed'],true) || $old['kind']!=='appointment') fail(422,'Somente horários agendados ou confirmados podem ser reagendados.');
            $v=appointmentInput($c,['kind'=>'appointment','animal_id'=>$old['animal_id'],'service_id'=>$old['service_id'],'professional_id'=>$d['professional_id']??$old['professional_id'],'room_id'=>array_key_exists('room_id',$d)?$d['room_id']:$old['room_id'],'equipment_id'=>array_key_exists('equipment_id',$d)?$d['equipment_id']:$old['equipment_id'],
                'start_local'=>$d['start_local']??'','duration_minutes'=>$d['duration_minutes']??intdiv(strtotime($old['end_at'].' UTC')-strtotime($old['start_at'].' UTC'),60),'price'=>$old['price'],'animal_package_id'=>$old['animal_package_id'],'is_return'=>(bool)$old['is_return'],'notes'=>$old['notes']]);
            checkLinks($c,$v,(int)$old['id']); assertWorkHours($c,$v['professional_id'],$v['start_at'],$v['end_at']); assertFree($c,$v['professional_id'],$v['room_id'],$v['equipment_id'],$v['start_at'],$v['end_at'],(int)$old['id']);
            query("UPDATE vt_appointments SET status='rescheduled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$old['id']]);
            $id=insert('vt_appointments',$v+['tenant_id'=>$t,'created_by'=>$c['id'],'rescheduled_from_id'=>$old['id'],'series_key'=>$old['series_key']]); addCareTeam($c,(int)$v['animal_id'],(int)$v['professional_id']);
            // Recursos reservados acompanham o novo horário, desde que livres; senão o reagendamento inteiro é desfeito.
            foreach (rows("SELECT * FROM vt_reservations WHERE tenant_id=? AND appointment_id=? AND status='reserved' FOR UPDATE",[$t,$old['id']]) as $rv) {
                assertResourceFree($c,lockOwned($c,'vt_resources',(int)$rv['resource_id'],'Recurso'),$v['start_at'],$v['end_at'],(int)$rv['quantity'],(int)$old['id'],(int)$rv['id']);
                query('UPDATE vt_reservations SET appointment_id=?,start_at=?,end_at=? WHERE tenant_id=? AND id=?',[$id,$v['start_at'],$v['end_at'],$t,$rv['id']]);
            }
            appointmentEvent($c,(int)$old['id'],'rescheduled',['to'=>$id,'reason'=>$reason]); appointmentEvent($c,$id,'created',['from'=>(int)$old['id'],'start_at'=>$v['start_at']]);
            trail($c,'appointment.rescheduled','vt_appointment',(int)$old['id'],['new_id'=>$id]); return ['id'=>$id];
        });
    }
    // Recepção: esperados, fila (ordem de chegada), em atendimento e encerrados do dia. Só nome, horário, veterinário e sala.
    if ($route==='reception' && $method==='GET') {
        if (!can($c,'reception.operate') && !can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $day=dateValue($_GET['date']??today($c)); [$a,$b]=dayBounds($c,$day,$day);
        $where="a.kind='appointment' AND a.start_at>=? AND a.start_at<?"; $args=[$a,$b];
        if (($_GET['professional_id']??'')!=='') { $where.=' AND a.professional_id=?'; $args[]=integer($_GET['professional_id']); }
        if ($c['role']==='vet' && !can($c,'schedule.write')) { $where.=' AND a.professional_id=?'; $args[]=$c['id']; }
        $keep=['id','start_at','end_at','status','arrived_at','animal_id','animal_name','tutor_name','tutor_phone','professional_id','professional_name','room_name','service_name','is_return','version','encounter_id','encounter_status'];
        $items=array_map(fn($x)=>array_intersect_key($x,array_flip($keep)),appointmentRows($c,$where,$args));
        $queue=array_values(array_filter($items,fn($x)=>$x['status']==='waiting')); usort($queue,fn($x,$y)=>strcmp((string)$x['arrived_at'],(string)$y['arrived_at']));
        return ['date'=>$day,'expected'=>array_values(array_filter($items,fn($x)=>in_array($x['status'],['scheduled','confirmed'],true))),'queue'=>$queue,
            'in_progress'=>array_values(array_filter($items,fn($x)=>$x['status']==='in_progress')),'done'=>array_values(array_filter($items,fn($x)=>in_array($x['status'],['completed','no_show','canceled'],true)))];
    }
    if (preg_match('#^appointments/(\d+)/reminder$#',$route,$m)) {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items || $items[0]['kind']!=='appointment') fail(404,'Agendamento não encontrado.','not_found'); $a=$items[0];
        $consent=scalar("SELECT granted FROM vt_consents WHERE tenant_id=? AND animal_id=? AND kind='whatsapp' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$a['animal_id']]);
        $text=reminderText($c,$a);
        if ($method==='GET') return ['text'=>$text,'whatsapp_url'=>$a['tutor_phone']?waLink($a['tutor_phone'],$text):'','consent'=>$consent===false?null:(bool)$consent,'sent_at'=>$a['reminder_sent_at']];
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$a) { query('UPDATE vt_appointments SET reminder_sent_at=? WHERE tenant_id=? AND id=?',[now(),$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'reminder_marked'); return ['marked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
