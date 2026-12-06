<?php
declare(strict_types=1);
// Cadastros da operação: unidades, horários, feriados, especialidades, serviços, convênios, tabela de preços,
// salas e equipamentos (com horários de disponibilidade, manutenção e indisponibilidade).
namespace VC\MG;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

function timeValue(mixed $v,string $label): string { if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$v)) fail(422,"$label inválido."); return $v.':00'; }
function hoursInput(mixed $list): array {
    $out=[]; foreach (array_slice(is_array($list)?$list:[],0,40) as $h) { if (!is_array($h)) continue; $s=timeValue($h['start']??'','Início'); $e=timeValue($h['end']??'','Fim'); if ($e<=$s) fail(422,'O fim deve ser depois do início.'); $out[]=['weekday'=>integer($h['weekday']??-1,0,6),'start'=>$s,'end'=>$e]; }
    return $out;
}
/** Preço vigente mais específico. Sem regra: preço base do serviço. Retorna também a origem para auditoria. */
function priceFor(array $c,int $service,int $unit,?int $professional,?int $insurer,string $date): array {
    $r=row('SELECT id,price FROM mg_prices WHERE tenant_id=? AND service_id=? AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?) AND (unit_id IS NULL OR unit_id=?) AND (professional_id IS NULL OR professional_id=?) AND insurer_id<=>?
        ORDER BY (professional_id IS NOT NULL) DESC,(unit_id IS NOT NULL) DESC,valid_from DESC,id DESC LIMIT 1',[$c['tenant_id'],$service,$date,$date,$unit,$professional??0,$insurer]);
    if ($r) return ['cents'=>dbCents($r['price']),'price_id'=>(int)$r['id']];
    if ($insurer) fail(422,'Não há preço vigente deste serviço para o convênio escolhido. Cadastre-o na tabela de preços.','price_missing');
    return ['cents'=>dbCents(scalar('SELECT base_price FROM mg_services WHERE tenant_id=? AND id=?',[$c['tenant_id'],$service])),'price_id'=>null];
}

function catalogRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id']; $get=$method==='GET';
    $need=function(string $p) use($c) { if (!can($c,$p)) fail(403,'Você não tem permissão para esta operação.','forbidden'); };
    // ---------- Unidades ----------
    if ($route==='units' && $get) {
        [$w,$a]=unitScope($c,'u.id');
        return ['items'=>rows("SELECT u.*,(SELECT COUNT(*) FROM mg_resources r WHERE r.tenant_id=u.tenant_id AND r.unit_id=u.id AND r.kind='room' AND r.active=1) rooms FROM mg_units u WHERE u.tenant_id=? AND $w ORDER BY u.active DESC,u.name",array_merge([$t],$a)),
            'hours'=>rows('SELECT id,unit_id,weekday,TIME_FORMAT(start_time,"%H:%i") start,TIME_FORMAT(end_time,"%H:%i") end FROM mg_work_hours WHERE tenant_id=? AND user_id IS NULL ORDER BY unit_id,weekday,start_time',[$t])];
    }
    if (($route==='units' || preg_match('#^units/(\d+)$#',$route,$m)) && $method==='POST') {
        $need('units.manage'); $d=body(); $v=['name'=>text($d,'name',2,120),'address'=>text($d,'address',0,300),'phone'=>text($d,'phone',0,40),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        $hours=array_key_exists('hours',$d)?hoursInput($d['hours']):null;
        return write($c,function() use($c,$t,$m,$v,$hours,$d) {
            if (empty($m[1])) { $id=insert('mg_units',$v+['tenant_id'=>$t]); trail($c,'unit.created','mg_unit',$id); }
            else { $o=lockOwned($c,'mg_units',(int)$m[1],'Unidade'); if (!unitAllowed($c,(int)$o['id'])) fail(403,'Você não tem acesso a esta unidade.','forbidden');
                if (array_key_exists('version',$d) && (int)$d['version']!==(int)$o['version']) fail(409,'A unidade foi alterada por outra pessoa. Recarregue.','version_conflict');
                if (!$v['active'] && (int)scalar("SELECT COUNT(*) FROM mg_units WHERE tenant_id=? AND active=1",[$t])<=1) fail(422,'Mantenha pelo menos uma unidade ativa.');
                query('UPDATE mg_units SET name=?,address=?,phone=?,active=?,version=version+1 WHERE tenant_id=? AND id=?',[$v['name'],$v['address'],$v['phone'],$v['active'],$t,$o['id']]); $id=(int)$o['id']; trail($c,'unit.updated','mg_unit',$id,['active'=>$v['active']]); }
            if ($hours!==null) { query('DELETE FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id IS NULL',[$t,$id]); foreach ($hours as $h) insert('mg_work_hours',['tenant_id'=>$t,'unit_id'=>$id,'weekday'=>$h['weekday'],'start_time'=>$h['start'],'end_time'=>$h['end']]); }
            return ['id'=>$id];
        });
    }
    // Horário do profissional por unidade.
    if (preg_match('#^professionals/(\d+)/hours$#',$route,$m)) {
        $pro=assertProfessional($c,$m[1]);
        if ($get) { if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT id,unit_id,weekday,TIME_FORMAT(start_time,"%H:%i") start,TIME_FORMAT(end_time,"%H:%i") end FROM mg_work_hours WHERE tenant_id=? AND user_id=? ORDER BY unit_id,weekday,start_time',[$t,$pro])]; }
        $need('units.manage'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0); $hours=hoursInput($d['hours']??[]);
        return write($c,function() use($c,$t,$pro,$unit,$hours) {
            // Mesmo profissional não pode ter jornadas sobrepostas em duas unidades.
            foreach ($hours as $h) if (scalar('SELECT 1 FROM mg_work_hours WHERE tenant_id=? AND user_id=? AND unit_id<>? AND weekday=? AND start_time<? AND end_time>?',[$t,$pro,$unit,$h['weekday'],$h['end'],$h['start']])) fail(409,'O profissional já tem jornada em outra unidade neste horário.','schedule_conflict');
            query('DELETE FROM mg_work_hours WHERE tenant_id=? AND unit_id=? AND user_id=?',[$t,$unit,$pro]);
            foreach ($hours as $h) insert('mg_work_hours',['tenant_id'=>$t,'unit_id'=>$unit,'user_id'=>$pro,'weekday'=>$h['weekday'],'start_time'=>$h['start'],'end_time'=>$h['end']]);
            trail($c,'professional.hours_updated','user',$pro,['unit_id'=>$unit]); return ['saved'=>count($hours)];
        });
    }
    // ---------- Feriados ----------
    if ($route==='holidays' && $get) { if (!can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT h.*,u.name unit_name FROM mg_holidays h LEFT JOIN mg_units u ON u.tenant_id=h.tenant_id AND u.id=h.unit_id WHERE h.tenant_id=? AND h.holiday_on>=? ORDER BY h.holiday_on',[$t,date('Y-m-d',strtotime(today($c).' -30 days'))])]; }
    if ($route==='holidays' && $method==='POST') {
        $need('units.manage'); $d=body(); $on=dateValue($d['holiday_on']??null); $unit=idOrNull($d['unit_id']??null); if ($unit) assertUnit($c,$unit); elseif (!$c['all_units']) fail(403,'Feriado geral exige acesso a todas as unidades.','forbidden');
        return write($c,function() use($c,$t,$on,$unit,$d) { $id=insert('mg_holidays',['tenant_id'=>$t,'unit_id'=>$unit,'holiday_on'=>$on,'name'=>text($d,'name',2,120)]); trail($c,'holiday.created','mg_holiday',$id,['on'=>$on]); return ['id'=>$id]; });
    }
    if (preg_match('#^holidays/(\d+)/delete$#',$route,$m) && $method==='POST') { $need('units.manage'); return write($c,function() use($c,$t,$m) { $h=lockOwned($c,'mg_holidays',(int)$m[1],'Feriado'); if ($h['unit_id']) assertUnit($c,$h['unit_id']); query('DELETE FROM mg_holidays WHERE tenant_id=? AND id=?',[$t,$h['id']]); trail($c,'holiday.deleted','mg_holiday',(int)$h['id'],['on'=>$h['holiday_on']]); return ['deleted'=>true]; }); }
    // ---------- Especialidades ----------
    if ($route==='specialties' && $get) return ['items'=>rows('SELECT s.*,(SELECT COUNT(*) FROM mg_professional_specialties p WHERE p.tenant_id=s.tenant_id AND p.specialty_id=s.id) professionals FROM mg_specialties s WHERE s.tenant_id=? ORDER BY s.active DESC,s.name',[$t]),'products'=>array_merge(['therapy'=>'Vortexis Therapy'],array_map(fn($p)=>$p['name'],array_diff_key(\VC\SUITE_PRODUCTS,['management'=>1])),['medical'=>'Vortexis Medical (futuro)','vet'=>'Vortexis Vet (futuro)'])];
    if (($route==='specialties' || preg_match('#^specialties/(\d+)$#',$route,$m)) && $method==='POST') {
        $need('units.manage'); $d=body(); $v=['name'=>text($d,'name',2,100),'product'=>($d['product']??'')===''?'':choice($d['product'],array_merge(\VC\productSlugs(),['medical','vet'])),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        if ($v['product']==='management') fail(422,'Escolha um produto especializado ou deixe em branco.');
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('mg_specialties',$v+['tenant_id'=>$t]); trail($c,'specialty.created','mg_specialty',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'mg_specialties',(int)$m[1],'Especialidade'); query('UPDATE mg_specialties SET name=?,product=?,active=? WHERE tenant_id=? AND id=?',[$v['name'],$v['product'],$v['active'],$t,$o['id']]); trail($c,'specialty.updated','mg_specialty',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Serviços ----------
    if ($route==='services' && $get) return ['items'=>rows('SELECT s.*,sp.name specialty_name FROM mg_services s LEFT JOIN mg_specialties sp ON sp.tenant_id=s.tenant_id AND sp.id=s.specialty_id WHERE s.tenant_id=? ORDER BY s.active DESC,s.name',[$t])];
    if (($route==='services' || preg_match('#^services/(\d+)$#',$route,$m)) && $method==='POST') {
        $need('units.manage'); $d=body(); $spec=idOrNull($d['specialty_id']??null); if ($spec) owned($c,'mg_specialties',$spec,'Especialidade');
        $v=['name'=>text($d,'name',2,120),'specialty_id'=>$spec,'duration_minutes'=>integer($d['duration_minutes']??0,5,720),'interval_minutes'=>integer($d['interval_minutes']??0,0,120),'base_price'=>dec(cents($d['base_price']??'0','preço base')),'requires_room'=>flag($d,'requires_room')?1:0,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v,$d) {
            if (empty($m[1])) { $id=insert('mg_services',$v+['tenant_id'=>$t]); trail($c,'service.created','mg_service',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'mg_services',(int)$m[1],'Serviço'); if (array_key_exists('version',$d) && (int)$d['version']!==(int)$o['version']) fail(409,'O serviço foi alterado por outra pessoa. Recarregue.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE mg_services SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'service.updated','mg_service',(int)$o['id'],['base_price'=>[$o['base_price'],$v['base_price']]]); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Convênios e tabela de preços ----------
    if ($route==='insurers' && $get) return ['items'=>rows('SELECT * FROM mg_insurers WHERE tenant_id=? ORDER BY active DESC,name',[$t])];
    if (($route==='insurers' || preg_match('#^insurers/(\d+)$#',$route,$m)) && $method==='POST') {
        $need('prices.manage'); $d=body(); $v=['name'=>text($d,'name',2,120),'registry'=>text($d,'registry',0,30),'payment_days'=>integer($d['payment_days']??30,0,365),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('mg_insurers',$v+['tenant_id'=>$t]); trail($c,'insurer.created','mg_insurer',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'mg_insurers',(int)$m[1],'Convênio'); query('UPDATE mg_insurers SET name=?,registry=?,payment_days=?,active=? WHERE tenant_id=? AND id=?',[$v['name'],$v['registry'],$v['payment_days'],$v['active'],$t,$o['id']]); trail($c,'insurer.updated','mg_insurer',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    if ($route==='prices' && $get) {
        if (!can($c,'prices.manage') && !can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT p.*,s.name service_name,u.name unit_name,us.name professional_name,i.name insurer_name FROM mg_prices p JOIN mg_services s ON s.tenant_id=p.tenant_id AND s.id=p.service_id LEFT JOIN mg_units u ON u.tenant_id=p.tenant_id AND u.id=p.unit_id LEFT JOIN users us ON us.id=p.professional_id LEFT JOIN mg_insurers i ON i.tenant_id=p.tenant_id AND i.id=p.insurer_id WHERE p.tenant_id=? ORDER BY s.name,p.valid_from DESC',[$t])];
    }
    // Preços não são editados: encerra-se a vigência e cria-se outro, preservando o histórico.
    if ($route==='prices' && $method==='POST') {
        $need('prices.manage'); $d=body(); $svc=(int)owned($c,'mg_services',$d['service_id']??0,'Serviço')['id'];
        $unit=idOrNull($d['unit_id']??null); if ($unit) assertUnit($c,$unit); $pro=idOrNull($d['professional_id']??null); if ($pro) assertProfessional($c,$pro); $ins=idOrNull($d['insurer_id']??null); if ($ins) owned($c,'mg_insurers',$ins,'Convênio');
        $from=dateValue($d['valid_from']??today($c)); $until=dateValue($d['valid_until']??null,true); if ($until && $until<$from) fail(422,'Fim da vigência antes do início.');
        return write($c,function() use($c,$t,$svc,$unit,$pro,$ins,$from,$until,$d) {
            if (scalar('SELECT 1 FROM mg_prices WHERE tenant_id=? AND service_id=? AND unit_id<=>? AND professional_id<=>? AND insurer_id<=>? AND valid_from<=COALESCE(?,"9999-12-31") AND (valid_until IS NULL OR valid_until>=?)',[$t,$svc,$unit,$pro,$ins,$until,$from])) fail(409,'Já existe preço vigente para esta combinação no período. Encerre a vigência anterior primeiro.','price_overlap');
            $id=insert('mg_prices',['tenant_id'=>$t,'service_id'=>$svc,'unit_id'=>$unit,'professional_id'=>$pro,'insurer_id'=>$ins,'price'=>dec(cents($d['price']??null,'preço')),'valid_from'=>$from,'valid_until'=>$until,'created_by'=>$c['id']]);
            trail($c,'price.created','mg_price',$id,['service_id'=>$svc,'price'=>$d['price']??null]); return ['id'=>$id];
        });
    }
    if (preg_match('#^prices/(\d+)/end$#',$route,$m) && $method==='POST') {
        $need('prices.manage'); $until=dateValue(body()['valid_until']??null);
        return write($c,function() use($c,$t,$m,$until) { $p=lockOwned($c,'mg_prices',(int)$m[1],'Preço'); if ($until<$p['valid_from']) fail(422,'Data anterior ao início da vigência.'); query('UPDATE mg_prices SET valid_until=? WHERE tenant_id=? AND id=?',[$until,$t,$p['id']]); trail($c,'price.ended','mg_price',(int)$p['id'],['until'=>$until]); return ['ended'=>true]; });
    }
    if ($route==='prices/quote' && $get) {
        if (!can($c,'schedule.write') && !can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
        $p=priceFor($c,(int)owned($c,'mg_services',$_GET['service_id']??0,'Serviço')['id'],assertUnit($c,$_GET['unit_id']??0),idOrNull($_GET['professional_id']??null),idOrNull($_GET['insurer_id']??null),dateValue($_GET['date']??today($c)));
        return ['price'=>dec($p['cents']),'price_id'=>$p['price_id']];
    }
    // ---------- Salas e equipamentos ----------
    if ($route==='resources' && $get) {
        if (!can($c,'schedule.read') && !can($c,'resources.manage')) fail(403,'Sem permissão.','forbidden'); [$w,$a]=unitScope($c,'r.unit_id');
        return ['items'=>rows("SELECT r.*,u.name unit_name FROM mg_resources r JOIN mg_units u ON u.tenant_id=r.tenant_id AND u.id=r.unit_id WHERE r.tenant_id=? AND $w ORDER BY u.name,r.kind DESC,r.name",array_merge([$t],$a)),
            'hours'=>rows('SELECT id,resource_id,weekday,TIME_FORMAT(start_time,"%H:%i") start,TIME_FORMAT(end_time,"%H:%i") end FROM mg_resource_hours WHERE tenant_id=? ORDER BY resource_id,weekday',[$t])];
    }
    if (($route==='resources' || preg_match('#^resources/(\d+)$#',$route,$m)) && $method==='POST') {
        $need('resources.manage'); $d=body(); $unit=assertUnit($c,$d['unit_id']??0);
        $v=['unit_id'=>$unit,'name'=>text($d,'name',2,100),'capacity'=>integer($d['capacity']??1,1,50),'notes'=>text($d,'notes',0,300),'next_maintenance_on'=>dateValue($d['next_maintenance_on']??null,true),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        $hours=array_key_exists('hours',$d)?hoursInput($d['hours']):null;
        return write($c,function() use($c,$t,$m,$v,$d,$hours) {
            if (empty($m[1])) { $id=insert('mg_resources',$v+['tenant_id'=>$t,'kind'=>choice($d['kind']??'room',['room','equipment'])]); trail($c,'resource.created','mg_resource',$id); }
            else { $o=lockOwned($c,'mg_resources',(int)$m[1],'Recurso'); assertUnit($c,$o['unit_id']); if (array_key_exists('version',$d) && (int)$d['version']!==(int)$o['version']) fail(409,'O recurso foi alterado por outra pessoa. Recarregue.','version_conflict');
                $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE mg_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']])); $id=(int)$o['id']; trail($c,'resource.updated','mg_resource',$id); }
            if ($hours!==null) { query('DELETE FROM mg_resource_hours WHERE tenant_id=? AND resource_id=?',[$t,$id]); foreach ($hours as $h) insert('mg_resource_hours',['tenant_id'=>$t,'resource_id'=>$id,'weekday'=>$h['weekday'],'start_time'=>$h['start'],'end_time'=>$h['end']]); }
            return ['id'=>$id];
        });
    }
    if (preg_match('#^resources/(\d+)/events$#',$route,$m)) {
        $r=owned($c,'mg_resources',$m[1],'Recurso'); assertUnit($c,$r['unit_id']);
        if ($get) return ['items'=>rows('SELECT e.*,u.name actor_name FROM mg_resource_events e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.resource_id=? ORDER BY e.id DESC LIMIT 100',[$t,$r['id']])];
        $need('resources.manage'); $d=body(); $kind=choice($d['kind']??'',['maintenance','unavailable','available','note']); $note=text($d,'note',in_array($kind,['maintenance','unavailable'],true)?5:0,500);
        return write($c,function() use($c,$t,$r,$kind,$note,$d) {
            $set=match($kind) { 'maintenance'=>['availability'=>'maintenance','maintenance_until'=>dateValue($d['until']??null)], 'unavailable'=>['availability'=>'unavailable'], 'available'=>['availability'=>'available','maintenance_until'=>null], 'note'=>[] };
            if ($set) { $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($set))); query("UPDATE mg_resources SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($set),[$t,$r['id']])); }
            // Agendamentos futuros afetados ficam visíveis para a recepção remarcar; nada é cancelado automaticamente.
            $affected=$kind==='available'||$kind==='note'?0:(int)scalar("SELECT COUNT(*) FROM mg_appointments WHERE tenant_id=? AND (room_id=? OR equipment_id=?) AND status IN ('requested','confirmed') AND start_at>=?".($kind==='maintenance'?' AND DATE(start_at)<=?':''),array_merge([$t,$r['id'],$r['id'],now()],$kind==='maintenance'?[$set['maintenance_until']]:[]));
            insert('mg_resource_events',['tenant_id'=>$t,'resource_id'=>$r['id'],'kind'=>$kind,'note'=>$note,'actor_id'=>$c['id']]); trail($c,'resource.'.$kind,'mg_resource',(int)$r['id'],['affected'=>$affected]);
            return ['affected_appointments'=>$affected];
        });
    }
    fail(404,'Operação não encontrada.');
}
