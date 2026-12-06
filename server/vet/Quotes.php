<?php
declare(strict_types=1);
// Orçamentos versionados e preços por unidade. Rascunho -> enviado (revisão congelada) -> aceito / recusado / vencido / cancelado.
// Alterar um orçamento enviado cria nova revisão; as anteriores ficam guardadas. Desconto exige permissão própria e motivo.
// Orçamento aceito NÃO é pagamento: a cobrança é gerada à parte (uma única vez) e o pagamento é registrado no financeiro.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Patients.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const QUOTE_STATUS=['draft'=>'Rascunho','sent'=>'Enviado','accepted'=>'Aceito','rejected'=>'Recusado','expired'=>'Vencido','canceled'=>'Cancelado'];

/** Preço vigente: preço da unidade, se houver, senão o preço base do serviço/produto. */
function priceFor(array $c,string $kind,int $id,?int $unit): int {
    if ($unit && ($p=scalar('SELECT price FROM vt_unit_prices WHERE tenant_id=? AND unit_id=? AND item_kind=? AND item_id=?',[$c['tenant_id'],$unit,$kind,$id]))!==false && $p!==null) return dbCents($p);
    return dbCents($kind==='service'?owned($c,'vt_services',$id,'Serviço')['price']:owned($c,'vt_products',$id,'Produto')['sale_price']);
}
/** Itens recalculados no servidor (valores em centavos; quantidade em milésimos). Preço enviado pelo cliente só vale para itens livres ou quando a pessoa pode autorizar preço. */
function quoteItems(array $c,mixed $items,?int $unit): array {
    if (!is_array($items) || !$items || count($items)>60) fail(422,'Inclua de 1 a 60 itens.'); $out=[];
    foreach (array_values($items) as $i=>$it) {
        if (!is_array($it)) fail(422,'Item inválido.'); $kind=choice($it['item_kind']??'other',['service','product','other']); $ref=$kind==='other'?null:integer($it['item_id']??0);
        $q=qty((string)($it['qty']??'1'),'quantidade'); if ($q<=0) fail(422,'Quantidade inválida.');
        if ($kind==='other') { $desc=text($it,'description',2,200); $price=cents($it['unit_price']??'0','preço'); }
        else { $row=owned($c,$kind==='service'?'vt_services':'vt_products',$ref,$kind==='service'?'Serviço':'Produto'); if (!$row['active']) fail(422,'Item inativo: '.$row['name']);
            if ($kind==='product' && $row['controlled']) fail(422,'Produto sujeito a controle especial não pode ser orçado neste sistema.','controlled_not_supported');
            $desc=text($it,'description',0,200)?:$row['name']; $price=priceFor($c,$kind,$ref,$unit);
            if (($it['unit_price']??'')!=='' && cents($it['unit_price'],'preço')!==$price) { if (!can($c,'discounts.authorize')) fail(403,'Somente quem autoriza descontos altera o preço de tabela.','forbidden'); $price=cents($it['unit_price'],'preço'); } }
        $total=intdiv($price*$q+500,1000);
        $out[]=['item_kind'=>$kind,'item_id'=>$ref,'description'=>$desc,'qty'=>decQty($q),'unit_price'=>dec($price),'total'=>dec($total),'position'=>$i];
    }
    return $out;
}
function quoteData(array $c,array $q): array {
    $q['items']=rows('SELECT item_kind,item_id,description,qty,unit_price,total FROM vt_quote_items WHERE tenant_id=? AND quote_id=? ORDER BY position,id',[$c['tenant_id'],$q['id']]);
    $q['revisions']=rows('SELECT r.revision,r.created_at,u.name actor_name FROM vt_quote_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.quote_id=? ORDER BY r.revision',[$c['tenant_id'],$q['id']]);
    $q['receivable_ids']=array_map('intval',array_column(rows('SELECT id FROM vt_receivables WHERE tenant_id=? AND quote_id=? AND canceled_at IS NULL',[$c['tenant_id'],$q['id']]),'id'));
    return $q;
}
/** Vencimento automático só de orçamentos enviados após a validade (registrado na auditoria). */
function quotesExpire(array $c): void { $n=query("UPDATE vt_quotes SET status='expired',version=version+1 WHERE tenant_id=? AND status='sent' AND valid_until<?",[$c['tenant_id'],today($c)])->rowCount(); if ($n) trail($c,'quote.expired_batch','tenant',$c['tenant_id'],['count'=>$n]); }

function quotesRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Preços por unidade ----------
    if ($route==='prices' && $method==='GET') {
        if (!can($c,'services.manage') && !can($c,'quotes.write')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT p.*,u.name unit_name,CASE p.item_kind WHEN \'service\' THEN (SELECT name FROM vt_services s WHERE s.tenant_id=p.tenant_id AND s.id=p.item_id) ELSE (SELECT name FROM vt_products x WHERE x.tenant_id=p.tenant_id AND x.id=p.item_id) END item_name FROM vt_unit_prices p JOIN vt_units u ON u.tenant_id=p.tenant_id AND u.id=p.unit_id WHERE p.tenant_id=? ORDER BY u.name,item_name',[$t])];
    }
    if ($route==='prices' && $method==='POST') {
        $c=permit('services.manage'); $d=body(); $unit=(int)owned($c,'vt_units',$d['unit_id']??0,'Unidade')['id']; $kind=choice($d['item_kind']??'',['service','product']);
        $item=(int)owned($c,$kind==='service'?'vt_services':'vt_products',$d['item_id']??0,'Item')['id']; $remove=flag($d,'remove'); $price=$remove?0:cents($d['price']??'','preço');
        return write($c,function() use($c,$t,$unit,$kind,$item,$price,$remove) {
            if ($remove) query('DELETE FROM vt_unit_prices WHERE tenant_id=? AND unit_id=? AND item_kind=? AND item_id=?',[$t,$unit,$kind,$item]);
            else query('INSERT INTO vt_unit_prices(tenant_id,unit_id,item_kind,item_id,price,updated_by) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE price=VALUES(price),updated_by=VALUES(updated_by),updated_at=UTC_TIMESTAMP()',[$t,$unit,$kind,$item,dec($price),$c['id']]);
            trail($c,'price.'.($remove?'removed':'set'),'vt_unit',$unit,['kind'=>$kind,'item_id'=>$item,'price'=>dec($price)]); return ['ok'=>true]; });
    }
    if ($route==='prices/quote' && $method==='GET') { if (!can($c,'quotes.write')) fail(403,'Sem permissão.','forbidden'); $kind=choice($_GET['item_kind']??'',['service','product']); return ['price'=>dec(priceFor($c,$kind,integer($_GET['item_id']??0),idOrNull($_GET['unit_id']??null)))]; }
    // ---------- Orçamentos ----------
    if (!can($c,'quotes.write') && !can($c,'finance.read')) fail(403,'Sem permissão.','forbidden');
    if ($route==='quotes' && $method==='GET') {
        write($c,fn()=>quotesExpire($c)); $w='q.tenant_id=?'; $a=[$t];
        if (($_GET['animal_id']??'')!=='') { $w.=' AND q.animal_id=?'; $a[]=integer($_GET['animal_id']); }
        if (($_GET['status']??'')!=='') { $w.=' AND q.status=?'; $a[]=choice($_GET['status'],array_keys(QUOTE_STATUS)); }
        return ['items'=>rows("SELECT q.id,q.title,q.status,q.revision,q.valid_until,q.total,q.created_at,q.animal_id,a.name animal_name,g.name tutor_name FROM vt_quotes q JOIN vt_animals a ON a.tenant_id=q.tenant_id AND a.id=q.animal_id JOIN vt_tutors g ON g.tenant_id=q.tenant_id AND g.id=q.tutor_id WHERE $w ORDER BY q.id DESC LIMIT 300",$a),'statuses'=>QUOTE_STATUS];
    }
    if (preg_match('#^quotes/(\d+)$#',$route,$m) && $method==='GET') { write($c,fn()=>quotesExpire($c)); $q=owned($c,'vt_quotes',$m[1],'Orçamento'); $q=quoteData($c,$q);
        $q['animal_name']=scalar('SELECT name FROM vt_animals WHERE tenant_id=? AND id=?',[$t,$q['animal_id']]); $q['tutor_name']=scalar('SELECT name FROM vt_tutors WHERE tenant_id=? AND id=?',[$t,$q['tutor_id']]); return $q+['statuses'=>QUOTE_STATUS]; }
    if ($route==='quotes' && $method==='POST') {
        $c=permit('quotes.write'); $d=body(); $p=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); if ($p['status']!=='active') fail(422,'Animal não está ativo.');
        $tutor=idOrNull($d['tutor_id']??null)??financialTutor($c,(int)$p['id']); if (!$tutor || !tutorActive($c,(int)$p['id'],$tutor)) fail(422,'Escolha um tutor com vínculo vigente com o animal.');
        $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'vt_units',$unit,'Unidade');
        $valid=dateValue($d['valid_until']??(new \DateTimeImmutable(today($c)))->modify('+15 days')->format('Y-m-d')); if ($valid<today($c)) fail(422,'A validade não pode estar no passado.');
        $items=quoteItems($c,$d['items']??null,$unit); $sub=array_sum(array_map(fn($i)=>dbCents($i['total']),$items));
        $disc=cents($d['discount']??'0','desconto'); $reason=text($d,'discount_reason',0,300);
        if ($disc>0) { if (!can($c,'discounts.authorize')) fail(403,'Você não tem permissão para autorizar descontos.','forbidden'); if (mb_strlen($reason)<5) fail(422,'Informe o motivo do desconto.'); if ($disc>$sub) fail(422,'O desconto não pode passar do subtotal.'); }
        return write($c,function() use($c,$t,$p,$tutor,$unit,$valid,$items,$sub,$disc,$reason,$d) {
            $id=insert('vt_quotes',['tenant_id'=>$t,'animal_id'=>$p['id'],'tutor_id'=>$tutor,'unit_id'=>$unit,'title'=>text($d,'title',2,160),'valid_until'=>$valid,'subtotal'=>dec($sub),'discount'=>dec($disc),'discount_reason'=>$reason,'discount_by'=>$disc>0?$c['id']:null,'total'=>dec($sub-$disc),'notes'=>text($d,'notes',0,1000),'created_by'=>$c['id']]);
            foreach ($items as $i) insert('vt_quote_items',$i+['tenant_id'=>$t,'quote_id'=>$id]);
            trail($c,'quote.created','vt_quote',$id,['total'=>dec($sub-$disc)]); return ['id'=>$id,'total'=>dec($sub-$disc)];
        });
    }
    // Edição só em rascunho, com conferência de versão. Para alterar um orçamento enviado, use "nova revisão".
    if (preg_match('#^quotes/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('quotes.write'); $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $q=lockOwned($c,'vt_quotes',(int)$m[1],'Orçamento'); if ($q['status']!=='draft') fail(422,'Só rascunhos são editados. Para alterar um orçamento enviado, crie nova revisão.');
            if ((int)$q['version']!==integer($d['version']??0)) fail(409,'O orçamento foi alterado. Recarregue.','version_conflict');
            $unit=$q['unit_id']?(int)$q['unit_id']:null; $items=quoteItems($c,$d['items']??null,$unit); $sub=array_sum(array_map(fn($i)=>dbCents($i['total']),$items));
            $disc=cents($d['discount']??'0','desconto'); $reason=text($d,'discount_reason',0,300);
            if ($disc>0) { if (!can($c,'discounts.authorize')) fail(403,'Você não tem permissão para autorizar descontos.','forbidden'); if (mb_strlen($reason)<5) fail(422,'Informe o motivo do desconto.'); if ($disc>$sub) fail(422,'O desconto não pode passar do subtotal.'); }
            $valid=dateValue($d['valid_until']??$q['valid_until']); if ($valid<today($c)) fail(422,'A validade não pode estar no passado.');
            query('DELETE FROM vt_quote_items WHERE tenant_id=? AND quote_id=?',[$t,$q['id']]); foreach ($items as $i) insert('vt_quote_items',$i+['tenant_id'=>$t,'quote_id'=>$q['id']]);
            query('UPDATE vt_quotes SET title=?,valid_until=?,subtotal=?,discount=?,discount_reason=?,discount_by=?,total=?,notes=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[text($d,'title',2,160),$valid,dec($sub),dec($disc),$reason,$disc>0?$c['id']:null,dec($sub-$disc),text($d,'notes',0,1000),now(),$t,$q['id']]);
            trail($c,'quote.updated','vt_quote',(int)$q['id'],['total'=>dec($sub-$disc)]); return ['total'=>dec($sub-$disc)];
        });
    }
    if (preg_match('#^quotes/(\d+)/(send|revise|accept|reject|cancel|charge)$#',$route,$m) && $method==='POST') {
        $d=body(); $op=$m[2]; if ($op==='charge') { if (!can($c,'finance.write')) fail(403,'Sem permissão.','forbidden'); } elseif (!can($c,'quotes.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m,$d,$op) {
            $q=lockOwned($c,'vt_quotes',(int)$m[1],'Orçamento'); quotesExpire($c); $q=row('SELECT * FROM vt_quotes WHERE tenant_id=? AND id=?',[$t,$q['id']]);
            $set=function(string $status,array $extra=[]) use($t,$q) { $cols=['status'=>$status]+$extra; query('UPDATE vt_quotes SET '.implode(',',array_map(fn($k)=>"$k=?",array_keys($cols))).',version=version+1,updated_at=? WHERE tenant_id=? AND id=?',array_merge(array_values($cols),[now(),$t,$q['id']])); };
            if ($op==='send') { if ($q['status']!=='draft') fail(422,'Só rascunhos podem ser enviados.'); if ($q['valid_until']<today($c)) fail(422,'Atualize a validade antes de enviar.');
                insert('vt_quote_revisions',['tenant_id'=>$t,'quote_id'=>$q['id'],'revision'=>$q['revision'],'snapshot_json'=>json(quoteData($c,$q)),'actor_id'=>$c['id']]); $set('sent'); }
            elseif ($op==='revise') { if (!in_array($q['status'],['sent','expired','rejected'],true)) fail(422,'Só orçamentos enviados, vencidos ou recusados recebem nova revisão.'); $set('draft',['revision'=>(int)$q['revision']+1,'accepted_at'=>null]); }
            elseif ($op==='accept') { if ($q['status']!=='sent') fail(422,$q['status']==='expired'?'Orçamento vencido: crie nova revisão.':'Só orçamentos enviados podem ser aceitos.');
                $set('accepted',['accepted_at'=>now(),'acceptance_method'=>choice($d['method']??'',['presencial','assinatura_fisica','whatsapp','email','telefone']),'acceptance_note'=>text($d,'note',0,300),'accepted_recorded_by'=>$c['id']]); }
            elseif ($op==='reject' || $op==='cancel') { if (in_array($q['status'],['accepted','canceled'],true) && $op==='reject') fail(422,'Orçamento já encerrado.'); if ($q['status']==='canceled') return ['already'=>true];
                $set($op==='reject'?'rejected':'canceled',['closed_reason'=>text($d,'reason',3,300)]); }
            elseif ($op==='charge') { if ($q['status']!=='accepted') fail(422,'Só orçamentos aceitos geram cobrança.');
                if (scalar('SELECT 1 FROM vt_receivables WHERE tenant_id=? AND quote_id=? AND canceled_at IS NULL',[$t,$q['id']])) fail(409,'Este orçamento já gerou cobrança.');
                $due=dateValue($d['due_date']??today($c)); $ids=createReceivables($c,(int)$q['animal_id'],'Orçamento #'.$q['id'].' (rev. '.$q['revision'].'): '.mb_substr($q['title'],0,120),dbCents($q['subtotal']),dbCents($q['discount']),integer($d['installments']??1,1,24),$due,today($c),null,null,null,$q['discount_reason'],(int)$q['id']);
                trail($c,'quote.charged','vt_quote',(int)$q['id'],['receivables'=>$ids]); return ['receivable_ids'=>$ids]; }
            trail($c,'quote.'.$op,'vt_quote',(int)$q['id']); return ['status'=>row('SELECT status FROM vt_quotes WHERE tenant_id=? AND id=?',[$t,$q['id']])['status']];
        });
    }
    fail(404,'Operação não encontrada.');
}
