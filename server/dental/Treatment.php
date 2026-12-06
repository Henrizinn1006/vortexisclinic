<?php
declare(strict_types=1);
// Planos de tratamento e orçamentos.
// Plano: itens por procedimento, dente e superfícies, etapa, prioridade e responsável. Situações: rascunho, apresentado, aceito, em execução,
// concluído, suspenso, cancelado. Cada apresentação/alteração relevante gera versão cifrada.
// Orçamento: aceite comercial total ou parcial com evidência, validade, desconto autorizado e parcelamento. Não substitui consentimento clínico.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Chart.php';
require_once __DIR__.'/Clinical.php';
require_once __DIR__.'/Inventory.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const PLAN_STATUS=['draft'=>'Rascunho','presented'=>'Apresentado','accepted'=>'Aceito','in_progress'=>'Em execução','completed'=>'Concluído','suspended'=>'Suspenso','canceled'=>'Cancelado'];
const PRIORITIES=['low'=>'Baixa','normal'=>'Normal','high'=>'Alta','urgent'=>'Urgente'];
const QUOTE_STATUS=['draft'=>'Rascunho','presented'=>'Apresentado','accepted'=>'Aceito','partially_accepted'=>'Aceito parcialmente','rejected'=>'Recusado','expired'=>'Vencido','canceled'=>'Cancelado'];
const ACCEPTANCE_METHODS=['presencial_assinado'=>'Presencial com assinatura em papel','presencial_verbal'=>'Presencial (registrado pela clínica)','whatsapp'=>'WhatsApp','email'=>'E-mail','telefone'=>'Telefone','outro'=>'Outro'];

function planPurpose(int $t,int $id,int $v): string { return "$t:dt_plan:$id:$v"; }
function planVersionPurpose(int $t,int $id,int $v): string { return "$t:dt_plan_version:$id:$v"; }
function itemInput(array $c,array $i,int $order): array {
    $proc=owned($c,'dt_procedures',$i['procedure_id']??0,'Procedimento'); if (!$proc['active']) fail(422,'Procedimento inativo: '.$proc['name'].'.');
    $tooth=null; $surfaces=''; $region=text($i,'region',0,20);
    if (in_array($proc['tooth_scope'],['tooth','surface'],true)) {
        if (($i['tooth']??'')==='' || $i['tooth']===null) fail(422,$proc['name'].': informe o dente (FDI).','invalid_tooth');
        $tooth=toothValue($i['tooth'],'mixed');
        if ($proc['tooth_scope']==='surface') { $surfaces=surfacesValue($i['surfaces']??[],$tooth); if ($surfaces==='') fail(422,$proc['name'].": informe as superfícies do dente $tooth.",'invalid_surface'); }
    } elseif (($i['tooth']??'')!=='' && $i['tooth']!==null) $tooth=toothValue($i['tooth'],'mixed');
    if (in_array($proc['tooth_scope'],['arch','quadrant'],true) && $region==='') fail(422,$proc['name'].': informe a '.($proc['tooth_scope']==='arch'?'arcada':'região/quadrante').'.');
    $resp=idOrNull($i['responsible_id']??null); if ($resp) assertProfessional($c,$resp);
    $price=(array_key_exists('unit_price',$i)&&$i['unit_price']!==''&&$i['unit_price']!==null)?cents($i['unit_price'],'valor do item'):dbCents($proc['price']);
    return ['procedure_id'=>(int)$proc['id'],'tooth'=>$tooth,'surfaces'=>$surfaces,'region'=>$region,'stage'=>integer($i['stage']??1,1,20),'priority'=>choice($i['priority']??'normal',array_keys(PRIORITIES)),
        'responsible_id'=>$resp,'planned_on'=>dateValue($i['planned_on']??null,true),'quantity'=>integer($i['quantity']??1,1,100),'unit_price'=>dec($price),'notes'=>text($i,'notes',0,500),'sort_order'=>$order];
}
function planItems(array $c,int $plan): array {
    $items=rows('SELECT i.*,p.name procedure_name,p.code procedure_code,p.tooth_scope,u.name responsible_name,d.name done_by_name FROM dt_plan_items i JOIN dt_procedures p ON p.tenant_id=i.tenant_id AND p.id=i.procedure_id LEFT JOIN users u ON u.id=i.responsible_id LEFT JOIN users d ON d.id=i.done_by WHERE i.tenant_id=? AND i.plan_id=? ORDER BY i.stage,i.sort_order,i.id',[$c['tenant_id'],$plan]);
    foreach ($items as &$i) { $i['total']=dec(dbCents($i['unit_price'])*(int)$i['quantity']); $i['in_open_quote']=(bool)scalar("SELECT 1 FROM dt_quote_items qi JOIN dt_quotes q ON q.tenant_id=qi.tenant_id AND q.id=qi.quote_id WHERE qi.tenant_id=? AND qi.plan_item_id=? AND q.status IN ('draft','presented') LIMIT 1",[$c['tenant_id'],$i['id']]); }
    return $items;
}
function planTotals(array $items): array {
    $t=['planned'=>0,'accepted'=>0,'done'=>0,'canceled'=>0,'all'=>0];
    foreach ($items as $i) { $v=dbCents($i['unit_price'])*(int)$i['quantity']; $t[$i['status']]+=$v; if ($i['status']!=='canceled') $t['all']+=$v; }
    return array_map(fn($v)=>dec($v),$t);
}
function planPayload(array $c,array $p): array { return json_decode(decrypt($p['encrypted_payload'],planPurpose($c['tenant_id'],(int)$p['id'],(int)$p['version'])),true); }
/** Versão do plano (apresentação, aceite, alteração de itens): itens e conteúdo congelados, cifrados. */
function planSnapshot(array $c,array $p,string $reason): int {
    $t=$c['tenant_id']; $v=(int)scalar('SELECT COALESCE(MAX(version),0)+1 FROM dt_plan_versions WHERE tenant_id=? AND plan_id=?',[$t,$p['id']]);
    $snap=['title'=>$p['title'],'status'=>$p['status'],'payload'=>planPayload($c,$p),'items'=>array_map(fn($i)=>array_intersect_key($i,array_flip(['id','procedure_id','procedure_name','tooth','surfaces','region','stage','priority','responsible_name','quantity','unit_price','status','notes'])),planItems($c,(int)$p['id']))];
    $vid=insert('dt_plan_versions',['tenant_id'=>$t,'plan_id'=>$p['id'],'version'=>$v,'status'=>$p['status'],'encrypted_snapshot'=>'pending','reason'=>$reason,'actor_id'=>$c['id']]);
    query('UPDATE dt_plan_versions SET encrypted_snapshot=? WHERE tenant_id=? AND id=?',[encrypt(json($snap),planVersionPurpose($t,(int)$p['id'],$v)),$t,$vid]);
    return $v;
}
function setPlanStatus(array $c,array $p,string $status,string $reason=''): void {
    query('UPDATE dt_treatment_plans SET status=?,updated_at=? WHERE tenant_id=? AND id=?',[$status,now(),$c['tenant_id'],$p['id']]);
    trail($c,'plan.status','dt_plan',(int)$p['id'],['from'=>$p['status'],'to'=>$status,'reason'=>$reason]);
}
/** Após execução ou cancelamento de itens: em execução quando há item executado, concluído quando todos os itens ativos foram executados. */
function refreshPlanStatus(array $c,int $id): void {
    $p=row('SELECT * FROM dt_treatment_plans WHERE tenant_id=? AND id=?',[$c['tenant_id'],$id]); if (in_array($p['status'],['canceled','suspended','draft'],true)) return;
    $n=row("SELECT SUM(status='done') done,SUM(status IN ('planned','accepted')) open,SUM(status='accepted') accepted FROM dt_plan_items WHERE tenant_id=? AND plan_id=?",[$c['tenant_id'],$id]);
    $new=$p['status'];
    if ((int)$n['done']>0 && (int)$n['open']===0) $new='completed'; elseif ((int)$n['done']>0) $new='in_progress'; elseif ((int)$n['accepted']>0 && $p['status']==='presented') $new='accepted';
    if ($new!==$p['status']) setPlanStatus($c,$p,$new,'automático');
}
function planRow(array $c,array $p,bool $full=false): array {
    $items=planItems($c,(int)$p['id']); $clinical=false; try { clinicalAccess($c,(int)$p['patient_id']); $clinical=true; } catch (\VC\ApiError) {}
    $out=['id'=>(int)$p['id'],'patient_id'=>(int)$p['patient_id'],'title'=>$p['title'],'status'=>$p['status'],'status_label'=>PLAN_STATUS[$p['status']],'version'=>(int)$p['version'],'created_at'=>$p['created_at'],'updated_at'=>$p['updated_at'],
        'professional_id'=>(int)$p['professional_id'],'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$p['professional_id']]),'totals'=>planTotals($items),'item_count'=>count($items)];
    if (!$full) return $out;
    return $out+['items'=>$items,'clinical_access'=>$clinical,'content'=>$clinical?planPayload($c,$p):null,'alerts'=>$clinical?patientAlerts($c,(int)$p['patient_id']):null,'alert_labels'=>ALERT_TAGS,
        'versions'=>rows('SELECT v.version,v.status,v.reason,v.created_at,u.name actor_name FROM dt_plan_versions v JOIN users u ON u.id=v.actor_id WHERE v.tenant_id=? AND v.plan_id=? ORDER BY v.version DESC',[$c['tenant_id'],$p['id']]),
        'quotes'=>rows('SELECT id,number,status,valid_until,subtotal,discount,accepted_total,created_at FROM dt_quotes WHERE tenant_id=? AND plan_id=? ORDER BY id DESC',[$c['tenant_id'],$p['id']]),
        'can_edit'=>$clinical && can($c,'treatment.write') && in_array($p['status'],['draft','presented','accepted','in_progress'],true),'can_execute'=>$clinical && $c['is_professional'] && can($c,'treatment.write'),'status_labels'=>PLAN_STATUS,'priorities'=>PRIORITIES];
}
// ---------- Orçamentos ----------
function quoteItems(array $c,int $quote): array {
    return rows('SELECT qi.*,p.name procedure_name,p.code procedure_code FROM dt_quote_items qi JOIN dt_procedures p ON p.tenant_id=qi.tenant_id AND p.id=qi.procedure_id WHERE qi.tenant_id=? AND qi.quote_id=? ORDER BY qi.id',[$c['tenant_id'],$quote]);
}
function lineCents(array $i): int { return dbCents($i['unit_price'])*(int)$i['quantity']-dbCents($i['item_discount']); }
/** Total aceito: soma dos itens aceitos; o desconto geral do orçamento é proporcional ao que foi aceito (arredondado ao centavo). */
function acceptedTotal(array $q,array $items,array $acceptedIds): array {
    $sub=0; $acc=0; foreach ($items as $i) { $sub+=lineCents($i); if (in_array((int)$i['id'],$acceptedIds,true)) $acc+=lineCents($i); }
    $disc=dbCents($q['discount']); $prop=$sub>0?intdiv($disc*$acc*2+$sub,2*$sub):0;
    return ['subtotal'=>$sub,'accepted_subtotal'=>$acc,'discount'=>$prop,'total'=>$acc-$prop];
}
function quoteRow(array $c,array $q,bool $full=false): array {
    $items=quoteItems($c,(int)$q['id']); $sub=array_sum(array_map('VC\DT\lineCents',$items));
    $out=$q+['status_label'=>QUOTE_STATUS[$q['status']],'subtotal_cents'=>$sub,'total_cents'=>$sub-dbCents($q['discount']),'patient_name'=>scalar('SELECT name FROM dt_patients WHERE tenant_id=? AND id=?',[$c['tenant_id'],$q['patient_id']])];
    if ($full) $out+=['items'=>$items,'methods'=>ACCEPTANCE_METHODS,'expired'=>$q['status']==='presented' && $q['valid_until']<today($c),'discount_authorized_by_name'=>$q['discount_authorized_by']?scalar('SELECT name FROM users WHERE id=?',[$q['discount_authorized_by']]):null,
        'accepted_recorded_by_name'=>$q['accepted_recorded_by']?scalar('SELECT name FROM users WHERE id=?',[$q['accepted_recorded_by']]):null,'max_discount_percent'=>tenantSettings($c['tenant_id'])['max_discount_percent'],'can_authorize_discount'=>can($c,'discounts.authorize')];
    return $out;
}
/** Desconto acima do limite da clínica exige permissão de autorização; quem autorizou fica registrado. */
function discountCheck(array $c,int $subtotal,int $discount): ?int {
    if ($discount<0 || $discount>=$subtotal && $subtotal>0) fail(422,'O desconto deve ser menor que o subtotal.');
    if ($discount===0) return null;
    $max=(int)tenantSettings($c['tenant_id'])['max_discount_percent'];
    if ($discount*100>$subtotal*$max) { if (!can($c,'discounts.authorize')) fail(403,"Desconto acima de $max% exige autorização do gestor.",'discount_authorization'); return $c['id']; }
    return null;
}
function expireQuotes(array $c): void {
    foreach (rows("SELECT id FROM dt_quotes WHERE tenant_id=? AND status='presented' AND valid_until<?",[$c['tenant_id'],today($c)]) as $q) { query("UPDATE dt_quotes SET status='expired',version=version+1 WHERE tenant_id=? AND id=?",[$c['tenant_id'],$q['id']]); trail($c,'quote.expired','dt_quote',(int)$q['id']); }
}
function quotePdf(array $c,array $q): string {
    $items=quoteItems($c,(int)$q['id']); $p=row('SELECT name,cpf FROM dt_patients WHERE tenant_id=? AND id=?',[$c['tenant_id'],$q['patient_id']]); $sub=array_sum(array_map('VC\DT\lineCents',$items));
    $html='<h1>Orçamento nº '.(int)$q['number'].'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).' · Emitido em '.esc(brDate(substr($q['created_at'],0,10))).' · Válido até '.esc(brDate($q['valid_until'])).'</p><h2>'.esc($q['title']).'</h2>';
    $html.='<table><tr><th>Procedimento</th><th>Dente / superfícies</th><th>Qtd.</th><th>Unitário</th><th>Desconto</th><th>Total</th>'.(in_array($q['status'],['accepted','partially_accepted'],true)?'<th>Aceito</th>':'').'</tr>';
    foreach ($items as $i) $html.='<tr><td>'.esc($i['description']).'</td><td>'.esc(($i['tooth']?:'—').($i['surfaces']!==''?' · '.$i['surfaces']:'')).'</td><td>'.(int)$i['quantity'].'</td><td>'.esc(moneyLabel(dbCents($i['unit_price']))).'</td><td>'.esc(moneyLabel(dbCents($i['item_discount']))).'</td><td>'.esc(moneyLabel(lineCents($i))).'</td>'.(in_array($q['status'],['accepted','partially_accepted'],true)?'<td>'.($i['accepted']?'Sim':'Não').'</td>':'').'</tr>';
    $html.='</table><table><tr><th>Subtotal</th><td>'.esc(moneyLabel($sub)).'</td></tr><tr><th>Desconto</th><td>'.esc(moneyLabel(dbCents($q['discount']))).($q['discount_reason']?' · '.esc($q['discount_reason']):'').'</td></tr><tr><th>Total</th><td><strong>'.esc(moneyLabel($sub-dbCents($q['discount']))).'</strong></td></tr>';
    if ($q['accepted_total']!==null) $html.='<tr><th>Total aceito</th><td><strong>'.esc(moneyLabel(dbCents($q['accepted_total']))).'</strong></td></tr>';
    $html.='</table>'.($q['payment_terms']?'<h2>Condições de pagamento</h2><p>'.nl2br(esc($q['payment_terms'])).' · '.(int)$q['installments'].' parcela(s)</p>':'');
    if ($q['accepted_at']) $html.='<h2>Aceite</h2><p>Aceito por '.esc($q['accepted_by_name']).' em '.esc(utcToLocal($c,$q['accepted_at'])->format('d/m/Y H:i')).' · Forma: '.esc(ACCEPTANCE_METHODS[$q['acceptance_method']]??$q['acceptance_method']).($q['acceptance_note']?' · '.esc($q['acceptance_note']):'').'</p>';
    $html.='<p class="muted">Este orçamento registra condições comerciais. O consentimento clínico para cada procedimento é obtido e registrado separadamente pelo dentista responsável. Valores definidos pela clínica.</p>';
    return $html;
}
function treatmentRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    $read=fn()=>can($c,'treatment.read')||can($c,'treatment.write')?true:fail(403,'Sem permissão para planos de tratamento.','forbidden');
    // ---------- Planos ----------
    if ($route==='plans' && $method==='GET') {
        $read(); $where='p.tenant_id=?'; $args=[$t];
        if (($_GET['patient_id']??'')!=='') { $where.=' AND p.patient_id=?'; $args[]=(int)owned($c,'dt_patients',$_GET['patient_id'],'Paciente')['id']; }
        if (($_GET['status']??'')!=='') { $where.=' AND p.status=?'; $args[]=choice($_GET['status'],array_keys(PLAN_STATUS)); }
        $items=array_map(fn($p)=>planRow($c,$p)+['patient_name'=>$p['patient_name']],rows("SELECT p.*,pt.name patient_name FROM dt_treatment_plans p JOIN dt_patients pt ON pt.tenant_id=p.tenant_id AND pt.id=p.patient_id WHERE $where ORDER BY p.updated_at DESC LIMIT 500",$args));
        return ['items'=>$items,'status_labels'=>PLAN_STATUS];
    }
    if ($route==='plans' && $method==='POST') {
        $d=body(); $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); if (!can($c,'treatment.write')) fail(403,'Sem permissão.','forbidden'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $items=$d['items']??[]; if (!is_array($items) || count($items)>200) fail(422,'Itens inválidos.'); $vals=[]; foreach (array_values($items) as $k=>$i) $vals[]=itemInput($c,is_array($i)?$i:[],$k);
        $payload=['objectives'=>text($d,'objectives',0,4000),'notes'=>text($d,'notes',0,4000),'alternatives'=>text($d,'alternatives',0,4000)]; $title=text($d,'title',3,160);
        return write($c,function() use($c,$t,$p,$vals,$payload,$title) {
            $id=insert('dt_treatment_plans',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'title'=>$title,'encrypted_payload'=>'pending']);
            query('UPDATE dt_treatment_plans SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($payload),planPurpose($t,$id,1)),$t,$id]);
            foreach ($vals as $v) insert('dt_plan_items',$v+['tenant_id'=>$t,'plan_id'=>$id]);
            trail($c,'plan.created','dt_plan',$id,['items'=>count($vals)]); return ['id'=>$id];
        });
    }
    if (preg_match('#^plans/(\d+)$#',$route,$m) && $method==='GET') { $read(); $p=owned($c,'dt_treatment_plans',$m[1],'Plano'); return planRow($c,$p,true)+['patient_name'=>scalar('SELECT name FROM dt_patients WHERE tenant_id=? AND id=?',[$t,$p['patient_id']])]; }
    if (preg_match('#^plans/(\d+)/versions/(\d+)$#',$route,$m) && $method==='GET') {
        $p=owned($c,'dt_treatment_plans',$m[1],'Plano'); clinicalAccess($c,(int)$p['patient_id']); $v=row('SELECT * FROM dt_plan_versions WHERE tenant_id=? AND plan_id=? AND version=?',[$t,$p['id'],integer($m[2])]); if (!$v) fail(404,'Versão não encontrada.','not_found');
        return ['version'=>(int)$v['version'],'reason'=>$v['reason'],'created_at'=>$v['created_at'],'snapshot'=>json_decode(decrypt($v['encrypted_snapshot'],planVersionPurpose($t,(int)$p['id'],(int)$v['version'])),true)];
    }
    if (preg_match('#^plans/(\d+)$#',$route,$m) && $method==='POST') {
        $d=body(); if (!can($c,'treatment.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m,$d) {
            $p=lockOwned($c,'dt_treatment_plans',(int)$m[1],'Plano'); clinicalAccess($c,(int)$p['patient_id'],'clinical.write');
            if ((int)$p['version']!==integer($d['version']??0)) fail(409,'O plano foi alterado por outra pessoa. Recarregue.','version_conflict');
            if (in_array($p['status'],['completed','canceled'],true)) fail(422,'Plano encerrado não pode ser alterado.');
            $id=(int)$p['id']; $current=planItems($c,$id); $byId=[]; foreach ($current as $i) $byId[(int)$i['id']]=$i;
            $items=$d['items']??[]; if (!is_array($items) || count($items)>200) fail(422,'Itens inválidos.'); $keep=[];
            foreach (array_values($items) as $k=>$i) {
                if (!is_array($i)) fail(422,'Item inválido.'); $iid=idOrNull($i['id']??null);
                if ($iid) {
                    if (!isset($byId[$iid])) fail(422,'Item não pertence a este plano.'); $old=$byId[$iid]; $keep[]=$iid;
                    // Itens aceitos ou executados não mudam de procedimento, dente ou preço: preservam o que foi orçado.
                    if ($old['status']!=='planned') { query('UPDATE dt_plan_items SET stage=?,priority=?,responsible_id=?,planned_on=?,sort_order=? WHERE tenant_id=? AND id=?',[integer($i['stage']??$old['stage'],1,20),choice($i['priority']??$old['priority'],array_keys(PRIORITIES)),($r=idOrNull($i['responsible_id']??null))?assertProfessional($c,$r):null,dateValue($i['planned_on']??null,true),$k,$t,$iid]); continue; }
                    if ($old['in_open_quote']) { $v=itemInput($c,$i,$k); if ($v['unit_price']!==$old['unit_price'] || $v['procedure_id']!==(int)$old['procedure_id'] || (string)$v['tooth']!==(string)$old['tooth']) fail(409,'O item '.$old['procedure_name'].' está em orçamento aberto. Cancele o orçamento antes de alterá-lo.'); }
                    $v=itemInput($c,$i,$k); $sets=implode(',',array_map(fn($x)=>"$x=?",array_keys($v)));
                    query("UPDATE dt_plan_items SET $sets WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$iid]));
                } else $keep[]=insert('dt_plan_items',itemInput($c,$i,$k)+['tenant_id'=>$t,'plan_id'=>$id]);
            }
            foreach ($current as $i) if (!in_array((int)$i['id'],$keep,true)) {
                if ($i['status']!=='planned') fail(422,'Itens aceitos ou executados não são removidos: cancele o item com motivo.');
                if ($i['in_open_quote']) fail(409,'O item '.$i['procedure_name'].' está em orçamento aberto.');
                query('DELETE FROM dt_plan_items WHERE tenant_id=? AND id=?',[$t,$i['id']]);
            }
            $payload=['objectives'=>text($d,'objectives',0,4000),'notes'=>text($d,'notes',0,4000),'alternatives'=>text($d,'alternatives',0,4000)]; $v=(int)$p['version']+1;
            query('UPDATE dt_treatment_plans SET title=?,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[text($d,'title',3,160),encrypt(json($payload),planPurpose($t,$id,$v)),$v,now(),$t,$id]);
            $p=row('SELECT * FROM dt_treatment_plans WHERE tenant_id=? AND id=?',[$t,$id]);
            if ($p['status']!=='draft') planSnapshot($c,$p,text($d,'reason',0,500)?:'Alteração do plano');
            trail($c,'plan.updated','dt_plan',$id,['version'=>$v]); return ['version'=>$v];
        });
    }
    if (preg_match('#^plans/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); if (!can($c,'treatment.write')) fail(403,'Sem permissão.','forbidden'); $to=choice($d['status']??'',['draft','presented','suspended','canceled','in_progress','completed']); $reason=text($d,'reason',0,500);
        return write($c,function() use($c,$t,$m,$to,$reason) {
            $p=lockOwned($c,'dt_treatment_plans',(int)$m[1],'Plano'); clinicalAccess($c,(int)$p['patient_id'],'clinical.write');
            $allowed=['draft'=>['presented','canceled'],'presented'=>['draft','canceled','suspended'],'accepted'=>['suspended','canceled','in_progress'],'in_progress'=>['suspended','completed'],'suspended'=>['in_progress','canceled'],'completed'=>[],'canceled'=>[]];
            if (!in_array($to,$allowed[$p['status']],true)) fail(422,'Mudança de situação não permitida: '.PLAN_STATUS[$p['status']].' → '.PLAN_STATUS[$to].'.');
            if (in_array($to,['suspended','canceled'],true) && mb_strlen($reason)<5) fail(422,'Informe o motivo (mínimo de 5 caracteres).');
            $open=(int)scalar("SELECT COUNT(*) FROM dt_plan_items WHERE tenant_id=? AND plan_id=? AND status IN ('planned','accepted')",[$t,$p['id']]);
            if ($to==='presented' && !(int)scalar('SELECT COUNT(*) FROM dt_plan_items WHERE tenant_id=? AND plan_id=?',[$t,$p['id']])) fail(422,'Inclua ao menos um procedimento antes de apresentar.');
            if ($to==='completed' && $open) fail(422,"Ainda há $open item(ns) não executado(s). Execute ou cancele com motivo.");
            if ($to==='canceled') { foreach (rows("SELECT id FROM dt_quotes WHERE tenant_id=? AND plan_id=? AND status IN ('draft','presented')",[$t,$p['id']]) as $q) query("UPDATE dt_quotes SET status='canceled',version=version+1 WHERE tenant_id=? AND id=?",[$t,$q['id']]); query("UPDATE dt_plan_items SET status='canceled' WHERE tenant_id=? AND plan_id=? AND status IN ('planned','accepted')",[$t,$p['id']]); }
            setPlanStatus($c,$p,$to,$reason); $p['status']=$to; $v=planSnapshot($c,$p,$reason?:PLAN_STATUS[$to]);
            return ['status'=>$to,'version'=>$v];
        });
    }
    // ---------- Execução de itens (dentista), com baixa de materiais idempotente ----------
    if (preg_match('#^plan-items/(\d+)/(execute|cancel)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $i=lockOwned($c,'dt_plan_items',(int)$m[1],'Item do plano'); $p=lockOwned($c,'dt_treatment_plans',(int)$i['plan_id'],'Plano');
            if ($m[2]==='cancel') {
                if (!can($c,'treatment.write')) fail(403,'Sem permissão.','forbidden'); clinicalAccess($c,(int)$p['patient_id'],'clinical.write');
                if (!in_array($i['status'],['planned','accepted'],true)) fail(422,'Somente itens não executados podem ser cancelados.');
                $reason=text($d,'reason',5,500); query("UPDATE dt_plan_items SET status='canceled',notes=CONCAT(notes,?) WHERE tenant_id=? AND id=?",[' [Cancelado: '.$reason.']',$t,$i['id']]);
                trail($c,'plan.item_canceled','dt_plan_item',(int)$i['id'],['reason'=>$reason]); refreshPlanStatus($c,(int)$p['id']); return ['status'=>'canceled'];
            }
            if (!can($c,'treatment.write')) fail(403,'Sem permissão.','forbidden'); validateAccess($c,(int)$p['patient_id']);
            if ($i['status']==='done') return ['status'=>'done','already'=>true];
            if ($i['status']!=='accepted') fail(422,'Somente itens com orçamento aceito podem ser executados.');
            if (!in_array($p['status'],['accepted','in_progress'],true)) fail(422,'O plano precisa estar aceito ou em execução (situação atual: '.PLAN_STATUS[$p['status']].').');
            $appointment=idOrNull($d['appointment_id']??null);
            if ($appointment) { $a=owned($c,'dt_appointments',$appointment,'Atendimento'); if ((int)$a['patient_id']!==(int)$p['patient_id']) fail(422,'O atendimento é de outro paciente.'); if (!in_array($a['status'],['in_progress','completed','confirmed','scheduled'],true)) fail(422,'Atendimento cancelado ou com falta.'); }
            query("UPDATE dt_plan_items SET status='done',done_at=?,done_by=?,done_appointment_id=? WHERE tenant_id=? AND id=?",[now(),$c['id'],$appointment,$t,$i['id']]);
            $materials=$d['materials']??[]; if (!is_array($materials) || count($materials)>30) fail(422,'Materiais inválidos.'); $moves=[];
            foreach ($materials as $k=>$mt) { if (!is_array($mt)) fail(422,'Material inválido.'); $moves[]=stockConsume($c,$mt,"exec:{$i['id']}:".($mt['item_id']??0).':'.($mt['lot_id']??0),$appointment,(int)$i['id'],'Execução: item #'.$i['id']); }
            commissionOnExecution($c,$i,$c['id']);
            trail($c,'plan.item_executed','dt_plan_item',(int)$i['id'],['appointment_id'=>$appointment,'materials'=>count($moves)]); refreshPlanStatus($c,(int)$p['id']);
            return ['status'=>'done','movements'=>$moves,'tooth'=>$i['tooth']?(int)$i['tooth']:null];
        });
    }
    // ---------- Orçamentos ----------
    if ($route==='quotes' && $method==='GET') {
        $read(); write($c,fn()=>expireQuotes($c)); $where='q.tenant_id=?'; $args=[$t];
        if (($_GET['patient_id']??'')!=='') { $where.=' AND q.patient_id=?'; $args[]=(int)owned($c,'dt_patients',$_GET['patient_id'],'Paciente')['id']; }
        if (($_GET['status']??'')!=='') { $where.=' AND q.status=?'; $args[]=choice($_GET['status'],array_keys(QUOTE_STATUS)); }
        return ['items'=>array_map(fn($q)=>quoteRow($c,$q),rows("SELECT q.* FROM dt_quotes q WHERE $where ORDER BY q.id DESC LIMIT 500",$args)),'status_labels'=>QUOTE_STATUS];
    }
    if ($route==='quotes' && $method==='POST') {
        $d=body(); if (!can($c,'quotes.manage')) fail(403,'Sem permissão para orçamentos.','forbidden');
        $plan=owned($c,'dt_treatment_plans',$d['plan_id']??0,'Plano'); if (!in_array($plan['status'],['draft','presented','accepted','in_progress'],true)) fail(422,'O plano não aceita novos orçamentos na situação atual.');
        $ids=$d['item_ids']??null; $items=array_filter(planItems($c,(int)$plan['id']),fn($i)=>$i['status']==='planned' && !$i['in_open_quote'] && ($ids===null || (is_array($ids) && in_array((int)$i['id'],array_map('intval',$ids),true))));
        if (!$items) fail(422,'Não há itens planejados disponíveis para orçar (itens já orçados em aberto, aceitos ou executados ficam de fora).');
        $settings=tenantSettings($t); $valid=dateValue($d['valid_until']??(new \DateTimeImmutable(today($c)))->modify('+'.$settings['quote_validity_days'].' days')->format('Y-m-d')); if ($valid<today($c)) fail(422,'A validade não pode estar no passado.');
        $sub=array_sum(array_map(fn($i)=>dbCents($i['unit_price'])*(int)$i['quantity'],$items)); $disc=cents($d['discount']??'0','desconto'); $auth=discountCheck($c,$sub,$disc);
        if ($disc>0 && text($d,'discount_reason',0,300)==='') fail(422,'Informe o motivo do desconto.');
        return write($c,function() use($c,$t,$plan,$items,$valid,$sub,$disc,$auth,$d) {
            $n=(int)scalar('SELECT COALESCE(MAX(number),0)+1 FROM dt_quotes WHERE tenant_id=?',[$t]);
            $id=insert('dt_quotes',['tenant_id'=>$t,'patient_id'=>$plan['patient_id'],'plan_id'=>$plan['id'],'number'=>$n,'title'=>text($d,'title',0,160)?:$plan['title'],'valid_until'=>$valid,'discount'=>dec($disc),'discount_reason'=>text($d,'discount_reason',0,300),'discount_authorized_by'=>$auth,
                'payment_terms'=>text($d,'payment_terms',0,500),'installments'=>integer($d['installments']??1,1,48),'notes'=>text($d,'notes',0,1000),'subtotal'=>dec($sub),'created_by'=>$c['id']]);
            foreach ($items as $i) insert('dt_quote_items',['tenant_id'=>$t,'quote_id'=>$id,'plan_item_id'=>$i['id'],'procedure_id'=>$i['procedure_id'],'description'=>mb_substr($i['procedure_name'].($i['region']?' · '.$i['region']:''),0,250),'tooth'=>$i['tooth'],'surfaces'=>$i['surfaces'],'quantity'=>$i['quantity'],'unit_price'=>$i['unit_price']]);
            trail($c,'quote.created','dt_quote',$id,['number'=>$n,'subtotal'=>dec($sub),'discount'=>dec($disc),'discount_authorized_by'=>$auth]); return ['id'=>$id,'number'=>$n];
        });
    }
    if (preg_match('#^quotes/(\d+)$#',$route,$m) && $method==='GET') { $read(); write($c,fn()=>expireQuotes($c)); return quoteRow($c,owned($c,'dt_quotes',$m[1],'Orçamento'),true); }
    if (preg_match('#^quotes/(\d+)/pdf$#',$route,$m) && $method==='GET') { $read(); $q=owned($c,'dt_quotes',$m[1],'Orçamento'); write($c,fn()=>trail($c,'quote.pdf_exported','dt_quote',(int)$q['id'])); sendFile(pdfBytes(quotePdf($c,$q)),'application/pdf','orcamento-'.$q['number'].'.pdf'); }
    if (preg_match('#^quotes/(\d+)(/present|/accept|/reject|/cancel)?$#',$route,$m) && $method==='POST') {
        $d=body(); if (!can($c,'quotes.manage')) fail(403,'Sem permissão para orçamentos.','forbidden'); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            expireQuotes($c);
            $q=lockOwned($c,'dt_quotes',(int)$m[1],'Orçamento'); $id=(int)$q['id'];
            if ((int)$q['version']!==integer($d['version']??0)) fail(409,'O orçamento foi alterado. Recarregue.','version_conflict');
            $items=quoteItems($c,$id); $plan=$q['plan_id']?lockOwned($c,'dt_treatment_plans',(int)$q['plan_id'],'Plano'):null;
            if ($action==='') {
                if ($q['status']!=='draft') fail(422,'Somente rascunhos são editados. Cancele e gere um novo orçamento.');
                $disc=cents($d['discount']??'0','desconto'); $lines=is_array($d['item_discounts']??null)?$d['item_discounts']:[];
                foreach ($items as &$i) { if (array_key_exists((string)$i['id'],$lines)) { $v=cents($lines[(string)$i['id']],'desconto do item'); if ($v>=dbCents($i['unit_price'])*(int)$i['quantity']) fail(422,'Desconto do item maior que o valor.'); query('UPDATE dt_quote_items SET item_discount=? WHERE tenant_id=? AND id=?',[dec($v),$t,$i['id']]); $i['item_discount']=dec($v); } }
                unset($i); $sub=array_sum(array_map('VC\DT\lineCents',$items)); $itemDisc=array_sum(array_map(fn($i)=>dbCents($i['item_discount']),$items)); $gross=$sub+$itemDisc;
                $auth=discountCheck($c,$gross,$disc+$itemDisc); if (($disc+$itemDisc)>0 && text($d,'discount_reason',0,300)==='') fail(422,'Informe o motivo do desconto.');
                $valid=dateValue($d['valid_until']??$q['valid_until']); if ($valid<today($c)) fail(422,'A validade não pode estar no passado.');
                query('UPDATE dt_quotes SET title=?,valid_until=?,discount=?,discount_reason=?,discount_authorized_by=?,payment_terms=?,installments=?,notes=?,subtotal=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',
                    [text($d,'title',2,160),$valid,dec($disc),text($d,'discount_reason',0,300),$auth,text($d,'payment_terms',0,500),integer($d['installments']??1,1,48),text($d,'notes',0,1000),dec($sub),now(),$t,$id]);
                trail($c,'quote.updated','dt_quote',$id,['discount'=>dec($disc),'item_discount'=>dec($itemDisc),'authorized_by'=>$auth]); return ['updated'=>true];
            }
            if ($action==='/present') {
                if ($q['status']!=='draft') fail(422,'Somente rascunhos são apresentados.'); if ($q['valid_until']<today($c)) fail(422,'Atualize a validade antes de apresentar.');
                query("UPDATE dt_quotes SET status='presented',presented_at=?,portal_visible=?,version=version+1 WHERE tenant_id=? AND id=?",[now(),flag($d,'portal_visible')?1:0,$t,$id]);
                if ($plan && $plan['status']==='draft') { setPlanStatus($c,$plan,'presented','Orçamento apresentado'); $plan['status']='presented'; planSnapshot($c,$plan,'Orçamento nº '.$q['number'].' apresentado'); }
                trail($c,'quote.presented','dt_quote',$id); return ['status'=>'presented'];
            }
            if ($action==='/accept') {
                if ($q['status']==='expired') fail(422,'Orçamento vencido: gere um novo orçamento com valores atualizados.','quote_expired');
                if ($q['status']!=='presented') fail(422,'Somente orçamentos apresentados podem ser aceitos.');
                $ids=array_map('intval',is_array($d['accepted_item_ids']??null)?$d['accepted_item_ids']:array_column($items,'id')); $valid=array_map('intval',array_column($items,'id'));
                foreach ($ids as $x) if (!in_array($x,$valid,true)) fail(422,'Item não pertence ao orçamento.');
                $ids=array_values(array_unique($ids)); if (!$ids) fail(422,'Selecione ao menos um item aceito ou registre a recusa.');
                $name=text($d,'accepted_by_name',2,160); $methodValue=choice($d['acceptance_method']??'',array_keys(ACCEPTANCE_METHODS)); $note=text($d,'acceptance_note',0,500);
                $tot=acceptedTotal($q,$items,$ids); $status=count($ids)===count($items)?'accepted':'partially_accepted';
                foreach ($items as $i) { $ok=in_array((int)$i['id'],$ids,true); query('UPDATE dt_quote_items SET accepted=? WHERE tenant_id=? AND id=?',[$ok?1:0,$t,$i['id']]); if ($ok && $i['plan_item_id']) query("UPDATE dt_plan_items SET status='accepted' WHERE tenant_id=? AND id=? AND status='planned'",[$t,$i['plan_item_id']]); }
                query('UPDATE dt_quotes SET status=?,accepted_total=?,accepted_at=?,accepted_by_name=?,acceptance_method=?,acceptance_note=?,accepted_recorded_by=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,dec($tot['total']),now(),$name,$methodValue,$note,$c['id'],$t,$id]);
                $result=['status'=>$status,'accepted_total'=>dec($tot['total']),'proportional_discount'=>dec($tot['discount'])];
                if ($plan) { if (in_array($plan['status'],['draft','presented'],true)) { setPlanStatus($c,$plan,'accepted','Orçamento nº '.$q['number'].' aceito'); $plan['status']='accepted'; } planSnapshot($c,$plan,'Aceite do orçamento nº '.$q['number']); }
                if (flag($d,'create_receivables') && $tot['total']>0) {
                    if (!can($c,'finance.write')) fail(403,'Sem permissão para gerar cobranças.','forbidden');
                    $first=dateValue($d['first_due']??today($c)); $n=integer($d['installments']??$q['installments'],1,48);
                    $result['receivable_ids']=createReceivables($c,(int)$q['patient_id'],'Orçamento nº '.$q['number'].': '.$q['title'],$tot['total'],0,$n,$first,today($c),null,$id,$plan?(int)$plan['professional_id']:null);
                }
                trail($c,'quote.accepted','dt_quote',$id,['status'=>$status,'items'=>count($ids),'total'=>dec($tot['total']),'method'=>$methodValue]);
                return $result;
            }
            if ($action==='/reject' || $action==='/cancel') {
                $to=$action==='/reject'?'rejected':'canceled'; $reason=text($d,'reason',3,500);
                if ($to==='rejected' && $q['status']!=='presented') fail(422,'Somente orçamentos apresentados podem ser recusados.');
                if ($to==='canceled' && !in_array($q['status'],['draft','presented'],true)) fail(422,'Orçamentos aceitos não são cancelados: cancele os itens no plano, com motivo.');
                query('UPDATE dt_quotes SET status=?,acceptance_note=?,version=version+1 WHERE tenant_id=? AND id=?',[$to,$reason,$t,$id]); trail($c,'quote.'.$to,'dt_quote',$id,['reason'=>$reason]); return ['status'=>$to];
            }
            fail(404,'Operação não encontrada.');
        });
    }
    fail(404,'Operação não encontrada.');
}
