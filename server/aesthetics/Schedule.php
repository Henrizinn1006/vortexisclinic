<?php
declare(strict_types=1);
// Agenda: salas, horários de trabalho, bloqueios e agendamentos com validação de conflito no servidor.
namespace VC\AE;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const ACTIVE_STATUSES=['scheduled','confirmed','in_progress','completed'];
const TRANSITIONS=['scheduled'=>['confirmed','in_progress','completed','canceled','no_show'],'confirmed'=>['scheduled','in_progress','completed','canceled','no_show'],'in_progress'=>['completed','canceled'],'completed'=>[],'canceled'=>[],'no_show'=>[],'rescheduled'=>[]];

function appointmentEvent(array $c,int $id,string $action,array $details=[]): void {
    insert('ae_appointment_events',['tenant_id'=>$c['tenant_id'],'appointment_id'=>$id,'actor_id'=>$c['id'],'action'=>$action,'details'=>json($details)]);
}
/** Conflitos por profissional e por sala, inclusive bloqueios. Executado sob trava do tenant: duas reservas simultâneas não passam. */
function assertFree(array $c,int $professional,?int $room,string $start,string $end,?int $exclude=null): void {
    $statuses="'".implode("','",ACTIVE_STATUSES)."'"; $ex=$exclude?' AND id<>'.(int)$exclude:'';
    $p=row("SELECT id,kind FROM ae_appointments WHERE tenant_id=? AND professional_id=? AND status IN ($statuses) AND start_at<? AND end_at>?$ex LIMIT 1",[$c['tenant_id'],$professional,$end,$start]);
    if ($p) fail(409,$p['kind']==='block'?'O profissional tem um bloqueio neste horário.':'O profissional já tem um atendimento neste horário.','schedule_conflict');
    if ($room) {
        $r=row("SELECT id FROM ae_appointments WHERE tenant_id=? AND room_id=? AND status IN ($statuses) AND start_at<? AND end_at>?$ex LIMIT 1",[$c['tenant_id'],$room,$end,$start]);
        if ($r) fail(409,'A sala já está reservada neste horário.','schedule_conflict');
    }
}
function assertWorkHours(array $c,int $professional,string $start,string $end): void {
    $hours=rows('SELECT weekday,start_time,end_time FROM ae_work_hours WHERE tenant_id=? AND professional_id=?',[$c['tenant_id'],$professional]);
    if (!$hours) return; // Sem jornada cadastrada: agenda livre.
    $s=utcToLocal($c,$start); $e=utcToLocal($c,$end);
    if ($s->format('Y-m-d')!==$e->modify('-1 second')->format('Y-m-d')) fail(422,'O atendimento precisa começar e terminar no mesmo dia.');
    $wd=(int)$s->format('w'); $from=$s->format('H:i:s'); $to=$e->format('H:i:s')==='00:00:00'?'24:00:00':$e->format('H:i:s');
    foreach ($hours as $h) if ((int)$h['weekday']===$wd && $h['start_time']<=$from && $h['end_time']>=$to) return;
    fail(422,'O horário está fora da jornada ou em intervalo do profissional.','outside_hours');
}
function appointmentInput(array $c,array $d,?array $old=null): array {
    $kind=choice($d['kind']??($old['kind']??'appointment'),['appointment','block']);
    $pro=assertProfessional($c,$d['professional_id']??($old['professional_id']??0));
    if (!isManager($c) && !can($c,'schedule.write')) fail(403,'Sem permissão.');
    $room=idOrNull($d['room_id']??null); if ($room) { $r=owned($c,'ae_rooms',$room,'Sala'); if (!$r['active']) fail(422,'Sala inativa.'); }
    $start=localToUtc($c,$d['start_local']??'','início');
    $procedure=null; $client=null; $package=null; $price=0; $duration=integer($d['duration_minutes']??0,0,720);
    if ($kind==='appointment') {
        $client=owned($c,'ae_clients',$d['client_id']??0,'Cliente'); if ($client['status']!=='active') fail(422,'Cliente arquivado. Restaure o cadastro antes de agendar.');
        $procedure=owned($c,'ae_procedures',$d['procedure_id']??0,'Procedimento'); if (!$procedure['active']) fail(422,'Procedimento inativo.');
        $allowed=array_map('intval',query('SELECT professional_id FROM ae_procedure_professionals WHERE tenant_id=? AND procedure_id=?',[$c['tenant_id'],$procedure['id']])->fetchAll(\PDO::FETCH_COLUMN));
        if ($allowed && !in_array($pro,$allowed,true)) fail(422,'Este profissional não está habilitado para o procedimento.');
        if ($procedure['requires_room'] && !$room) fail(422,'Este procedimento exige uma sala.');
        if (!$duration) $duration=(int)$procedure['duration_minutes'];
        $price=array_key_exists('price',$d)&&$d['price']!==''&&$d['price']!==null?cents($d['price'],'valor'):dbCents($procedure['price']);
        $package=idOrNull($d['client_package_id']??null);
    }
    if ($duration<5) fail(422,'Informe a duração em minutos.');
    $end=gmdate('Y-m-d H:i:s',strtotime($start.' UTC')+$duration*60);
    $return=idOrNull($d['return_of_id']??null);
    if ($return) { $orig=owned($c,'ae_appointments',$return,'Atendimento de origem'); if (!$client || (int)$orig['client_id']!==(int)$client['id']) fail(422,'O retorno deve ser do mesmo cliente.'); }
    return ['kind'=>$kind,'professional_id'=>$pro,'room_id'=>$room,'start_at'=>$start,'end_at'=>$end,'client_id'=>$client?(int)$client['id']:null,'procedure_id'=>$procedure?(int)$procedure['id']:null,
        'client_package_id'=>$package,'price'=>dec($package?0:$price),'notes'=>text($d,'notes',0,500),'return_of_id'=>$return];
}
function appointmentRows(array $c,string $where,array $args,string $limit='LIMIT 2000'): array {
    return rows("SELECT a.id,a.kind,a.client_id,a.professional_id,a.procedure_id,a.room_id,a.client_package_id,a.start_at,a.end_at,a.status,a.price,a.notes,a.return_of_id,a.rescheduled_from_id,a.reminder_sent_at,a.version,
        cl.name client_name,cl.phone client_phone,p.name procedure_name,u.name professional_name,r.name room_name,(SELECT e.id FROM ae_encounters e WHERE e.tenant_id=a.tenant_id AND e.appointment_id=a.id) encounter_id
        FROM ae_appointments a LEFT JOIN ae_clients cl ON cl.tenant_id=a.tenant_id AND cl.id=a.client_id LEFT JOIN ae_procedures p ON p.tenant_id=a.tenant_id AND p.id=a.procedure_id
        JOIN users u ON u.id=a.professional_id LEFT JOIN ae_rooms r ON r.tenant_id=a.tenant_id AND r.id=a.room_id WHERE a.tenant_id=? AND $where ORDER BY a.start_at $limit",array_merge([$c['tenant_id']],$args));
}
function reminderText(array $c,array $a): string {
    $tpl=tenantSettings($c['tenant_id'])['reminder_template']; $local=utcToLocal($c,$a['start_at']);
    $first=explode(' ',trim((string)$a['client_name']))[0];
    return strtr($tpl,['{nome}'=>$first,'{data}'=>$local->format('d/m/Y'),'{hora}'=>$local->format('H:i'),'{ambiente}'=>$c['tenant']['tenant_name']]);
}
function scheduleRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='rooms' && $method==='GET') { if (!can($c,'schedule.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,name,active FROM ae_rooms WHERE tenant_id=? ORDER BY active DESC,name',[$t])]; }
    if (($route==='rooms' || preg_match('#^rooms/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,100); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$active) {
            if (empty($m[1])) { $id=insert('ae_rooms',['tenant_id'=>$t,'name'=>$name]); trail($c,'room.created','ae_room',$id); return ['id'=>$id]; }
            $r=lockOwned($c,'ae_rooms',(int)$m[1],'Sala'); query('UPDATE ae_rooms SET name=?,active=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$t,$r['id']]); trail($c,'room.updated','ae_room',(int)$r['id'],['active'=>$active]); return ['id'=>(int)$r['id']];
        });
    }
    if ($route==='hours' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $pro=assertProfessional($c,$_GET['professional_id']??0);
        return ['items'=>rows('SELECT weekday,TIME_FORMAT(start_time,\'%H:%i\') start,TIME_FORMAT(end_time,\'%H:%i\') end FROM ae_work_hours WHERE tenant_id=? AND professional_id=? ORDER BY weekday,start_time',[$t,$pro])];
    }
    if ($route==='hours' && $method==='POST') {
        $d=body(); $pro=assertProfessional($c,$d['professional_id']??0);
        if (!can($c,'settings.manage') && !($pro===$c['id'] && can($c,'schedule.write'))) fail(403,'Somente gestores ou o próprio profissional alteram a jornada.','forbidden');
        $slots=$d['slots']??[]; if (!is_array($slots) || count($slots)>42) fail(422,'Jornada inválida.'); $clean=[];
        foreach ($slots as $s) {
            if (!is_array($s)) fail(422,'Intervalo inválido.'); $wd=integer($s['weekday']??-1,0,6);
            $a=$s['start']??''; $b=$s['end']??''; if (!is_string($a)||!is_string($b)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$a)||!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$b)||$b<=$a) fail(422,'Use horários HH:MM com fim após o início.');
            foreach ($clean as $o) if ($o[0]===$wd && $o[1]<$b && $o[2]>$a) fail(422,'Há intervalos sobrepostos no mesmo dia.');
            $clean[]=[$wd,$a,$b];
        }
        return write($c,function() use($c,$t,$pro,$clean) {
            query('DELETE FROM ae_work_hours WHERE tenant_id=? AND professional_id=?',[$t,$pro]);
            foreach ($clean as [$wd,$a,$b]) insert('ae_work_hours',['tenant_id'=>$t,'professional_id'=>$pro,'weekday'=>$wd,'start_time'=>$a.':00','end_time'=>$b.':00']);
            trail($c,'schedule.hours_updated','user',$pro,['intervals'=>count($clean)]); return ['saved'=>count($clean)];
        });
    }
    if ($route==='appointments' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        [$from,$to]=period($c,$_GET,62); [$a,$b]=dayBounds($c,$from,$to);
        $where='a.start_at<? AND a.end_at>?'; $args=[$b,$a];
        foreach (['professional_id'=>'a.professional_id','room_id'=>'a.room_id','procedure_id'=>'a.procedure_id','client_id'=>'a.client_id'] as $k=>$col) if (($_GET[$k]??'')!=='') { $where.=" AND $col=?"; $args[]=integer($_GET[$k]); }
        if (($_GET['status']??'')!=='') { $where.=' AND a.status=?'; $args[]=choice($_GET['status'],array_keys(TRANSITIONS)); }
        if (($_GET['include_inactive']??'')!=='1') $where.=" AND a.status<>'rescheduled'";
        return ['items'=>appointmentRows($c,$where,$args),'from'=>$from,'to'=>$to];
    }
    if ($route==='appointments' && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão para agendar.','forbidden');
        $d=body(); $v=appointmentInput($c,$d);
        return write($c,function() use($c,$t,$v) {
            if ($v['client_package_id']) { $pkg=lockOwned($c,'ae_client_packages',$v['client_package_id'],'Pacote'); packageCheckSchedulable($c,$pkg,(int)$v['client_id'],$v['procedure_id'],utcToLocal($c,$v['start_at'])->format('Y-m-d')); }
            if ($v['kind']==='appointment') assertWorkHours($c,$v['professional_id'],$v['start_at'],$v['end_at']);
            assertFree($c,$v['professional_id'],$v['room_id'],$v['start_at'],$v['end_at']);
            $id=insert('ae_appointments',$v+['tenant_id'=>$t,'created_by'=>$c['id']]);
            appointmentEvent($c,$id,'created',['start_at'=>$v['start_at'],'kind'=>$v['kind']]); trail($c,'appointment.created','ae_appointment',$id,['kind'=>$v['kind']]);
            return ['id'=>$id];
        });
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items) fail(404,'Agendamento não encontrado.','not_found');
        $a=$items[0];
        $a['events']=rows('SELECT e.action,e.details,e.created_at,u.name actor_name FROM ae_appointment_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.appointment_id=? ORDER BY e.id',[$t,$a['id']]);
        $a['receivable_id']=can($c,'finance.read')?scalar('SELECT id FROM ae_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL ORDER BY id LIMIT 1',[$t,$a['id']]):null;
        $a['transitions']=TRANSITIONS[$a['status']];
        $a['package_consumed']=packageNet($c,(int)$a['id'])>0;
        return $a;
    }
    if (preg_match('#^appointments/(\d+)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $a=lockOwned($c,'ae_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (in_array($a['status'],['completed','canceled','no_show','rescheduled'],true)) fail(422,'Agendamentos encerrados não podem ser editados.');
            $notes=text($d,'notes',0,500); $room=array_key_exists('room_id',$d)?idOrNull($d['room_id']):($a['room_id']?(int)$a['room_id']:null);
            if ($room!==($a['room_id']?(int)$a['room_id']:null)) { if ($room) owned($c,'ae_rooms',$room,'Sala'); assertFree($c,(int)$a['professional_id'],$room,$a['start_at'],$a['end_at'],(int)$a['id']); }
            $price=$a['client_package_id']?'0.00':(array_key_exists('price',$d)?dec(cents($d['price'],'valor')):$a['price']);
            query('UPDATE ae_appointments SET notes=?,room_id=?,price=?,version=version+1 WHERE tenant_id=? AND id=?',[$notes,$room,$price,$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'updated',['room_id'=>$room,'price'=>$price]); trail($c,'appointment.updated','ae_appointment',(int)$a['id']); return ['updated'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); $status=choice($d['status']??'',['scheduled','confirmed','in_progress','completed','canceled','no_show']); $reason=text($d,'reason',0,300);
        if (!can($c,'schedule.write') && !($c['is_professional'] && in_array($status,['in_progress','completed'],true))) fail(403,'Sem permissão.','forbidden');
        $charge=flag($d,'create_receivable');
        return write($c,function() use($c,$t,$m,$d,$status,$reason,$charge) {
            $a=lockOwned($c,'ae_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if ($a['kind']!=='appointment') fail(422,'Bloqueios são removidos pela opção Remover bloqueio.');
            if (!in_array($status,TRANSITIONS[$a['status']],true)) fail(422,'Mudança de status não permitida a partir do estado atual.');
            if (in_array($status,['canceled','no_show'],true) && $reason==='') fail(422,'Informe o motivo.');
            if (!isManager($c) && $c['role']==='professional' && (int)$a['professional_id']!==$c['id'] && in_array($status,['in_progress','completed'],true)) fail(403,'Somente o profissional do atendimento conclui este horário.','forbidden');
            $result=['status'=>$status];
            if ($status==='completed') {
                if ($a['start_at']>now()) fail(422,'Não é possível concluir um atendimento que ainda não começou.');
                $result['package_session']=packageConsume($c,$a);
                commissionOnCompletion($c,$a);
                if ($charge && !$a['client_package_id'] && dbCents($a['price'])>0 && can($c,'finance.write') && !scalar('SELECT id FROM ae_receivables WHERE tenant_id=? AND appointment_id=? AND canceled_at IS NULL',[$t,$a['id']])) {
                    $name=(string)scalar('SELECT name FROM ae_procedures WHERE tenant_id=? AND id=?',[$t,$a['procedure_id']]); $local=utcToLocal($c,$a['start_at'])->format('Y-m-d');
                    $result['receivable_ids']=createReceivables($c,(int)$a['client_id'],'Atendimento: '.$name,dbCents($a['price']),0,1,$local,$local,(int)$a['id'],null,(int)$a['professional_id']);
                }
            }
            query('UPDATE ae_appointments SET status=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'status',['from'=>$a['status'],'to'=>$status,'reason'=>$reason]); trail($c,'appointment.status','ae_appointment',(int)$a['id'],['from'=>$a['status'],'to'=>$status]);
            return $result;
        });
    }
    if (preg_match('#^appointments/(\d+)/cancel-block$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) {
            $a=lockOwned($c,'ae_appointments',(int)$m[1],'Bloqueio'); if ($a['kind']!=='block' || $a['status']==='canceled') fail(422,'Bloqueio inválido.');
            query("UPDATE ae_appointments SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'block_removed'); trail($c,'appointment.block_removed','ae_appointment',(int)$a['id']); return ['removed'=>true];
        });
    }
    if (preg_match('#^appointments/(\d+)/reopen$#',$route,$m) && $method==='POST') {
        // Estorno autorizado de conclusão: restaura saldo de pacote e cancela comissão pendente, com auditoria.
        if (!isManager($c)) fail(403,'Somente gestores podem reabrir um atendimento concluído.','forbidden');
        $d=body(); $reason=text($d,'reason',5,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $a=lockOwned($c,'ae_appointments',(int)$m[1],'Agendamento'); if ((int)$a['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if ($a['status']!=='completed') fail(422,'Somente atendimentos concluídos podem ser reabertos.');
            $restored=packageReverse($c,$a,$reason); $paid=commissionCancel($c,'appointment_id',(int)$a['id']);
            query("UPDATE ae_appointments SET status='confirmed',version=version+1 WHERE tenant_id=? AND id=?",[$t,$a['id']]);
            appointmentEvent($c,(int)$a['id'],'reopened',['reason'=>$reason,'package_restored'=>$restored]); trail($c,'appointment.reopened','ae_appointment',(int)$a['id'],['package_restored'=>$restored,'paid_commissions'=>$paid]);
            return ['reopened'=>true,'package_restored'=>$restored,'paid_commissions_to_review'=>$paid];
        });
    }
    if (preg_match('#^appointments/(\d+)/reschedule$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body(); $reason=text($d,'reason',0,300);
        return write($c,function() use($c,$t,$m,$d,$reason) {
            $old=lockOwned($c,'ae_appointments',(int)$m[1],'Agendamento'); if ((int)$old['version']!==integer($d['version']??0)) fail(409,'O agendamento foi alterado. Recarregue.','version_conflict');
            if (!in_array($old['status'],['scheduled','confirmed'],true) || $old['kind']!=='appointment') fail(422,'Somente horários agendados ou confirmados podem ser reagendados.');
            $input=['kind'=>'appointment','client_id'=>$old['client_id'],'procedure_id'=>$old['procedure_id'],'professional_id'=>$d['professional_id']??$old['professional_id'],'room_id'=>array_key_exists('room_id',$d)?$d['room_id']:$old['room_id'],
                'start_local'=>$d['start_local']??'','duration_minutes'=>$d['duration_minutes']??intdiv(strtotime($old['end_at'].' UTC')-strtotime($old['start_at'].' UTC'),60),'price'=>$old['client_package_id']?'0':$old['price'],
                'client_package_id'=>$old['client_package_id'],'notes'=>$old['notes'],'return_of_id'=>$old['return_of_id']];
            $v=appointmentInput($c,$input,$old);
            if ($v['client_package_id']) { $pkg=lockOwned($c,'ae_client_packages',$v['client_package_id'],'Pacote'); packageCheckSchedulable($c,$pkg,(int)$v['client_id'],$v['procedure_id'],utcToLocal($c,$v['start_at'])->format('Y-m-d'),(int)$old['id']); }
            assertWorkHours($c,$v['professional_id'],$v['start_at'],$v['end_at']); assertFree($c,$v['professional_id'],$v['room_id'],$v['start_at'],$v['end_at'],(int)$old['id']);
            query("UPDATE ae_appointments SET status='rescheduled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$old['id']]);
            $id=insert('ae_appointments',$v+['tenant_id'=>$t,'created_by'=>$c['id'],'rescheduled_from_id'=>$old['id']]);
            appointmentEvent($c,(int)$old['id'],'rescheduled',['to'=>$id,'reason'=>$reason]); appointmentEvent($c,$id,'created',['from'=>(int)$old['id'],'start_at'=>$v['start_at']]);
            trail($c,'appointment.rescheduled','ae_appointment',(int)$old['id'],['new_id'=>$id]); return ['id'=>$id];
        });
    }
    if (preg_match('#^appointments/(\d+)/reminder$#',$route,$m)) {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $items=appointmentRows($c,'a.id=?',[(int)$m[1]],'LIMIT 1'); if (!$items || $items[0]['kind']!=='appointment') fail(404,'Agendamento não encontrado.','not_found'); $a=$items[0];
        $consent=scalar("SELECT granted FROM ae_consents WHERE tenant_id=? AND client_id=? AND kind='whatsapp' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$a['client_id']]);
        $text=reminderText($c,$a);
        if ($method==='GET') return ['text'=>$text,'whatsapp_url'=>$a['client_phone']?waLink($a['client_phone'],$text):'','consent'=>$consent===false?null:(bool)$consent,'sent_at'=>$a['reminder_sent_at']];
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$a) { query('UPDATE ae_appointments SET reminder_sent_at=? WHERE tenant_id=? AND id=?',[now(),$t,$a['id']]); appointmentEvent($c,(int)$a['id'],'reminder_marked'); return ['marked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
