<?php
declare(strict_types=1);
// Carteira de vacinação e preventivos (vermífugos, ectoparasiticidas, outros). Previsão (planned) é separada da aplicação registrada (applied).
// Datas e próximas doses são sempre definidas pelo veterinário: não há calendário universal automático. Lote vencido não é aceito na aplicação.
// Fila de lembretes: sem provedor de mensagens, os lembretes ficam pendentes para envio manual (o WhatsApp abre com texto sem detalhes clínicos)
// e como alerta interno. Nada é marcado como entregue automaticamente.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Stock.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const PREVENTIVE_CATEGORIES=['vaccine'=>'Vacina','deworming'=>'Vermifugação','ectoparasite'=>'Controle de ectoparasitas','other'=>'Outro preventivo'];
const PREVENTIVE_STATUS=['planned'=>'Previsto','applied'=>'Aplicado','canceled'=>'Cancelado'];
const REMINDER_KINDS=['preventive'=>'Preventivo previsto','appointment'=>'Horário agendado','return'=>'Retorno'];

function preventiveRows(array $c,int $patient): array {
    return rows('SELECT e.*,u.name professional_name,cb.name created_by_name FROM vt_preventive_events e LEFT JOIN users u ON u.id=e.professional_id JOIN users cb ON cb.id=e.created_by WHERE e.tenant_id=? AND e.animal_id=? ORDER BY COALESCE(e.applied_on,e.planned_on) DESC,e.id DESC',[$c['tenant_id'],$patient]);
}
/** Dados da aplicação: lote manual ou lote do estoque (baixa de 1 unidade ou da quantidade informada, bloqueando lote vencido e saldo insuficiente). */
function applicationValues(array $c,array $d,int $patient,string $appliedOn): array {
    $v=['applied_on'=>$appliedOn,'manufacturer'=>text($d,'manufacturer',0,120),'lot'=>text($d,'lot',0,40),'lot_expires_on'=>dateValue($d['lot_expires_on']??null,true),'dose'=>text($d,'dose',0,40),
        'next_due_on'=>dateValue($d['next_due_on']??null,true),'professional_id'=>$c['id'],'notes'=>text($d,'notes',0,500),'product_id'=>null,'lot_id'=>null];
    if ($appliedOn>today($c)) fail(422,'A aplicação não pode estar no futuro. Para datas futuras registre uma previsão.');
    if ($v['next_due_on'] && $v['next_due_on']<=$appliedOn) fail(422,'A próxima dose deve ser depois da aplicação.');
    if ($lotId=idOrNull($d['lot_id']??null)) {
        $lot=owned($c,'vt_lots',$lotId,'Lote'); $prod=owned($c,'vt_products',$lot['product_id'],'Produto');
        $v=array_replace($v,['product_id'=>(int)$prod['id'],'lot_id'=>(int)$lot['id'],'lot'=>$lot['lot'],'lot_expires_on'=>$lot['expires_on'],'manufacturer'=>$v['manufacturer']?:$prod['manufacturer']]);
    }
    if ($v['lot_expires_on'] && $v['lot_expires_on']<$appliedOn) fail(422,'O lote informado estava vencido na data da aplicação. Confira o lote.','lot_expired');
    $enc=idOrNull($d['encounter_id']??null); if ($enc && (int)owned($c,'vt_encounters',$enc,'Atendimento')['animal_id']!==$patient) fail(422,'O atendimento é de outro animal.');
    $v['encounter_id']=$enc; return $v;
}
/** Gera lembretes pendentes (deduplicados) para preventivos previstos e horários agendados dentro da janela configurada. */
function remindersSync(array $c): int {
    $t=$c['tenant_id']; $s=tenantSettings($t); $until=(new \DateTimeImmutable(today($c)))->modify('+'.(int)$s['reminder_days'].' days')->format('Y-m-d'); $n=0;
    $tutorOf=fn(int $animal)=>scalar('SELECT l.tutor_id FROM vt_animal_tutors l WHERE l.tenant_id=? AND l.animal_id=? AND l.revoked_at IS NULL AND l.can_receive_info=1 ORDER BY l.is_primary DESC,l.id LIMIT 1',[$t,$animal]);
    foreach (rows("SELECT e.id,e.animal_id,e.planned_on FROM vt_preventive_events e JOIN vt_animals a ON a.tenant_id=e.tenant_id AND a.id=e.animal_id WHERE e.tenant_id=? AND e.status='planned' AND e.planned_on BETWEEN ? AND ? AND a.status='active'",[$t,today($c),$until]) as $e)
        $n+=query('INSERT IGNORE INTO vt_reminders(tenant_id,animal_id,tutor_id,kind,source_id,due_on,status,dedupe_key) VALUES (?,?,?,?,?,?,?,?)',[$t,$e['animal_id'],$tutorOf((int)$e['animal_id'])?:null,'preventive',$e['id'],$e['planned_on'],reminderStatus($c,(int)$e['animal_id']),'preventive:'.$e['id'].':'.$e['planned_on']])->rowCount();
    [$a,$b]=dayBounds($c,today($c),$until);
    foreach (rows("SELECT id,animal_id,start_at,is_return FROM vt_appointments WHERE tenant_id=? AND kind='appointment' AND status IN ('scheduled','confirmed') AND start_at>=? AND start_at<?",[$t,$a,$b]) as $x) {
        $day=utcToLocal($c,$x['start_at'])->format('Y-m-d'); $kind=$x['is_return']?'return':'appointment';
        $n+=query('INSERT IGNORE INTO vt_reminders(tenant_id,animal_id,tutor_id,kind,source_id,due_on,status,dedupe_key) VALUES (?,?,?,?,?,?,?,?)',[$t,$x['animal_id'],$tutorOf((int)$x['animal_id'])?:null,$kind,$x['id'],$day,reminderStatus($c,(int)$x['animal_id']),"$kind:".$x['id'].':'.$x['start_at']])->rowCount();
    }
    return $n;
}
/** Bloqueado quando não há autorização de lembretes registrada ou o tutor pediu para não ser contatado. */
function reminderStatus(array $c,int $animal): string {
    if (!consentGranted($c,$animal,'reminders')) return 'blocked';
    $pref=scalar('SELECT g.contact_preference FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=? AND l.animal_id=? AND l.revoked_at IS NULL AND l.can_receive_info=1 ORDER BY l.is_primary DESC LIMIT 1',[$c['tenant_id'],$animal]);
    return $pref==='nenhum'?'blocked':'pending';
}
function reminderMessage(array $c,array $r): string {
    $first=explode(' ',trim((string)$r['tutor_name']))[0]; $date=brDate($r['due_on']);
    $what=$r['kind']==='preventive'?'um cuidado preventivo previsto':($r['kind']==='return'?'um retorno agendado':'um horário agendado');
    return "Olá, $first! Lembrete: {$r['animal_name']} tem $what para $date na {$c['tenant']['tenant_name']}. Responda para confirmar ou reagendar.";
}

function preventiveRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='preventive' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,can($c,'clinical.read')?'clinical.read':'clinical.assist');
        return ['items'=>preventiveRows($c,$p),'categories'=>PREVENTIVE_CATEGORIES,'statuses'=>PREVENTIVE_STATUS,
            'lots'=>can($c,'stock.read')||can($c,'clinical.write')?rows("SELECT l.id,l.lot,l.expires_on,l.qty,p.name product_name,p.manufacturer,p.category FROM vt_lots l JOIN vt_products p ON p.tenant_id=l.tenant_id AND p.id=l.product_id WHERE l.tenant_id=? AND l.qty>0 AND l.expires_on>=? AND p.category IN ('vaccine','medicine') AND p.active=1 AND p.controlled=0 ORDER BY p.name,l.expires_on",[$t,today($c)]):[],
            'note'=>'Previsões e próximas doses são definidas pelo veterinário. O sistema não aplica calendário automático.'];
    }
    // Novo registro: previsão (data futura definida pelo veterinário) ou aplicação já feita.
    if ($route==='preventive' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.write');
        $cat=choice($d['category']??'',array_keys(PREVENTIVE_CATEGORIES)); $name=text($d,'name',2,160); $status=choice($d['status']??'planned',['planned','applied']);
        $qty=($d['qty']??'')!==''?qty($d['qty'],'quantidade aplicada'):1000;
        $row=['tenant_id'=>$t,'animal_id'=>$p,'category'=>$cat,'name'=>$name,'status'=>$status,'created_by'=>$c['id']];
        if ($status==='planned') { $row['planned_on']=dateValue($d['planned_on']??''); if ($row['planned_on']<today($c)) fail(422,'Previsão com data passada: registre como aplicação ou escolha uma data futura.'); $row['notes']=text($d,'notes',0,500); $row['professional_id']=$c['id']; }
        else $row=array_merge($row,applicationValues($c,$d,$p,dateValue($d['applied_on']??today($c))));
        return write($c,function() use($c,$t,$row,$p,$qty) {
            $id=insert('vt_preventive_events',$row);
            if ($row['status']==='applied' && $row['lot_id']) stockExit($c,(int)$row['lot_id'],$qty,'consume','Aplicação: '.$row['name'],['animal_id'=>$p,'encounter_id'=>$row['encounter_id'],'preventive_id'=>$id]);
            trail($c,'preventive.'.$row['status'],'vt_preventive_event',$id,['animal_id'=>$p,'category'=>$row['category']]); return ['id'=>$id];
        });
    }
    // Aplicação de um previsto: registra dados da aplicação; opcionalmente cria a próxima previsão com a data indicada pelo veterinário.
    if (preg_match('#^preventive/(\d+)/apply$#',$route,$m) && $method==='POST') {
        $d=body(); $qty=($d['qty']??'')!==''?qty($d['qty'],'quantidade aplicada'):1000;
        return write($c,function() use($c,$t,$m,$d,$qty) {
            $e=lockOwned($c,'vt_preventive_events',(int)$m[1],'Registro'); clinicalAccess($c,(int)$e['animal_id'],'clinical.write');
            if ($e['status']!=='planned') fail(422,'Só previsões podem ser registradas como aplicadas.');
            if ((int)$e['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue.','version_conflict');
            $v=applicationValues($c,$d,(int)$e['animal_id'],dateValue($d['applied_on']??today($c)));
            query('UPDATE vt_preventive_events SET status=\'applied\',applied_on=?,manufacturer=?,lot=?,lot_expires_on=?,dose=?,next_due_on=?,professional_id=?,notes=?,product_id=?,lot_id=?,encounter_id=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',
                [$v['applied_on'],$v['manufacturer'],$v['lot'],$v['lot_expires_on'],$v['dose'],$v['next_due_on'],$v['professional_id'],$v['notes'],$v['product_id'],$v['lot_id'],$v['encounter_id'],now(),$t,$e['id']]);
            if ($v['lot_id']) stockExit($c,(int)$v['lot_id'],$qty,'consume','Aplicação: '.$e['name'],['animal_id'=>(int)$e['animal_id'],'encounter_id'=>$v['encounter_id'],'preventive_id'=>(int)$e['id']]);
            query("UPDATE vt_reminders SET status='dismissed' WHERE tenant_id=? AND kind='preventive' AND source_id=? AND status IN ('pending','blocked')",[$t,$e['id']]);
            $next=null; if ($v['next_due_on'] && flag($d,'schedule_next')) { $next=insert('vt_preventive_events',['tenant_id'=>$t,'animal_id'=>$e['animal_id'],'category'=>$e['category'],'name'=>$e['name'],'status'=>'planned','planned_on'=>$v['next_due_on'],'professional_id'=>$c['id'],'previous_id'=>$e['id'],'created_by'=>$c['id']]); }
            trail($c,'preventive.applied','vt_preventive_event',(int)$e['id'],['next_id'=>$next]); return ['status'=>'applied','next_id'=>$next];
        });
    }
    // Cancelamento com motivo (previsão que não será feita, ou registro de aplicação feito por engano). Nada é apagado; estoque não é devolvido automaticamente.
    if (preg_match('#^preventive/(\d+)/cancel$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) {
            $e=lockOwned($c,'vt_preventive_events',(int)$m[1],'Registro'); clinicalAccess($c,(int)$e['animal_id'],'clinical.write'); if ($e['status']==='canceled') return ['already'=>true];
            query("UPDATE vt_preventive_events SET status='canceled',cancel_reason=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",[$reason,now(),$t,$e['id']]);
            query("UPDATE vt_reminders SET status='dismissed' WHERE tenant_id=? AND kind='preventive' AND source_id=? AND status IN ('pending','blocked')",[$t,$e['id']]);
            trail($c,'preventive.canceled','vt_preventive_event',(int)$e['id'],['from'=>$e['status'],'reason'=>$reason]); return ['status'=>'canceled','stock_note'=>$e['lot_id']?'A baixa de estoque não foi desfeita: registre um ajuste se o produto não foi usado.':null];
        });
    }
    // Previstos da clínica (painel e tela Vacinas): só metadados administrativos.
    if ($route==='preventive/due' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'clinical.assist') && !can($c,'schedule.read')) fail(403,'Sem permissão.','forbidden');
        [$from,$to]=period($c,['from'=>$_GET['from']??today($c),'to'=>$_GET['to']??(new \DateTimeImmutable(today($c)))->modify('+30 days')->format('Y-m-d')],366);
        return ['items'=>rows("SELECT e.id,e.animal_id,a.name animal_name,s.name species,e.category,e.name,e.planned_on,(SELECT g.name FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=e.tenant_id AND l.animal_id=e.animal_id AND l.revoked_at IS NULL ORDER BY l.is_primary DESC LIMIT 1) tutor_name
            FROM vt_preventive_events e JOIN vt_animals a ON a.tenant_id=e.tenant_id AND a.id=e.animal_id JOIN vt_species s ON s.tenant_id=a.tenant_id AND s.id=a.species_id WHERE e.tenant_id=? AND e.status='planned' AND e.planned_on BETWEEN ? AND ? AND a.status='active' ORDER BY e.planned_on,a.name LIMIT 500",[$t,$from,$to]),
            'overdue'=>(int)scalar("SELECT COUNT(*) FROM vt_preventive_events e JOIN vt_animals a ON a.tenant_id=e.tenant_id AND a.id=e.animal_id WHERE e.tenant_id=? AND e.status='planned' AND e.planned_on<? AND a.status='active'",[$t,today($c)]),'categories'=>PREVENTIVE_CATEGORIES];
    }
    // ---------- Lembretes ----------
    if ($route==='reminders' && $method==='GET') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); write($c,fn()=>remindersSync($c));
        $st=choice($_GET['status']??'pending',['pending','blocked','sent_manual','dismissed']);
        $items=rows('SELECT r.*,a.name animal_name,g.name tutor_name,g.phone FROM vt_reminders r JOIN vt_animals a ON a.tenant_id=r.tenant_id AND a.id=r.animal_id LEFT JOIN vt_tutors g ON g.tenant_id=r.tenant_id AND g.id=r.tutor_id WHERE r.tenant_id=? AND r.status=? ORDER BY r.due_on,r.id LIMIT 300',[$t,$st]);
        foreach ($items as &$r) { $r["text"]=reminderMessage($c,$r); $r['whatsapp_url']=$r['status']==='pending' && $r['phone']?waLink($r['phone'],$r['text']):''; unset($r['phone']); } unset($r);
        return ['items'=>$items,'kinds'=>REMINDER_KINDS,'note'=>'Não há provedor de mensagens configurado: o envio é manual (o WhatsApp abre com o texto pronto) e só é marcado como enviado por quem enviou. Lembretes bloqueados não têm autorização de contato registrada.'];
    }
    if (preg_match('#^reminders/(\d+)/(sent|dismiss)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $r=lockOwned($c,'vt_reminders',(int)$m[1],'Lembrete');
            if ($m[2]==='sent' && $r['status']!=='pending') fail(422,$r['status']==='blocked'?'Sem autorização de contato registrada: o lembrete não pode ser enviado.':'Lembrete já tratado.');
            query('UPDATE vt_reminders SET status=?,sent_by=?,sent_at=? WHERE tenant_id=? AND id=?',[$m[2]==='sent'?'sent_manual':'dismissed',$c['id'],now(),$t,$r['id']]);
            trail($c,'reminder.'.$m[2],'vt_reminder',(int)$r['id']); return ['status'=>$m[2]==='sent'?'sent_manual':'dismissed']; });
    }
    fail(404,'Operação não encontrada.');
}
