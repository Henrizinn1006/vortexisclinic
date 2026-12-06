<?php
declare(strict_types=1);
// Estoque: itens, lotes, validade, entradas, saídas, perdas, ajustes e estornos. Todo movimento é transacional e auditado.
namespace VC\AE;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

function stockRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    if ($route==='stock/items' && $method==='GET') {
        if (!can($c,'stock.read')) fail(403,'Sem permissão para o estoque.','forbidden');
        $items=rows('SELECT i.*,s.name supplier_name FROM ae_inventory_items i LEFT JOIN ae_suppliers s ON s.tenant_id=i.tenant_id AND s.id=i.supplier_id WHERE i.tenant_id=? ORDER BY i.active DESC,i.name',[$t]);
        $lots=rows('SELECT id,item_id,lot_code,expires_on,quantity FROM ae_inventory_lots WHERE tenant_id=? AND quantity<>0 ORDER BY expires_on IS NULL,expires_on',[$t]);
        $limit=(new \DateTimeImmutable(today($c)))->modify('+'.tenantSettings($t)['alert_days_lots'].' days')->format('Y-m-d');
        foreach ($items as &$i) { $i['lots']=array_values(array_filter($lots,fn($l)=>(int)$l['item_id']===(int)$i['id'])); $i['below_min']=dbQty($i['quantity'])<=dbQty($i['min_quantity']) && dbQty($i['min_quantity'])>0; $i['expiring']=count(array_filter($i['lots'],fn($l)=>$l['expires_on'] && $l['expires_on']<=$limit && dbQty($l['quantity'])>0)); if (!can($c,'finance.read') && !can($c,'stock.write')) unset($i['unit_cost']); }
        return ['items'=>$items];
    }
    if (($route==='stock/items' || preg_match('#^stock/items/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('stock.write'); $d=body(); $supplier=idOrNull($d['supplier_id']??null); if ($supplier) owned($c,'ae_suppliers',$supplier,'Fornecedor');
        $v=['name'=>text($d,'name',2,160),'unit'=>text($d,'unit',1,20),'min_quantity'=>decQty(($d['min_quantity']??'0')==='0'||($d['min_quantity']??'')===''?0:qty((string)$d['min_quantity'],'estoque mínimo')),'supplier_id'=>$supplier,
            'track_lots'=>flag($d,'track_lots')?1:0,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0,'unit_cost'=>dec(cents($d['unit_cost']??'0','custo unitário'))];
        if (str_starts_with($v['min_quantity'],'-')) fail(422,'Estoque mínimo inválido.');
        $negative=flag($d,'allow_negative'); if ($negative && !isManager($c)) fail(403,'Somente gestores autorizam saldo negativo.','forbidden'); $v['allow_negative']=$negative?1:0;
        return write($c,function() use($c,$t,$m,$v) {
            if (empty($m[1])) { $id=insert('ae_inventory_items',$v+['tenant_id'=>$t]); trail($c,'stock.item_created','ae_inventory_item',$id); return ['id'=>$id]; }
            $old=lockOwned($c,'ae_inventory_items',(int)$m[1],'Item'); if (!isManager($c)) $v['allow_negative']=(int)$old['allow_negative'];
            if ($old['track_lots'] && !$v['track_lots'] && scalar('SELECT 1 FROM ae_inventory_lots WHERE tenant_id=? AND item_id=? AND quantity<>0 LIMIT 1',[$t,$old['id']])) fail(409,'Zere os lotes antes de desativar o controle por lote.');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE ae_inventory_items SET $sets WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$old['id']]));
            trail($c,'stock.item_updated','ae_inventory_item',(int)$old['id'],['allow_negative'=>$v['allow_negative']]); return ['id'=>(int)$old['id']];
        });
    }
    if ($route==='stock/movements' && $method==='GET') {
        if (!can($c,'stock.read')) fail(403,'Sem permissão para o estoque.','forbidden'); [$from,$to]=period($c,$_GET); [$a,$b]=dayBounds($c,$from,$to);
        $where='m.tenant_id=? AND m.created_at>=? AND m.created_at<?'; $args=[$t,$a,$b]; if (($_GET['item_id']??'')!=='') { $where.=' AND m.item_id=?'; $args[]=integer($_GET['item_id']); }
        return ['items'=>rows("SELECT m.id,m.item_id,m.lot_id,m.kind,m.quantity,m.unit_cost,m.reason,m.encounter_id,m.reverses_id,m.created_at,i.name item_name,i.unit,l.lot_code,u.name actor_name,(SELECT r.id FROM ae_stock_movements r WHERE r.tenant_id=m.tenant_id AND r.reverses_id=m.id) reversed_by_id FROM ae_stock_movements m JOIN ae_inventory_items i ON i.tenant_id=m.tenant_id AND i.id=m.item_id LEFT JOIN ae_inventory_lots l ON l.tenant_id=m.tenant_id AND l.id=m.lot_id JOIN users u ON u.id=m.actor_id WHERE $where ORDER BY m.id DESC LIMIT 2000",$args)];
    }
    if ($route==='stock/movements' && $method==='POST') {
        $c=permit('stock.write'); $d=body(); $kind=choice($d['kind']??'',['in','out','loss','adjust']); $item=(int)owned($c,'ae_inventory_items',$d['item_id']??0,'Item')['id'];
        $q=qty((string)($d['quantity']??''),'quantidade',$kind==='adjust'); if ($kind!=='adjust' && $q<0) fail(422,'Quantidade inválida.');
        $reason=text($d,'reason',$kind==='in'?0:3,300); $cost=($d['unit_cost']??'')===''?null:cents($d['unit_cost'],'custo unitário');
        return write($c,function() use($c,$t,$d,$kind,$item,$q,$reason,$cost) {
            $lot=idOrNull($d['lot_id']??null); $code=text($d,'lot_code',0,80);
            if ($kind==='in' && !$lot && $code!=='') {
                $exp=dateValue($d['expires_on']??null,true); $existing=row('SELECT id,expires_on FROM ae_inventory_lots WHERE tenant_id=? AND item_id=? AND lot_code=?',[$t,$item,$code]);
                if ($existing) { if ($exp && $existing['expires_on'] && $existing['expires_on']!==$exp) fail(422,'Este lote já existe com outra validade.'); $lot=(int)$existing['id']; }
                else $lot=insert('ae_inventory_lots',['tenant_id'=>$t,'item_id'=>$item,'lot_code'=>$code,'expires_on'=>$exp,'supplier_id'=>idOrNull($d['supplier_id']??null)]);
            }
            $signed=in_array($kind,['out','loss'],true)?-abs($q):$q;
            $id=stockMove($c,$item,$lot,$kind,$signed,$reason!==''?$reason:'Entrada',null,$kind==='in'?$cost:null);
            trail($c,'stock.moved','ae_stock_movement',$id,['kind'=>$kind,'item_id'=>$item,'quantity'=>decQty($signed)]); return ['id'=>$id,'lot_id'=>$lot];
        });
    }
    if (preg_match('#^stock/movements/(\d+)/reverse$#',$route,$m) && $method==='POST') {
        $c=permit('stock.write'); $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) {
            $mv=lockOwned($c,'ae_stock_movements',(int)$m[1],'Movimento'); if ($mv['kind']==='reversal') fail(422,'Estornos não podem ser estornados.');
            if (scalar('SELECT id FROM ae_stock_movements WHERE tenant_id=? AND reverses_id=?',[$t,$mv['id']])) fail(409,'Este movimento já foi estornado.');
            $id=stockMove($c,(int)$mv['item_id'],$mv['lot_id']?(int)$mv['lot_id']:null,'reversal',-dbQty($mv['quantity']),'Estorno: '.$reason,$mv['encounter_id']?(int)$mv['encounter_id']:null,null,(int)$mv['id']);
            trail($c,'stock.reversed','ae_stock_movement',$id,['reverses'=>(int)$mv['id']]); return ['id'=>$id];
        });
    }
    fail(404,'Operação não encontrada.');
}
