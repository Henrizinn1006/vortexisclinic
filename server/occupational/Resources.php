<?php
declare(strict_types=1);
// Recursos terapêuticos: salas, equipamentos, materiais e tecnologias assistivas, com localização, disponibilidade, manutenção,
// higienização, incidentes, reservas por atendimento e empréstimos ao paciente. Conflitos validados no servidor sob trava do tenant.
// O sistema registra uso e disponibilidade; não recomenda dispositivos.
namespace VC\OC;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Schedule.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const RESOURCE_KINDS=['room'=>'Sala','equipment'=>'Equipamento','material'=>'Material terapêutico','assistive'=>'Tecnologia assistiva'];
const AVAILABILITY=['available'=>'Disponível','maintenance'=>'Em manutenção','hygiene'=>'Aguardando higienização','unavailable'=>'Indisponível'];
const RESOURCE_EVENTS=['maintenance'=>'Manutenção','hygiene'=>'Higienização realizada','incident'=>'Incidente','unavailable'=>'Marcado indisponível','available'=>'Liberado para uso','loan'=>'Empréstimo','return'=>'Devolução'];
const LOAN_STATUS=['open'=>'Emprestado','returned'=>'Devolvido','lost'=>'Extraviado'];

/** Unidades em uso no intervalo: agendamentos que usam o recurso como sala/equipamento + reservas + empréstimos abertos que cobrem as datas. */
function resourceUsage(array $c,array $r,string $start,string $end,?int $excludeAppointment=null,?int $excludeReservation=null): int {
    $t=$c['tenant_id']; $id=(int)$r['id']; $st="'".implode("','",ACTIVE_STATUSES)."'"; $ex=$excludeAppointment?' AND id<>'.(int)$excludeAppointment:'';
    $n=(int)scalar("SELECT COUNT(*) FROM oc_appointments WHERE tenant_id=? AND (room_id=? OR equipment_id=?) AND status IN ($st) AND start_at<? AND end_at>?$ex",[$t,$id,$id,$end,$start]);
    $n+=(int)scalar("SELECT COALESCE(SUM(r.quantity),0) FROM oc_reservations r LEFT JOIN oc_appointments a ON a.tenant_id=r.tenant_id AND a.id=r.appointment_id WHERE r.tenant_id=? AND r.resource_id=? AND r.status='reserved' AND r.start_at<? AND r.end_at>? AND (a.id IS NULL OR a.status IN ($st))".($excludeReservation?' AND r.id<>'.(int)$excludeReservation:'').($excludeAppointment?' AND (r.appointment_id IS NULL OR r.appointment_id<>'.(int)$excludeAppointment.')':''),[$t,$id,$end,$start]);
    $from=utcToLocal($c,$start)->format('Y-m-d'); $to=utcToLocal($c,$end)->format('Y-m-d');
    $n+=(int)scalar("SELECT COALESCE(SUM(quantity),0) FROM oc_loans WHERE tenant_id=? AND resource_id=? AND status='open' AND loaned_on<=? AND due_on>=?",[$t,$id,$to,$from]);
    return $n;
}
/** Recurso utilizável no intervalo (ativo, disponível, fora de manutenção e com unidades livres). */
function assertResourceFree(array $c,array $r,string $start,string $end,int $quantity=1,?int $excludeAppointment=null,?int $excludeReservation=null): void {
    $label=RESOURCE_KINDS[$r['kind']].' '.$r['name'];
    if (!$r['active']) fail(422,"$label está inativo(a).",'resource_unavailable');
    if ($r['availability']!=='available') fail(409,"$label: ".mb_strtolower(AVAILABILITY[$r['availability']]).'.','resource_unavailable');
    if ($r['maintenance_until'] && utcToLocal($c,$start)->format('Y-m-d')<=$r['maintenance_until']) fail(409,"$label está em manutenção até ".brDate($r['maintenance_until']).'.','resource_unavailable');
    $used=resourceUsage($c,$r,$start,$end,$excludeAppointment,$excludeReservation);
    if ($used+$quantity>(int)$r['capacity']) fail(409,"$label já está reservado(a) ou emprestado(a) neste período (".$used.' de '.(int)$r['capacity'].' em uso).','resource_conflict');
}
function resourceEvent(array $c,int $resource,string $kind,string $note=''): void { insert('oc_resource_events',['tenant_id'=>$c['tenant_id'],'resource_id'=>$resource,'kind'=>$kind,'note'=>$note,'actor_id'=>$c['id']]); }
function resourceInput(array $c,array $d,?string $kind=null): array {
    $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'oc_units',$unit,'Unidade');
    $kind??=choice($d['kind']??'',array_keys(RESOURCE_KINDS));
    return ['kind'=>$kind,'name'=>text($d,'name',2,100),'unit_id'=>$unit,'capacity'=>integer($d['capacity']??1,1,50),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0,
        'location'=>text($d,'location',0,160),'description'=>text($d,'description',0,500),'loanable'=>in_array($kind,['material','assistive','equipment'],true)&&flag($d,'loanable')?1:0,
        'hygiene_rule'=>text($d,'hygiene_rule',0,300),'maintenance_until'=>dateValue($d['maintenance_until']??null,true),'maintenance_note'=>text($d,'maintenance_note',0,300),'next_maintenance_on'=>dateValue($d['next_maintenance_on']??null,true)];
}
function canResources(array $c): bool { return can($c,'resources.manage') || can($c,'settings.manage'); }

function resourcesRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Cadastro ----------
    if ($route==='resources' && $method==='GET') {
        if (!can($c,'schedule.read') && !canResources($c)) fail(403,'Sem permissão.','forbidden');
        $kind=($_GET['kind']??'')===''?null:choice($_GET['kind'],array_keys(RESOURCE_KINDS));
        $items=rows('SELECT r.id,r.kind,r.name,r.unit_id,u.name unit_name,r.capacity,r.active,r.location,r.description,r.loanable,r.availability,r.hygiene_rule,r.last_hygiene_at,r.maintenance_until,r.maintenance_note,r.next_maintenance_on,r.version,
            (SELECT COALESCE(SUM(l.quantity),0) FROM oc_loans l WHERE l.tenant_id=r.tenant_id AND l.resource_id=r.id AND l.status=\'open\') on_loan,
            (SELECT COUNT(*) FROM oc_loans l WHERE l.tenant_id=r.tenant_id AND l.resource_id=r.id AND l.status=\'open\' AND l.due_on<?) overdue
            FROM oc_resources r LEFT JOIN oc_units u ON u.tenant_id=r.tenant_id AND u.id=r.unit_id WHERE r.tenant_id=?'.($kind?' AND r.kind=?':'').' ORDER BY r.kind,r.active DESC,r.name',array_merge([today($c),$t],$kind?[$kind]:[]));
        return ['items'=>$items,'kinds'=>RESOURCE_KINDS,'availability'=>AVAILABILITY];
    }
    if ($route==='resources' && $method==='POST') {
        $d=body(); $v=resourceInput($c,$d);
        if (in_array($v['kind'],['room','equipment'],true) ? !can($c,'settings.manage') && !can($c,'resources.manage') : !canResources($c)) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$v) { if (scalar('SELECT 1 FROM oc_resources WHERE tenant_id=? AND kind=? AND name=?',[$t,$v['kind'],$v['name']])) fail(409,'Já existe um recurso com este nome.'); $id=insert('oc_resources',$v+['tenant_id'=>$t]); trail($c,'resource.created','oc_resource',$id,['kind'=>$v['kind']]); return ['id'=>$id]; });
    }
    if (preg_match('#^resources/(\d+)$#',$route,$m) && $method==='GET') {
        if (!canResources($c) && !can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $r=owned($c,'oc_resources',$m[1],'Recurso');
        return $r+['kind_label'=>RESOURCE_KINDS[$r['kind']],'availability_label'=>AVAILABILITY[$r['availability']],
            'events'=>rows('SELECT e.id,e.kind,e.note,e.created_at,u.name actor_name FROM oc_resource_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.resource_id=? ORDER BY e.id DESC LIMIT 100',[$t,$r['id']]),
            'loans'=>canResources($c)?rows('SELECT l.id,l.patient_id,p.name patient_name,l.quantity,l.loaned_on,l.due_on,l.returned_on,l.status,l.condition_out,l.condition_in FROM oc_loans l JOIN oc_patients p ON p.tenant_id=l.tenant_id AND p.id=l.patient_id WHERE l.tenant_id=? AND l.resource_id=? ORDER BY l.status=\'open\' DESC,l.id DESC LIMIT 100',[$t,$r['id']]):[],
            'reservations'=>rows('SELECT x.id,x.appointment_id,x.start_at,x.end_at,x.quantity,x.status,u.name professional_name FROM oc_reservations x LEFT JOIN oc_appointments a ON a.tenant_id=x.tenant_id AND a.id=x.appointment_id LEFT JOIN users u ON u.id=a.professional_id WHERE x.tenant_id=? AND x.resource_id=? AND x.end_at>=? ORDER BY x.start_at LIMIT 100',[$t,$r['id'],gmdate('Y-m-d H:i:s',time()-86400)]),
            'event_kinds'=>RESOURCE_EVENTS,'loan_status'=>LOAN_STATUS];
    }
    if (preg_match('#^resources/(\d+)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $o=lockOwned($c,'oc_resources',(int)$m[1],'Recurso');
            if (in_array($o['kind'],['room','equipment'],true) ? !can($c,'settings.manage') && !can($c,'resources.manage') : !canResources($c)) fail(403,'Sem permissão.','forbidden');
            if (array_key_exists('version',$d) && (int)$o['version']!==integer($d['version'])) fail(409,'O recurso foi alterado por outra pessoa. Recarregue.','version_conflict');
            $v=resourceInput($c,$d,$o['kind']); unset($v['kind']);
            if ($v['capacity']<(int)scalar("SELECT COALESCE(SUM(quantity),0) FROM oc_loans WHERE tenant_id=? AND resource_id=? AND status='open'",[$t,$o['id']])) fail(422,'A quantidade não pode ser menor que as unidades emprestadas.');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE oc_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'resource.updated','oc_resource',(int)$o['id'],['active'=>$v['active'],'capacity'=>$v['capacity']]); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Disponibilidade, manutenção, higienização e incidentes ----------
    if (preg_match('#^resources/(\d+)/events$#',$route,$m) && $method==='POST') {
        if (!canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',['maintenance','hygiene','incident','unavailable','available']); $note=text($d,'note',$kind==='incident'||$kind==='unavailable'?5:0,500);
        return write($c,function() use($c,$t,$m,$d,$kind,$note) {
            $r=lockOwned($c,'oc_resources',(int)$m[1],'Recurso');
            $set=match($kind) {
                'maintenance'=>['availability'=>'maintenance','maintenance_until'=>dateValue($d['until']??null,true),'maintenance_note'=>$note],
                'hygiene'=>['availability'=>'available','last_hygiene_at'=>now()],
                'incident'=>flag($d,'make_unavailable')?['availability'=>'unavailable']:[],
                'unavailable'=>['availability'=>'unavailable'],
                'available'=>['availability'=>'available','maintenance_until'=>null],
            };
            if ($set) { $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($set))); query("UPDATE oc_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($set),[$t,$r['id']])); }
            resourceEvent($c,(int)$r['id'],$kind,$note); trail($c,'resource.'.$kind,'oc_resource',(int)$r['id']);
            return ['availability'=>$set['availability']??$r['availability']];
        });
    }
    // ---------- Reservas por atendimento ----------
    if ($route==='reservations' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $a=owned($c,'oc_appointments',$_GET['appointment_id']??0,'Agendamento');
        return ['items'=>rows('SELECT x.id,x.resource_id,r.name,r.kind,r.location,x.quantity,x.status,x.returned_at,x.return_note FROM oc_reservations x JOIN oc_resources r ON r.tenant_id=x.tenant_id AND r.id=x.resource_id WHERE x.tenant_id=? AND x.appointment_id=? ORDER BY x.id',[$t,$a['id']])];
    }
    if ($route==='reservations' && $method==='POST') {
        if (!can($c,'schedule.write') && !canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body(); $qty=integer($d['quantity']??1,1,50);
        return write($c,function() use($c,$t,$d,$qty) {
            $a=lockOwned($c,'oc_appointments',integer($d['appointment_id']??0),'Agendamento'); if (!in_array($a['status'],['scheduled','confirmed','in_progress'],true)) fail(422,'Reserve recursos apenas para horários em aberto.');
            $r=lockOwned($c,'oc_resources',integer($d['resource_id']??0),'Recurso'); if ($r['kind']==='room') fail(422,'Salas são escolhidas no próprio agendamento.');
            if (scalar("SELECT 1 FROM oc_reservations WHERE tenant_id=? AND appointment_id=? AND resource_id=? AND status='reserved'",[$t,$a['id'],$r['id']])) fail(409,'Este recurso já está reservado para o atendimento.');
            if ((int)$a['equipment_id']===(int)$r['id']) fail(409,'Este equipamento já está vinculado ao agendamento.');
            assertResourceFree($c,$r,$a['start_at'],$a['end_at'],$qty);
            $id=insert('oc_reservations',['tenant_id'=>$t,'resource_id'=>$r['id'],'appointment_id'=>$a['id'],'start_at'=>$a['start_at'],'end_at'=>$a['end_at'],'quantity'=>$qty,'created_by'=>$c['id']]);
            appointmentEvent($c,(int)$a['id'],'resource_reserved',['resource_id'=>(int)$r['id'],'quantity'=>$qty]); trail($c,'reservation.created','oc_reservation',$id,['resource_id'=>(int)$r['id']]); return ['id'=>$id];
        });
    }
    if (preg_match('#^reservations/(\d+)/(return|cancel)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write') && !canResources($c) && !$c['is_professional']) fail(403,'Sem permissão.','forbidden');
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $x=lockOwned($c,'oc_reservations',(int)$m[1],'Reserva'); if ($x['status']!=='reserved') fail(422,'Reserva já encerrada.');
            if ($m[2]==='cancel') { query("UPDATE oc_reservations SET status='canceled' WHERE tenant_id=? AND id=?",[$t,$x['id']]); trail($c,'reservation.canceled','oc_reservation',(int)$x['id']); return ['status'=>'canceled']; }
            // Devolução após a sessão: condição informada; higienização pendente ou dano tiram o recurso de uso até a liberação.
            $cond=choice($d['condition']??'ok',['ok','needs_hygiene','damaged']); $note=text($d,'note',$cond==='damaged'?5:0,300);
            query("UPDATE oc_reservations SET status='returned',returned_at=?,return_note=? WHERE tenant_id=? AND id=?",[now(),$note,$t,$x['id']]);
            if ($cond!=='ok') { query('UPDATE oc_resources SET availability=?,version=version+1 WHERE tenant_id=? AND id=?',[$cond==='damaged'?'unavailable':'hygiene',$t,$x['resource_id']]); resourceEvent($c,(int)$x['resource_id'],$cond==='damaged'?'incident':'unavailable',$note?:'Aguardando higienização após uso.'); }
            resourceEvent($c,(int)$x['resource_id'],'return','Reserva #'.(int)$x['id'].($note?': '.$note:'')); trail($c,'reservation.returned','oc_reservation',(int)$x['id'],['condition'=>$cond]); return ['status'=>'returned'];
        });
    }
    // ---------- Empréstimos ----------
    if ($route==='loans' && $method==='GET') {
        $pid=($_GET['patient_id']??'')===''?null:(int)owned($c,'oc_patients',$_GET['patient_id'],'Paciente')['id'];
        if (!canResources($c) && !($pid && $c['is_professional'] && inCareTeam($c,$pid))) fail(403,'Sem permissão.','forbidden');
        $where='l.tenant_id=?'; $args=[$t]; if ($pid) { $where.=' AND l.patient_id=?'; $args[]=$pid; } elseif (($_GET['status']??'open')!=='all') { $where.=" AND l.status='open'"; }
        return ['items'=>rows("SELECT l.id,l.resource_id,r.name resource_name,r.kind,l.patient_id,p.name patient_name,l.quantity,l.loaned_on,l.due_on,l.returned_on,l.status,l.condition_out,l.condition_in,(l.status='open' AND l.due_on<?) overdue FROM oc_loans l JOIN oc_resources r ON r.tenant_id=l.tenant_id AND r.id=l.resource_id JOIN oc_patients p ON p.tenant_id=l.tenant_id AND p.id=l.patient_id WHERE $where ORDER BY l.status='open' DESC,l.due_on,l.id DESC LIMIT 500",array_merge([today($c)],$args)),'status'=>LOAN_STATUS];
    }
    if ($route==='loans' && $method==='POST') {
        if (!canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body(); $qty=integer($d['quantity']??1,1,50); $on=dateValue($d['loaned_on']??today($c)); $due=dateValue($d['due_on']??null); if ($due<$on) fail(422,'A devolução prevista deve ser após o empréstimo.');
        if ($on>today($c)) fail(422,'Registre o empréstimo na data em que ele acontece.');
        return write($c,function() use($c,$t,$d,$qty,$on,$due) {
            $r=lockOwned($c,'oc_resources',integer($d['resource_id']??0),'Recurso'); if (!$r['loanable']) fail(422,'Este recurso não está marcado como disponível para empréstimo.');
            $p=owned($c,'oc_patients',$d['patient_id']??0,'Paciente'); if ($p['status']!=='active') fail(422,'Paciente arquivado.');
            [$a,$b]=dayBounds($c,$on,$due); assertResourceFree($c,$r,$a,$b,$qty);
            $id=insert('oc_loans',['tenant_id'=>$t,'resource_id'=>$r['id'],'patient_id'=>$p['id'],'quantity'=>$qty,'loaned_on'=>$on,'due_on'=>$due,'condition_out'=>text($d,'condition_out',0,300),'created_by'=>$c['id']]);
            resourceEvent($c,(int)$r['id'],'loan','Empréstimo #'.$id); trail($c,'loan.created','oc_loan',$id,['resource_id'=>(int)$r['id']]); return ['id'=>$id];
        });
    }
    if (preg_match('#^loans/(\d+)/(return|lost)$#',$route,$m) && $method==='POST') {
        if (!canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $l=lockOwned($c,'oc_loans',(int)$m[1],'Empréstimo'); if ($l['status']!=='open') fail(422,'Empréstimo já encerrado.');
            if ($m[2]==='lost') { $note=text($d,'note',5,300); query("UPDATE oc_loans SET status='lost',condition_in=? WHERE tenant_id=? AND id=?",[$note,$t,$l['id']]); query('UPDATE oc_resources SET capacity=GREATEST(1,capacity-?),version=version+1 WHERE tenant_id=? AND id=?',[(int)$l['quantity'],$t,$l['resource_id']]); resourceEvent($c,(int)$l['resource_id'],'incident','Extravio no empréstimo #'.(int)$l['id'].': '.$note); trail($c,'loan.lost','oc_loan',(int)$l['id']); return ['status'=>'lost']; }
            $on=dateValue($d['returned_on']??today($c)); if ($on<$l['loaned_on'] || $on>today($c)) fail(422,'Data de devolução inválida.');
            $cond=choice($d['condition']??'ok',['ok','needs_hygiene','damaged']); $note=text($d,'condition_in',$cond==='damaged'?5:0,300);
            query("UPDATE oc_loans SET status='returned',returned_on=?,condition_in=? WHERE tenant_id=? AND id=?",[$on,$note,$t,$l['id']]);
            if ($cond!=='ok') { query('UPDATE oc_resources SET availability=?,version=version+1 WHERE tenant_id=? AND id=?',[$cond==='damaged'?'unavailable':'hygiene',$t,$l['resource_id']]); resourceEvent($c,(int)$l['resource_id'],$cond==='damaged'?'incident':'unavailable',$note?:'Aguardando higienização após devolução.'); }
            resourceEvent($c,(int)$l['resource_id'],'return','Empréstimo #'.(int)$l['id']); trail($c,'loan.returned','oc_loan',(int)$l['id'],['condition'=>$cond]); return ['status'=>'returned'];
        });
    }
    fail(404,'Operação não encontrada.');
}
