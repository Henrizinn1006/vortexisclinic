<?php
declare(strict_types=1);
// Estoque por unidade e lote: entradas, saídas, transferências, ajustes justificados, validade e mínimo.
// Saldo = tabela de saldos atualizada na mesma transação do movimento (com trava do tenant e FOR UPDATE do saldo).
// Política de saldo negativo configurável (padrão: proibido). Movimentos não são apagados; correção = ajuste.
namespace VC\MG;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

function lotValue(array $d,array $item): string {
    $lot=trim((string)($d['lot']??'')); if ($item['tracks_lots'] && $lot==='') fail(422,'Este item exige lote.','validation',['lot'=>'Obrigatório.']);
    if (!$item['tracks_lots']) $lot=''; if (mb_strlen($lot)>40 || ($lot!=='' && !preg_match('/^[\p{L}\p{N} ._\/-]+$/u',$lot))) fail(422,'Lote inválido.'); return $lot;
}
/** Aplica um movimento ao saldo (bloqueando a linha). Retorna o novo saldo em milésimos. */
function moveBalance(array $c,int $item,int $unit,string $lot,int $deltaMilli,?string $expires=null): int {
    $t=$c['tenant_id'];
    $b=row('SELECT qty,expires_on FROM mg_inventory_balances WHERE tenant_id=? AND item_id=? AND unit_id=? AND lot=? FOR UPDATE',[$t,$item,$unit,$lot]);
    $new=($b?dbQty($b['qty']):0)+$deltaMilli;
    if ($new<0 && !tenantSettings($t)['allow_negative_stock']) fail(409,'Saldo insuficiente nesta unidade'.($lot!==''?" (lote $lot)":'').'. Disponível: '.str_replace('.',',',rtrim(rtrim(decQty($b?dbQty($b['qty']):0),'0'),',.')).'.','insufficient_stock');
    if ($b) query('UPDATE mg_inventory_balances SET qty=?,expires_on=COALESCE(?,expires_on) WHERE tenant_id=? AND item_id=? AND unit_id=? AND lot=?',[decQty($new),$expires,$t,$item,$unit,$lot]);
    else query('INSERT INTO mg_inventory_balances(tenant_id,item_id,unit_id,lot,expires_on,qty) VALUES (?,?,?,?,?,?)',[$t,$item,$unit,$lot,$expires,decQty($new)]);
    return $new;
}
function movement(array $c,array $row): int { return insert('mg_stock_movements',['tenant_id'=>$c['tenant_id'],'actor_id'=>$c['id']]+$row); }
/** Idempotência por chave do cliente: mesma chave devolve o movimento já registrado. */
function replayed(array $c,?string $key): ?array { if (!$key) return null; $id=scalar('SELECT id FROM mg_stock_movements WHERE tenant_id=? AND idempotency_key=?',[$c['tenant_id'],$key]); return $id?['id'=>(int)$id,'replayed'=>true]:null; }
function stockAlerts(array $c,?int $unit=null): array {
    $t=$c['tenant_id']; [$uw,$ua]=unitScope($c,'b.unit_id'); $u=$unit?' AND b.unit_id=?':''; $ux=$unit?[$unit]:[];
    $low=rows("SELECT i.id item_id,i.name,i.sku,i.measure_unit,i.min_qty,b.unit_id,un.name unit_name,SUM(b.qty) qty FROM mg_inventory_items i JOIN mg_inventory_balances b ON b.tenant_id=i.tenant_id AND b.item_id=i.id JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id
        WHERE i.tenant_id=? AND i.active=1 AND i.min_qty>0 AND $uw$u GROUP BY i.id,b.unit_id HAVING SUM(b.qty)<i.min_qty ORDER BY i.name",array_merge([$t],$ua,$ux));
    $exp=rows("SELECT i.id item_id,i.name,i.sku,b.unit_id,un.name unit_name,b.lot,b.expires_on,b.qty FROM mg_inventory_balances b JOIN mg_inventory_items i ON i.tenant_id=b.tenant_id AND i.id=b.item_id JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id
        WHERE b.tenant_id=? AND b.qty>0 AND b.expires_on IS NOT NULL AND b.expires_on<=? AND $uw$u ORDER BY b.expires_on",array_merge([$t,(new \DateTimeImmutable(today($c)))->modify('+30 days')->format('Y-m-d')],$ua,$ux));
    $neg=rows("SELECT i.name,b.unit_id,un.name unit_name,b.lot,b.qty FROM mg_inventory_balances b JOIN mg_inventory_items i ON i.tenant_id=b.tenant_id AND i.id=b.item_id JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id WHERE b.tenant_id=? AND b.qty<0 AND $uw$u",array_merge([$t],$ua,$ux));
    return ['low'=>$low,'expiring'=>array_map(fn($r)=>$r+['expired'=>$r['expires_on']<today($c)],$exp),'negative'=>$neg];
}

function stockRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id']; $get=$method==='GET';
    if (!can($c,'stock.read')) fail(403,'Sem permissão.','forbidden');
    $need=function() use($c) { if (!can($c,'stock.write')) fail(403,'Você não tem permissão para movimentar estoque.','forbidden'); };
    if ($route==='stock' && $get) {
        $unit=($_GET['unit_id']??'')!==''?assertUnit($c,$_GET['unit_id']):null; [$uw,$ua]=unitScope($c,'b.unit_id'); $u=$unit?' AND b.unit_id=?':''; $ux=$unit?[$unit]:[];
        $items=rows('SELECT i.*,s.name supplier_name FROM mg_inventory_items i LEFT JOIN mg_suppliers s ON s.tenant_id=i.tenant_id AND s.id=i.supplier_id WHERE i.tenant_id=? ORDER BY i.active DESC,i.name',[$t]);
        $bal=rows("SELECT b.*,un.name unit_name FROM mg_inventory_balances b JOIN mg_units un ON un.tenant_id=b.tenant_id AND un.id=b.unit_id WHERE b.tenant_id=? AND $uw$u AND b.qty<>0 ORDER BY b.expires_on IS NULL,b.expires_on",array_merge([$t],$ua,$ux));
        $by=[]; foreach ($bal as $b) $by[$b['item_id']][]=$b;
        foreach ($items as &$i) { $i['balances']=$by[$i['id']]??[]; $i['total']=decQty(array_sum(array_map(fn($b)=>dbQty($b['qty']),$i['balances']))); } unset($i);
        return ['items'=>$items,'alerts'=>stockAlerts($c,$unit),'allow_negative'=>(bool)tenantSettings($t)['allow_negative_stock']];
    }
    if ($route==='stock/items' && $method==='POST') {
        $need(); $d=body(); $id=idOrNull($d['id']??null); $sup=idOrNull($d['supplier_id']??null); if ($sup) owned($c,'mg_suppliers',$sup,'Fornecedor');
        $sku=strtoupper(text($d,'sku',1,40)); if (!preg_match('/^[A-Z0-9._-]+$/',$sku)) fail(422,'Código inválido.','validation',['sku'=>'Use letras, números, ponto, hífen.']);
        $row=['sku'=>$sku,'name'=>text($d,'name',2,160),'measure_unit'=>text($d,'measure_unit',1,20),'min_qty'=>decQty(qty($d['min_qty']??0,'estoque mínimo')),'supplier_id'=>$sup,'active'=>array_key_exists('active',$d)?(flag($d,'active')?1:0):1];
        return write($c,function() use($c,$t,$id,$row,$d) {
            if (scalar('SELECT 1 FROM mg_inventory_items WHERE tenant_id=? AND sku=?'.($id?' AND id<>?':''),$id?[$t,$row['sku'],$id]:[$t,$row['sku']])) fail(409,'Código já usado.');
            if ($id) { $old=lockOwned($c,'mg_inventory_items',$id,'Item'); if (array_key_exists('tracks_lots',$d) && (bool)$old['tracks_lots']!==flag($d,'tracks_lots') && scalar('SELECT 1 FROM mg_stock_movements WHERE tenant_id=? AND item_id=?',[$t,$id])) fail(422,'Não é possível mudar o controle por lote depois de movimentar o item.');
                $row['tracks_lots']=array_key_exists('tracks_lots',$d)?(flag($d,'tracks_lots')?1:0):(int)$old['tracks_lots']; $set=implode(',',array_map(fn($k)=>"$k=?",array_keys($row))); query("UPDATE mg_inventory_items SET $set WHERE tenant_id=? AND id=?",array_merge(array_values($row),[$t,$id])); }
            else $id=insert('mg_inventory_items',['tenant_id'=>$t,'tracks_lots'=>flag($d,'tracks_lots')?1:0]+$row);
            trail($c,'stock.item_saved','mg_inventory_item',$id); return ['id'=>$id]; });
    }
    // Entrada / saída / ajuste (ajuste exige justificativa; pode ser positivo ou negativo).
    if (preg_match('#^stock/(in|out|adjust)$#',$route,$m) && $method==='POST') {
        $need(); $d=body(); $kind=$m[1]; $item=owned($c,'mg_inventory_items',$d['item_id']??0,'Item'); if (!$item['active']) fail(422,'Item inativo.');
        $unit=assertUnit($c,$d['unit_id']??0); $lot=lotValue($d,$item); $q=qty($d['qty']??0,'quantidade',$kind==='adjust'); if ($q===0) fail(422,'Quantidade não pode ser zero.');
        $reason=$kind==='adjust'?text($d,'reason',5,300):text($d,'reason',0,300); $expires=$kind==='in' && ($d['expires_on']??'')!==''?dateValue($d['expires_on']):null;
        if ($kind==='in' && $item['tracks_lots'] && !$expires) fail(422,'Informe a validade do lote.','validation',['expires_on'=>'Obrigatório.']);
        $cost=$kind==='in' && ($d['unit_cost']??'')!==''?dec(cents($d['unit_cost'],'custo unitário')):null; $key=($d['idempotency_key']??'')!==''?text($d,'idempotency_key',8,80):null;
        return write($c,function() use($c,$kind,$item,$unit,$lot,$q,$reason,$expires,$cost,$key,$d) {
            if ($r=replayed($c,$key)) return $r;
            $delta=$kind==='out'?-$q:$q; $bal=moveBalance($c,(int)$item['id'],$unit,$lot,$delta,$expires);
            $id=movement($c,['item_id'=>$item['id'],'unit_id'=>$unit,'lot'=>$lot,'kind'=>$kind,'qty'=>decQty($delta),'unit_cost'=>$cost,'reason'=>$reason,'origin'=>text($d,'origin',0,120),'idempotency_key'=>$key]);
            trail($c,'stock.'.$kind,'mg_stock_movement',$id,['item_id'=>(int)$item['id'],'unit_id'=>$unit,'qty'=>decQty($delta)]); return ['id'=>$id,'balance'=>decQty($bal),'replayed'=>false]; });
    }
    // Transferência entre unidades: saída e entrada na mesma transação, com chave de ligação.
    if ($route==='stock/transfer' && $method==='POST') {
        $need(); $d=body(); $item=owned($c,'mg_inventory_items',$d['item_id']??0,'Item'); $from=assertUnit($c,$d['from_unit_id']??0); $to=assertUnit($c,$d['to_unit_id']??0);
        if ($from===$to) fail(422,'Escolha unidades diferentes.'); $lot=lotValue($d,$item); $q=qty($d['qty']??0); if ($q<=0) fail(422,'Quantidade inválida.'); $key=($d['idempotency_key']??'')!==''?text($d,'idempotency_key',8,80):null;
        return write($c,function() use($c,$t,$item,$from,$to,$lot,$q,$key,$d) {
            if ($r=replayed($c,$key)) return $r;
            $exp=scalar('SELECT expires_on FROM mg_inventory_balances WHERE tenant_id=? AND item_id=? AND unit_id=? AND lot=?',[$t,$item['id'],$from,$lot]);
            // Transferência nunca deixa a origem negativa, mesmo com a política permissiva.
            $b=row('SELECT qty FROM mg_inventory_balances WHERE tenant_id=? AND item_id=? AND unit_id=? AND lot=? FOR UPDATE',[$t,$item['id'],$from,$lot]); if (!$b || dbQty($b['qty'])<$q) fail(409,'Saldo insuficiente na unidade de origem.','insufficient_stock');
            moveBalance($c,(int)$item['id'],$from,$lot,-$q); moveBalance($c,(int)$item['id'],$to,$lot,$q,$exp?:null); $tk=uid(); $reason=text($d,'reason',0,300);
            $a=movement($c,['item_id'=>$item['id'],'unit_id'=>$from,'lot'=>$lot,'kind'=>'transfer_out','qty'=>decQty(-$q),'reason'=>$reason,'transfer_key'=>$tk,'idempotency_key'=>$key]);
            movement($c,['item_id'=>$item['id'],'unit_id'=>$to,'lot'=>$lot,'kind'=>'transfer_in','qty'=>decQty($q),'reason'=>$reason,'transfer_key'=>$tk]);
            trail($c,'stock.transfer','mg_stock_movement',$a,['item_id'=>(int)$item['id'],'from'=>$from,'to'=>$to,'qty'=>decQty($q)]); return ['id'=>$a,'transfer_key'=>$tk,'replayed'=>false]; });
    }
    if ($route==='stock/movements' && $get) {
        [$from,$to]=period($c,$_GET,400); [$a,$b]=dayBounds($c,$from,$to); [$uw,$ua]=unitScope($c,'m.unit_id'); $w="m.tenant_id=? AND m.created_at>=? AND m.created_at<? AND $uw"; $args=array_merge([$t,$a,$b],$ua);
        foreach (['item_id','unit_id'] as $k) if (($_GET[$k]??'')!=='') { $w.=" AND m.$k=?"; $args[]=integer($_GET[$k]); }
        return ['items'=>rows("SELECT m.*,i.name item_name,i.measure_unit,un.name unit_name,u.name actor_name FROM mg_stock_movements m JOIN mg_inventory_items i ON i.tenant_id=m.tenant_id AND i.id=m.item_id JOIN mg_units un ON un.tenant_id=m.tenant_id AND un.id=m.unit_id JOIN users u ON u.id=m.actor_id WHERE $w ORDER BY m.id DESC LIMIT 1000",$args)];
    }
    fail(404,'Operação não encontrada.');
}
