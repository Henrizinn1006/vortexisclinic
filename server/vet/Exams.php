<?php
declare(strict_types=1);
// Exames: pedido (descrição, data, veterinário solicitante, estado, observações) e resultado registrado manualmente com valor, unidade e
// referência informados pelo laboratório. A interpretação do veterinário fica separada do resultado informado. Laudos em PDF ou imagem
// vão como anexo (Documents.php). Nada é interpretado automaticamente. Integração com laboratório: fora do MVP.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const EXAM_STATUSES=['requested'=>'Solicitado','collected'=>'Coletado / realizado','resulted'=>'Resultado registrado','canceled'=>'Cancelado'];
function orderPurpose(int $t,int $id,int $v): string { return "$t:vt_exam_order:$id:$v"; }
function resultPurpose(int $t,int $id,int $v): string { return "$t:vt_exam_result:$id:$v"; }
function interpretationPurpose(int $t,int $id): string { return "$t:vt_exam_interpretation:$id"; }

function resultItems(mixed $items): array {
    if (!is_array($items) || !$items || count($items)>60) fail(422,'Informe de 1 a 60 itens do resultado.'); $out=[];
    foreach ($items as $i) {
        if (!is_array($i)) fail(422,'Item inválido.'); $v=text($i,'value',1,60); $unit=text($i,'unit',0,30);
        if (preg_match('/^-?\d+([.,]\d+)?$/',$v) && $unit==='') fail(422,'Valor numérico exige a unidade informada pelo laboratório: '.text($i,'analyte',1,120),'validation',['unit'=>'Obrigatória.']);
        $out[]=['analyte'=>text($i,'analyte',1,120),'value'=>$v,'unit'=>$unit,'reference'=>text($i,'reference',0,160),'lab_flag'=>text($i,'lab_flag',0,40)];
    }
    return $out;
}
function orderRow(array $c,array $o): array { return ['id'=>(int)$o['id'],'animal_id'=>(int)$o['animal_id'],'requested_on'=>$o['requested_on'],'status'=>$o['status'],'version'=>(int)$o['version'],'encounter_id'=>$o['encounter_id']?(int)$o['encounter_id']:null,'cancel_reason'=>$o['cancel_reason'],
    'professional_name'=>$o['professional_name']??null]+json_decode(decrypt($o['encrypted_payload'],orderPurpose($c['tenant_id'],(int)$o['id'],(int)$o['version'])),true); }
function resultRow(array $c,array $r): array {
    $t=$c['tenant_id']; $x=['id'=>(int)$r['id'],'order_id'=>$r['order_id']?(int)$r['order_id']:null,'animal_id'=>(int)$r['animal_id'],'reported_on'=>$r['reported_on'],'status'=>$r['status'],'version'=>(int)$r['version'],'recorded_by'=>$r['author']??null,'finalized_at'=>$r['finalized_at']]
        +json_decode(decrypt($r['encrypted_payload'],resultPurpose($t,(int)$r['id'],(int)$r['version'])),true);
    $x['interpretation']=$r['encrypted_interpretation']?['text'=>decrypt($r['encrypted_interpretation'],interpretationPurpose($t,(int)$r['id'])),'by'=>scalar('SELECT name FROM users WHERE id=?',[$r['interpreted_by']]),'at'=>$r['interpreted_at']]:null;
    return $x;
}
function examsHtml(array $c,int $pid,string $from,string $to): string {
    $t=$c['tenant_id']; $h='';
    foreach (rows("SELECT o.*,u.name professional_name FROM vt_exam_orders o JOIN users u ON u.id=o.professional_id WHERE o.tenant_id=? AND o.animal_id=? AND o.requested_on BETWEEN ? AND ? ORDER BY o.requested_on",[$t,$pid,$from,$to]) as $o) {
        $x=orderRow($c,$o); $h.='<h2>Pedido de exame · '.esc(brDate($o['requested_on'])).'</h2><p class="muted">'.esc($o['professional_name']).' · '.esc(EXAM_STATUSES[$o['status']]).'</p><p>'.nl2br(esc($x['description'])).'</p>';
    }
    foreach (rows("SELECT r.*,u.name author FROM vt_exam_results r JOIN users u ON u.id=r.recorded_by WHERE r.tenant_id=? AND r.animal_id=? AND r.status='final' AND r.reported_on BETWEEN ? AND ? ORDER BY r.reported_on",[$t,$pid,$from,$to]) as $r) {
        $x=resultRow($c,$r); $h.='<h2>Resultado informado · '.esc(brDate($r['reported_on'])).'</h2><p class="muted">Laboratório: '.esc($x['lab']).' · registrado por '.esc($r['author']).'</p><table><tr><th>Item</th><th>Valor</th><th>Referência (laboratório)</th></tr>';
        foreach ($x['items'] as $i) $h.='<tr><td>'.esc($i['analyte']).'</td><td>'.esc(trim($i['value'].' '.$i['unit'])).($i['lab_flag']?' ('.esc($i['lab_flag']).')':'').'</td><td>'.esc($i['reference']).'</td></tr>';
        $h.='</table>'.($x['interpretation']?'<p><strong>Interpretação veterinária</strong> ('.esc($x['interpretation']['by']).'): '.nl2br(esc($x['interpretation']['text'])).'</p>':'');
    }
    return $h;
}

function examsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='exams' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p);
        return ['orders'=>array_map(fn($o)=>orderRow($c,$o),rows('SELECT o.*,u.name professional_name FROM vt_exam_orders o JOIN users u ON u.id=o.professional_id WHERE o.tenant_id=? AND o.animal_id=? ORDER BY o.requested_on DESC,o.id DESC',[$t,$p])),
            'results'=>array_map(fn($r)=>resultRow($c,$r),rows('SELECT r.*,u.name author FROM vt_exam_results r JOIN users u ON u.id=r.recorded_by WHERE r.tenant_id=? AND r.animal_id=? ORDER BY r.reported_on DESC,r.id DESC',[$t,$p])),
            'statuses'=>EXAM_STATUSES,'note'=>'Resultados são transcritos do laudo do laboratório. A interpretação é do veterinário e fica separada.'];
    }
    // Lista de pedidos pendentes do veterinário (painel): só metadados, sem descrição clínica.
    if ($route==='exams/pending' && $method==='GET') {
        if (!$c['is_professional'] || !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden'); if (!$c['mfa_ok']) fail(428,'Confirme o segundo fator.','mfa_required');
        return ['items'=>rows("SELECT o.id,o.animal_id,p.name animal_name,o.requested_on,o.status FROM vt_exam_orders o JOIN vt_animals p ON p.tenant_id=o.tenant_id AND p.id=o.animal_id WHERE o.tenant_id=? AND o.professional_id=? AND o.status IN ('requested','collected') ORDER BY o.requested_on LIMIT 200",[$t,$c['id']])];
    }
    if ($route==='exams/orders' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.write');
        $x=['description'=>text($d,'description',3,4000),'notes'=>text($d,'notes',0,2000),'urgency'=>choice($d['urgency']??'routine',['routine','urgent'])];
        $on=dateValue($d['requested_on']??today($c)); $enc=idOrNull($d['encounter_id']??null); if ($enc && (int)owned($c,'vt_encounters',$enc,'Atendimento')['animal_id']!==$p) fail(422,'O atendimento é de outro animal.');
        return write($c,function() use($c,$t,$p,$x,$on,$enc) { $id=insert('vt_exam_orders',['tenant_id'=>$t,'animal_id'=>$p,'professional_id'=>$c['id'],'encounter_id'=>$enc,'requested_on'=>$on,'encrypted_payload'=>'pending']);
            query('UPDATE vt_exam_orders SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),orderPurpose($t,$id,1)),$t,$id]); trail($c,'exam.ordered','vt_exam_order',$id,['animal_id'=>$p]); return ['id'=>$id]; });
    }
    if (preg_match('#^exams/orders/(\d+)/(collected|cancel)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $o=lockOwned($c,'vt_exam_orders',(int)$m[1],'Pedido'); clinicalAccess($c,(int)$o['animal_id'],'clinical.write');
            if (in_array($o['status'],['resulted','canceled'],true)) fail(422,'Pedido já encerrado.');
            if ($m[2]==='cancel') { $reason=text($d,'reason',3,300); query("UPDATE vt_exam_orders SET status='canceled',cancel_reason=?,updated_at=? WHERE tenant_id=? AND id=?",[$reason,now(),$t,$o['id']]); }
            else query("UPDATE vt_exam_orders SET status='collected',updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$o['id']]);
            trail($c,'exam.order_'.$m[2],'vt_exam_order',(int)$o['id']); return ['status'=>$m[2]==='cancel'?'canceled':'collected'];
        });
    }
    // Resultado: rascunho -> final. Depois de final, correção só por adendo. Pedido vinculado passa a "resultado registrado".
    if ($route==='exams/results' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.write');
        $order=idOrNull($d['order_id']??null); if ($order) { $o=owned($c,'vt_exam_orders',$order,'Pedido'); if ((int)$o['animal_id']!==$p) fail(422,'O pedido é de outro animal.'); if ($o['status']==='canceled') fail(422,'Pedido cancelado.'); }
        $x=['lab'=>text($d,'lab',2,160),'items'=>resultItems($d['items']??null),'notes'=>text($d,'notes',0,2000),'source'=>'Laudo do laboratório (transcrição manual)'];
        $on=dateValue($d['reported_on']??today($c)); if ($on>today($c)) fail(422,'A data do laudo não pode estar no futuro.'); $final=flag($d,'finalize');
        return write($c,function() use($c,$t,$p,$order,$x,$on,$final) {
            $id=insert('vt_exam_results',['tenant_id'=>$t,'animal_id'=>$p,'order_id'=>$order,'reported_on'=>$on,'encrypted_payload'=>'pending','recorded_by'=>$c['id']]);
            $cipher=encrypt(json($x),resultPurpose($t,$id,1)); query('UPDATE vt_exam_results SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'exam_result',$id,1,$cipher,'Finalização'); query("UPDATE vt_exam_results SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            if ($order) query("UPDATE vt_exam_orders SET status='resulted',updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$order]);
            trail($c,'exam.result_recorded','vt_exam_result',$id,['order_id'=>$order,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^exams/results/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $fin=($m[2]??'')==='/finalize';
        return write($c,function() use($c,$t,$m,$d,$fin) {
            $r=lockOwned($c,'vt_exam_results',(int)$m[1],'Resultado'); clinicalAccess($c,(int)$r['animal_id'],'clinical.write');
            if ((int)$r['recorded_by']!==$c['id']) fail(403,'Somente quem registrou altera o rascunho.','forbidden');
            if ($r['status']==='final') { if ($fin) return ['already'=>true]; fail(422,'Resultado finalizado: use um adendo.'); }
            $x=array_key_exists('items',$d)?['lab'=>text($d,'lab',2,160),'items'=>resultItems($d['items']),'notes'=>text($d,'notes',0,2000),'source'=>'Laudo do laboratório (transcrição manual)']:json_decode(decrypt($r['encrypted_payload'],resultPurpose($t,(int)$r['id'],(int)$r['version'])),true);
            $cipher=encrypt(json($x),resultPurpose($t,(int)$r['id'],(int)$r['version'])); query('UPDATE vt_exam_results SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,now(),$t,$r['id']]);
            if ($fin) { revisionSave($c,'exam_result',(int)$r['id'],(int)$r['version'],$cipher,'Finalização'); query("UPDATE vt_exam_results SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$r['id']]); }
            trail($c,$fin?'exam.result_finalized':'exam.result_saved','vt_exam_result',(int)$r['id']); return ['status'=>$fin?'final':'draft'];
        });
    }
    // Interpretação veterinária: separada do resultado; só veterinários com relação assistencial; versões anteriores preservadas.
    if (preg_match('#^exams/results/(\d+)/interpretation$#',$route,$m) && $method==='POST') {
        $txt=text(body(),'text',3,4000);
        return write($c,function() use($c,$t,$m,$txt) {
            $r=lockOwned($c,'vt_exam_results',(int)$m[1],'Resultado'); clinicalAccess($c,(int)$r['animal_id'],'clinical.write');
            if ($r['encrypted_interpretation']) revisionSave($c,'exam_result',(int)$r['id'],1000000+(int)scalar('SELECT COUNT(*) FROM vt_revisions WHERE tenant_id=? AND entity=\'exam_result\' AND entity_id=? AND version>=1000000',[$t,$r['id']]),$r['encrypted_interpretation'],'Interpretação anterior');
            query('UPDATE vt_exam_results SET encrypted_interpretation=?,interpreted_by=?,interpreted_at=? WHERE tenant_id=? AND id=?',[encrypt($txt,interpretationPurpose($t,(int)$r['id'])),$c['id'],now(),$t,$r['id']]);
            trail($c,'exam.interpreted','vt_exam_result',(int)$r['id']); return ['saved'=>true];
        });
    }
    if (preg_match('#^exams/results/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $r=owned($c,'vt_exam_results',$m[1],'Resultado'); clinicalAccess($c,(int)$r['animal_id'],'clinical.write'); if ($r['status']!=='final') fail(422,'Rascunhos são editados diretamente.');
        return write($c,fn()=>['id'=>addendumAdd($c,'exam_result',(int)$r['id'],$d)]);
    }
    fail(404,'Operação não encontrada.');
}
