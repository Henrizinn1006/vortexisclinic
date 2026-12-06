<?php
declare(strict_types=1);
// Estoque odontológico: itens, unidades de medida, lotes com validade, local, fornecedor, estoque mínimo, entradas, consumo por atendimento ou procedimento,
// ajustes e descartes com motivo. Saldo negativo é bloqueado, salvo política explícita do gestor (configuração + autorização na própria movimentação), auditada.
// Quantidades em milésimos (DECIMAL 12,3) para evitar arredondamento de ponto flutuante.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

function qtyOrZero(mixed $v,string $label): int { return ($v===null || $v==='' || $v==='0' || $v===0)?0:qty(is_float($v)?(string)$v:$v,$label); }
const MOVEMENT_KINDS=['in'=>'Entrada','consume'=>'Consumo','adjust'=>'Ajuste de inventário','discard'=>'Descarte/perda'];

function lotRows(array $c,int $item): array { return rows('SELECT id,lot_code,expires_on,quantity FROM dt_lots WHERE tenant_id=? AND item_id=? ORDER BY expires_on IS NULL,expires_on,id',[$c['tenant_id'],$item]); }
function inventoryRow(array $c,array $i): array {
    $today=today($c); $lots=lotRows($c,(int)$i['id']); $warn=(new \DateTimeImmutable($today))->modify('+'.tenantSettings($c['tenant_id'])['alert_days_expiry'].' days')->format('Y-m-d');
    return $i+['lots'=>$lots,'below_min'=>dbQty($i['quantity'])<dbQty($i['min_quantity']),'expired_lots'=>count(array_filter($lots,fn($l)=>$l['expires_on'] && $l['expires_on']<$today && dbQty($l['quantity'])>0)),
        'expiring_lots'=>count(array_filter($lots,fn($l)=>$l['expires_on'] && $l['expires_on']>=$today && $l['expires_on']<=$warn && dbQty($l['quantity'])>0))];
}
/** Movimenta saldo do item e do lote sob trava. $delta em milésimos (negativo = saída). */
function applyMovement(array $c,array $item,?array $lot,string $kind,int $delta,string $reason,?int $appointment,?int $planItem,?string $key,bool $authorizeNegative,int $unitCost=0): int {
    $t=$c['tenant_id']; $new=dbQty($item['quantity'])+$delta; $negative=false;
    if ($lot) { if (dbQty($lot['quantity'])+$delta<0) fail(409,'O lote '.$lot['lot_code'].' tem apenas '.str_replace('.',',',rtrim(rtrim($lot['quantity'],'0'),'.')).' '.$item['unit'].'.','insufficient_stock'); }
    if ($new<0) {
        $policy=(bool)tenantSettings($t)['allow_negative_stock'];
        if (!$policy || !$authorizeNegative || !can($c,'inventory.manage')) fail(409,'Saldo insuficiente de '.$item['name'].' (disponível: '.str_replace('.',',',rtrim(rtrim($item['quantity'],'0'),'.')).' '.$item['unit'].'). Saldo negativo só com política do gestor e autorização explícita.','insufficient_stock');
        $negative=true;
    }
    $id=insert('dt_stock_movements',['tenant_id'=>$t,'item_id'=>$item['id'],'lot_id'=>$lot?(int)$lot['id']:null,'kind'=>$kind,'quantity'=>decQty($delta),'unit_cost'=>dec($unitCost),'reason'=>$reason,'appointment_id'=>$appointment,'plan_item_id'=>$planItem,'consume_key'=>$key,'negative_authorized'=>$negative?1:0,'actor_id'=>$c['id']]);
    query('UPDATE dt_inventory_items SET quantity=?,version=version+1 WHERE tenant_id=? AND id=?',[decQty($new),$t,$item['id']]);
    if ($lot) query('UPDATE dt_lots SET quantity=? WHERE tenant_id=? AND id=?',[decQty(dbQty($lot['quantity'])+$delta),$t,$lot['id']]);
    trail($c,'stock.'.$kind,'dt_inventory_item',(int)$item['id'],['movement_id'=>$id,'quantity'=>decQty($delta),'lot_id'=>$lot?(int)$lot['id']:null,'negative_authorized'=>$negative]);
    return $id;
}
/**
 * Consumo idempotente: a mesma chave (ex.: execução do item do plano + material + lote) nunca baixa duas vezes.
 * Sem lote informado, usa o lote válido de vencimento mais próximo (FEFO). Lote vencido não é consumido.
 */
function stockConsume(array $c,array $d,string $key,?int $appointment,?int $planItem,string $reason): array {
    $t=$c['tenant_id']; if (!can($c,'inventory.write')) fail(403,'Sem permissão para baixar materiais do estoque.','forbidden');
    $key=mb_substr($key,0,80);
    if ($prev=row('SELECT id,quantity FROM dt_stock_movements WHERE tenant_id=? AND consume_key=?',[$t,$key])) return ['id'=>(int)$prev['id'],'duplicate'=>true];
    $item=lockOwned($c,'dt_inventory_items',integer($d['item_id']??0),'Item de estoque'); if (!$item['active']) fail(422,'Item de estoque inativo.');
    $amount=qty($d['quantity']??'','quantidade'); if ($amount<=0) fail(422,'Informe a quantidade consumida.');
    $lot=null; $today=today($c);
    if (idOrNull($d['lot_id']??null)) { $lot=lockOwned($c,'dt_lots',(int)$d['lot_id'],'Lote'); if ((int)$lot['item_id']!==(int)$item['id']) fail(422,'O lote é de outro item.'); }
    else $lot=row('SELECT * FROM dt_lots WHERE tenant_id=? AND item_id=? AND quantity>0 AND (expires_on IS NULL OR expires_on>=?) ORDER BY expires_on IS NULL,expires_on,id LIMIT 1 FOR UPDATE',[$t,$item['id'],$today]);
    if ($lot && $lot['expires_on'] && $lot['expires_on']<$today) fail(422,'O lote '.$lot['lot_code'].' está vencido desde '.brDate($lot['expires_on']).'. Registre o descarte.','expired_lot');
    $id=applyMovement($c,$item,$lot,'consume',-$amount,text($d,'reason',0,300)?:$reason,$appointment,$planItem,$key,flag($d,'authorize_negative'),dbCents($item['unit_cost']));
    return ['id'=>$id,'duplicate'=>false];
}
function inventoryRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='inventory/items' && $method==='GET') {
        if (!can($c,'inventory.read')) fail(403,'Sem permissão para o estoque.','forbidden');
        $where='i.tenant_id=?'; $args=[$t]; $q=text($_GET,'q',0,100); if ($q!=='') { $where.=' AND (i.name LIKE ? OR i.category LIKE ?)'; array_push($args,"%$q%","%$q%"); }
        if (($_GET['active']??'')==='1') $where.=' AND i.active=1';
        $items=array_map(fn($i)=>inventoryRow($c,$i),rows("SELECT i.*,s.name supplier_name,u.name unit_name FROM dt_inventory_items i LEFT JOIN dt_suppliers s ON s.tenant_id=i.tenant_id AND s.id=i.supplier_id LEFT JOIN dt_units u ON u.tenant_id=i.tenant_id AND u.id=i.unit_id WHERE $where ORDER BY i.active DESC,i.category,i.name LIMIT 1000",$args));
        if (($_GET['alerts']??'')==='1') $items=array_values(array_filter($items,fn($i)=>$i['below_min'] || $i['expired_lots'] || $i['expiring_lots']));
        return ['items'=>$items,'kinds'=>MOVEMENT_KINDS,'allow_negative'=>(bool)tenantSettings($t)['allow_negative_stock']];
    }
    if (($route==='inventory/items' || preg_match('#^inventory/items/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'inventory.manage')) fail(403,'Somente quem gerencia o estoque cadastra itens.','forbidden'); $d=body();
        $unit=idOrNull($d['unit_id']??null); if ($unit) owned($c,'dt_units',$unit,'Unidade'); $sup=idOrNull($d['supplier_id']??null); if ($sup) owned($c,'dt_suppliers',$sup,'Fornecedor');
        $v=['name'=>text($d,'name',2,160),'category'=>text($d,'category',0,80),'unit'=>text($d,'unit',1,20),'unit_id'=>$unit,'location'=>text($d,'location',0,100),'supplier_id'=>$sup,
            'min_quantity'=>decQty(qtyOrZero($d['min_quantity']??'0','estoque mínimo')),'unit_cost'=>dec(cents($d['unit_cost']??'0','custo unitário')),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$d,$v) {
            if (empty($m[1])) { if (scalar('SELECT 1 FROM dt_inventory_items WHERE tenant_id=? AND name=? AND unit_id <=> ?',[$t,$v['name'],$v['unit_id']])) fail(409,'Já existe item com este nome nesta unidade.'); $id=insert('dt_inventory_items',$v+['tenant_id'=>$t]); trail($c,'stock.item_created','dt_inventory_item',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'dt_inventory_items',(int)$m[1],'Item'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'O item foi alterado. Recarregue.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE dt_inventory_items SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'stock.item_updated','dt_inventory_item',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    if ($route==='inventory/movements' && $method==='GET') {
        if (!can($c,'inventory.read')) fail(403,'Sem permissão para o estoque.','forbidden'); [$from,$to]=period($c,$_GET,366); [$a,$b]=dayBounds($c,$from,$to);
        $where='m.tenant_id=? AND m.created_at>=? AND m.created_at<?'; $args=[$t,$a,$b];
        if (($_GET['item_id']??'')!=='') { $where.=' AND m.item_id=?'; $args[]=integer($_GET['item_id']); }
        if (($_GET['kind']??'')!=='') { $where.=' AND m.kind=?'; $args[]=choice($_GET['kind'],array_keys(MOVEMENT_KINDS)); }
        return ['items'=>rows("SELECT m.id,m.kind,m.quantity,m.unit_cost,m.reason,m.appointment_id,m.plan_item_id,m.negative_authorized,m.created_at,i.name item_name,i.unit,l.lot_code,l.expires_on,u.name actor_name FROM dt_stock_movements m JOIN dt_inventory_items i ON i.tenant_id=m.tenant_id AND i.id=m.item_id LEFT JOIN dt_lots l ON l.tenant_id=m.tenant_id AND l.id=m.lot_id JOIN users u ON u.id=m.actor_id WHERE $where ORDER BY m.id DESC LIMIT 2000",$args),'from'=>$from,'to'=>$to,'kinds'=>MOVEMENT_KINDS];
    }
    if ($route==='inventory/movements' && $method==='POST') {
        if (!can($c,'inventory.write')) fail(403,'Sem permissão para movimentar o estoque.','forbidden'); $d=body(); $kind=choice($d['kind']??'',array_keys(MOVEMENT_KINDS));
        if ($kind==='adjust' && !can($c,'inventory.manage')) fail(403,'Ajustes de inventário exigem permissão de gestão do estoque.','forbidden');
        $key=text($d,'idempotency_key',0,60); if ($key!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$key)) fail(422,'Chave de idempotência inválida.');
        return write($c,function() use($c,$t,$d,$kind,$key) {
            if ($key!=='' && ($prev=scalar('SELECT id FROM dt_stock_movements WHERE tenant_id=? AND consume_key=?',[$t,'mv:'.$key]))) return ['id'=>(int)$prev,'duplicate'=>true];
            if ($kind==='consume') { $appointment=idOrNull($d['appointment_id']??null); if ($appointment) owned($c,'dt_appointments',$appointment,'Atendimento'); return stockConsume($c,$d,$key!==''?'mv:'.$key:'mv:'.bin2hex(random_bytes(16)),$appointment,null,'Consumo em atendimento'); }
            $item=lockOwned($c,'dt_inventory_items',integer($d['item_id']??0),'Item de estoque'); $amount=qty($d['quantity']??'','quantidade',$kind==='adjust');
            if ($amount===0) fail(422,'Informe a quantidade.'); if ($kind!=='adjust' && $amount<0) fail(422,'Informe a quantidade positiva.');
            $reason=text($d,'reason',$kind==='in'?0:5,300); $lot=null;
            if ($kind==='in') {
                $code=text($d,'lot_code',0,60); $exp=dateValue($d['expires_on']??null,true);
                if ($code!=='') { $lot=row('SELECT * FROM dt_lots WHERE tenant_id=? AND item_id=? AND lot_code=? FOR UPDATE',[$t,$item['id'],$code]); if ($lot && $exp && $lot['expires_on'] && $lot['expires_on']!==$exp) fail(422,'O lote '.$code.' já está cadastrado com outra validade.'); if (!$lot) { $lid=insert('dt_lots',['tenant_id'=>$t,'item_id'=>$item['id'],'lot_code'=>$code,'expires_on'=>$exp]); $lot=row('SELECT * FROM dt_lots WHERE tenant_id=? AND id=?',[$t,$lid]); } }
                $cost=cents($d['unit_cost']??$item['unit_cost'],'custo unitário'); if ($cost!==dbCents($item['unit_cost'])) query('UPDATE dt_inventory_items SET unit_cost=? WHERE tenant_id=? AND id=?',[dec($cost),$t,$item['id']]);
                return ['id'=>applyMovement($c,$item,$lot,'in',$amount,$reason,null,null,$key!==''?'mv:'.$key:null,false,$cost)];
            }
            if (idOrNull($d['lot_id']??null)) { $lot=lockOwned($c,'dt_lots',(int)$d['lot_id'],'Lote'); if ((int)$lot['item_id']!==(int)$item['id']) fail(422,'O lote é de outro item.'); }
            $delta=$kind==='discard'?-$amount:$amount;
            return ['id'=>applyMovement($c,$item,$lot,$kind,$delta,$reason,null,null,$key!==''?'mv:'.$key:null,flag($d,'authorize_negative'),dbCents($item['unit_cost']))];
        });
    }
    fail(404,'Operação não encontrada.');
}
