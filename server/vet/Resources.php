<?php
declare(strict_types=1);
// Salas e equipamentos: localização, disponibilidade, manutenção, higienização, incidentes e reservas por atendimento.
// Conflitos validados no servidor sob trava do tenant.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Schedule.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const RESOURCE_KINDS=['room'=>'Sala / consultório','equipment'=>'Equipamento','bed'=>'Leito de internação'];
const AVAILABILITY=['available'=>'Disponível','maintenance'=>'Em manutenção','hygiene'=>'Aguardando higienização','unavailable'=>'Indisponível'];
const RESOURCE_EVENTS=['maintenance'=>'Manutenção','hygiene'=>'Higienização realizada','incident'=>'Incidente','unavailable'=>'Marcado indisponível','available'=>'Liberado para uso'];

/** Unidades em uso no intervalo: agendamentos que usam o recurso como sala/equipamento + reservas + empréstimos abertos que cobrem as datas. */
function resourceUsage(array $c,array $r,string $start,string $end,?int $excludeAppointment=null,?int $excludeReservation=null): int {
    $t=$c['tenant_id']; $id=(int)$r['id']; $st="'".implode("','",ACTIVE_STATUSES)."'"; $ex=$excludeAppointment?' AND id<>'.(int)$excludeAppointment:'';
    $n=(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND (room_id=? OR equipment_id=?) AND status IN ($st) AND start_at<? AND end_at>?$ex",[$t,$id,$id,$end,$start]);
    $n+=(int)scalar("SELECT COALESCE(SUM(r.quantity),0) FROM vt_reservations r LEFT JOIN vt_appointments a ON a.tenant_id=r.tenant_id AND a.id=r.appointment_id WHERE r.tenant_id=? AND r.resource_id=? AND r.status='reserved' AND r.start_at<? AND r.end_at>? AND (a.id IS NULL OR a.status IN ($st))".($excludeReservation?' AND r.id<>'.(int)$excludeReservation:'').($excludeAppointment?' AND (r.appointment_id IS NULL OR r.appointment_id<>'.(int)$excludeAppointment.')':''),[$t,$id,$end,$start]);
    $from=utcToLocal($c,$start)->format('Y-m-d'); $to=utcToLocal($c,$end)->format('Y-m-d');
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
function resourceEvent(array $c,int $resource,string $kind,string $note=''): void { insert('vt_resource_events',['tenant_id'=>$c['tenant_id'],'resource_id'=>$resource,'kind'=>$kind,'note'=>$note,'actor_id'=>$c['id']]); }
function resourceInput(array $c,array $d,?string $kind=null): array {
    $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'vt_units',$unit,'Unidade');
    $kind??=choice($d['kind']??'',array_keys(RESOURCE_KINDS));
    return ['kind'=>$kind,'name'=>text($d,'name',2,100),'unit_id'=>$unit,'capacity'=>integer($d['capacity']??1,1,50),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0,
        'location'=>text($d,'location',0,160),'description'=>text($d,'description',0,500),'loanable'=>0,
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
            0 on_loan,0 overdue
            FROM vt_resources r LEFT JOIN vt_units u ON u.tenant_id=r.tenant_id AND u.id=r.unit_id WHERE r.tenant_id=?'.($kind?' AND r.kind=?':'').' ORDER BY r.kind,r.active DESC,r.name',array_merge([$t],$kind?[$kind]:[]));
        return ['items'=>$items,'kinds'=>RESOURCE_KINDS,'availability'=>AVAILABILITY];
    }
    if ($route==='resources' && $method==='POST') {
        $d=body(); $v=resourceInput($c,$d);
        if (in_array($v['kind'],['room','equipment'],true) ? !can($c,'settings.manage') && !can($c,'resources.manage') : !canResources($c)) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$v) { if (scalar('SELECT 1 FROM vt_resources WHERE tenant_id=? AND kind=? AND name=?',[$t,$v['kind'],$v['name']])) fail(409,'Já existe um recurso com este nome.'); $id=insert('vt_resources',$v+['tenant_id'=>$t]); trail($c,'resource.created','vt_resource',$id,['kind'=>$v['kind']]); return ['id'=>$id]; });
    }
    if (preg_match('#^resources/(\d+)$#',$route,$m) && $method==='GET') {
        if (!canResources($c) && !can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        $r=owned($c,'vt_resources',$m[1],'Recurso');
        return $r+['kind_label'=>RESOURCE_KINDS[$r['kind']],'availability_label'=>AVAILABILITY[$r['availability']],
            'events'=>rows('SELECT e.id,e.kind,e.note,e.created_at,u.name actor_name FROM vt_resource_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.resource_id=? ORDER BY e.id DESC LIMIT 100',[$t,$r['id']]),
            'reservations'=>rows('SELECT x.id,x.appointment_id,x.start_at,x.end_at,x.quantity,x.status,u.name professional_name FROM vt_reservations x LEFT JOIN vt_appointments a ON a.tenant_id=x.tenant_id AND a.id=x.appointment_id LEFT JOIN users u ON u.id=a.professional_id WHERE x.tenant_id=? AND x.resource_id=? AND x.end_at>=? ORDER BY x.start_at LIMIT 100',[$t,$r['id'],gmdate('Y-m-d H:i:s',time()-86400)]),
            'event_kinds'=>RESOURCE_EVENTS];
    }
    if (preg_match('#^resources/(\d+)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $o=lockOwned($c,'vt_resources',(int)$m[1],'Recurso');
            if (in_array($o['kind'],['room','equipment'],true) ? !can($c,'settings.manage') && !can($c,'resources.manage') : !canResources($c)) fail(403,'Sem permissão.','forbidden');
            if (array_key_exists('version',$d) && (int)$o['version']!==integer($d['version'])) fail(409,'O recurso foi alterado por outra pessoa. Recarregue.','version_conflict');
            $v=resourceInput($c,$d,$o['kind']); unset($v['kind']);
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE vt_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'resource.updated','vt_resource',(int)$o['id'],['active'=>$v['active'],'capacity'=>$v['capacity']]); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Disponibilidade, manutenção, higienização e incidentes ----------
    if (preg_match('#^resources/(\d+)/events$#',$route,$m) && $method==='POST') {
        if (!canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',['maintenance','hygiene','incident','unavailable','available']); $note=text($d,'note',$kind==='incident'||$kind==='unavailable'?5:0,500);
        return write($c,function() use($c,$t,$m,$d,$kind,$note) {
            $r=lockOwned($c,'vt_resources',(int)$m[1],'Recurso');
            $set=match($kind) {
                'maintenance'=>['availability'=>'maintenance','maintenance_until'=>dateValue($d['until']??null,true),'maintenance_note'=>$note],
                'hygiene'=>['availability'=>'available','last_hygiene_at'=>now()],
                'incident'=>flag($d,'make_unavailable')?['availability'=>'unavailable']:[],
                'unavailable'=>['availability'=>'unavailable'],
                'available'=>['availability'=>'available','maintenance_until'=>null],
            };
            if ($set) { $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($set))); query("UPDATE vt_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($set),[$t,$r['id']])); }
            resourceEvent($c,(int)$r['id'],$kind,$note); trail($c,'resource.'.$kind,'vt_resource',(int)$r['id']);
            return ['availability'=>$set['availability']??$r['availability']];
        });
    }
    // ---------- Reservas por atendimento ----------
    if ($route==='reservations' && $method==='GET') {
        if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); $a=owned($c,'vt_appointments',$_GET['appointment_id']??0,'Agendamento');
        return ['items'=>rows('SELECT x.id,x.resource_id,r.name,r.kind,r.location,x.quantity,x.status,x.returned_at,x.return_note FROM vt_reservations x JOIN vt_resources r ON r.tenant_id=x.tenant_id AND r.id=x.resource_id WHERE x.tenant_id=? AND x.appointment_id=? ORDER BY x.id',[$t,$a['id']])];
    }
    if ($route==='reservations' && $method==='POST') {
        if (!can($c,'schedule.write') && !canResources($c)) fail(403,'Sem permissão.','forbidden');
        $d=body(); $qty=integer($d['quantity']??1,1,50);
        return write($c,function() use($c,$t,$d,$qty) {
            $a=lockOwned($c,'vt_appointments',integer($d['appointment_id']??0),'Agendamento'); if (!in_array($a['status'],['scheduled','confirmed','in_progress'],true)) fail(422,'Reserve recursos apenas para horários em aberto.');
            $r=lockOwned($c,'vt_resources',integer($d['resource_id']??0),'Recurso'); if ($r['kind']==='room') fail(422,'Salas são escolhidas no próprio agendamento.');
            if (scalar("SELECT 1 FROM vt_reservations WHERE tenant_id=? AND appointment_id=? AND resource_id=? AND status='reserved'",[$t,$a['id'],$r['id']])) fail(409,'Este recurso já está reservado para o atendimento.');
            if ((int)$a['equipment_id']===(int)$r['id']) fail(409,'Este equipamento já está vinculado ao agendamento.');
            assertResourceFree($c,$r,$a['start_at'],$a['end_at'],$qty);
            $id=insert('vt_reservations',['tenant_id'=>$t,'resource_id'=>$r['id'],'appointment_id'=>$a['id'],'start_at'=>$a['start_at'],'end_at'=>$a['end_at'],'quantity'=>$qty,'created_by'=>$c['id']]);
            appointmentEvent($c,(int)$a['id'],'resource_reserved',['resource_id'=>(int)$r['id'],'quantity'=>$qty]); trail($c,'reservation.created','vt_reservation',$id,['resource_id'=>(int)$r['id']]); return ['id'=>$id];
        });
    }
    if (preg_match('#^reservations/(\d+)/(return|cancel)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write') && !canResources($c) && !$c['is_professional']) fail(403,'Sem permissão.','forbidden');
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $x=lockOwned($c,'vt_reservations',(int)$m[1],'Reserva'); if ($x['status']!=='reserved') fail(422,'Reserva já encerrada.');
            if ($m[2]==='cancel') { query("UPDATE vt_reservations SET status='canceled' WHERE tenant_id=? AND id=?",[$t,$x['id']]); trail($c,'reservation.canceled','vt_reservation',(int)$x['id']); return ['status'=>'canceled']; }
            // Devolução após a sessão: condição informada; higienização pendente ou dano tiram o recurso de uso até a liberação.
            $cond=choice($d['condition']??'ok',['ok','needs_hygiene','damaged']); $note=text($d,'note',$cond==='damaged'?5:0,300);
            query("UPDATE vt_reservations SET status='returned',returned_at=?,return_note=? WHERE tenant_id=? AND id=?",[now(),$note,$t,$x['id']]);
            if ($cond!=='ok') { query('UPDATE vt_resources SET availability=?,version=version+1 WHERE tenant_id=? AND id=?',[$cond==='damaged'?'unavailable':'hygiene',$t,$x['resource_id']]); resourceEvent($c,(int)$x['resource_id'],$cond==='damaged'?'incident':'unavailable',$note?:'Aguardando higienização após uso.'); }
            resourceEvent($c,(int)$x['resource_id'],'return','Reserva #'.(int)$x['id'].($note?': '.$note:'')); trail($c,'reservation.returned','vt_reservation',(int)$x['id'],['condition'=>$cond]); return ['status'=>'returned'];
        });
    }
    fail(404,'Operação não encontrada.');
}
