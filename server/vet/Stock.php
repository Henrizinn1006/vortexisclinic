<?php
declare(strict_types=1);
// Estoque: produtos (medicamentos, vacinas, insumos, itens de venda), fornecedores, lotes com validade, entradas, saídas, consumo vinculado a atendimento,
// perdas e ajustes justificados. Saldo nunca negativo (trava da linha do lote na mesma transação). Lote vencido não sai para uso nem venda (só como perda).
// Produtos sujeitos a controle especial ficam bloqueados para saída e consumo: exigem fluxo validado (escrituração própria) antes de produção.
// Movimentos não são apagados: correção = ajuste com motivo. Idempotência por chave do cliente.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue};

const PRODUCT_CATEGORIES=['medicine'=>'Medicamento','vaccine'=>'Vacina','supply'=>'Insumo','retail'=>'Item de venda'];
const STOCK_KINDS=['in'=>'Entrada','out'=>'Saída / venda','consume'=>'Consumo em atendimento','loss'=>'Perda / descarte','adjust'=>'Ajuste'];

function stockReplayed(array $c,?string $key): ?array { if (!$key) return null; $id=scalar('SELECT id FROM vt_stock_movements WHERE tenant_id=? AND idempotency_key=?',[$c['tenant_id'],$key]); return $id?['id'=>(int)$id,'replayed'=>true]:null; }
/** Saída de um lote (saída, consumo ou perda) dentro da transação corrente. Bloqueia vencido (exceto perda), controlado e saldo insuficiente. */
function stockExit(array $c,int $lotId,int $qtyMilli,string $kind,string $reason,array $links=[],?string $key=null): int {
    $t=$c['tenant_id']; if ($qtyMilli<=0) fail(422,'Quantidade inválida.');
    $lot=row('SELECT * FROM vt_lots WHERE tenant_id=? AND id=? FOR UPDATE',[$t,$lotId]); if (!$lot) fail(404,'Lote não encontrado.','not_found');
    $p=row('SELECT * FROM vt_products WHERE tenant_id=? AND id=?',[$t,$lot['product_id']]);
    if ($p['controlled'] && $kind!=='adjust') fail(422,'Produto sujeito a controle especial: a saída exige fluxo validado de escrituração, ainda não disponível neste sistema.','controlled_not_supported');
    if ($kind!=='loss' && $lot['expires_on']<today($c)) fail(422,"Lote {$lot['lot']} vencido em ".brDate($lot['expires_on']).': não pode ser usado. Registre como perda.','lot_expired');
    $bal=dbQty($lot['qty']); if ($qtyMilli>$bal) fail(409,'Saldo insuficiente no lote '.$lot['lot'].'. Disponível: '.str_replace('.',',',rtrim(rtrim(decQty($bal),'0'),'.')).' '.$p['measure_unit'].'.','insufficient_stock');
    query('UPDATE vt_lots SET qty=? WHERE tenant_id=? AND id=?',[decQty($bal-$qtyMilli),$t,$lotId]);
    $id=insert('vt_stock_movements',['tenant_id'=>$t,'product_id'=>$lot['product_id'],'lot_id'=>$lotId,'kind'=>$kind,'qty'=>decQty(-$qtyMilli),'reason'=>$reason,'idempotency_key'=>$key,'actor_id'=>$c['id']]+array_intersect_key($links,array_flip(['animal_id','encounter_id','admission_id','preventive_id'])));
    trail($c,'stock.'.$kind,'vt_stock_movement',$id,['product_id'=>(int)$lot['product_id'],'lot_id'=>$lotId,'qty'=>decQty(-$qtyMilli)]); return $id;
}
function stockAlerts(array $c): array {
    $t=$c['tenant_id']; $soon=(new \DateTimeImmutable(today($c)))->modify('+'.(int)tenantSettings($t)['alert_days_stock'].' days')->format('Y-m-d');
    return ['low'=>rows('SELECT p.id,p.name,p.sku,p.measure_unit,p.min_qty,COALESCE(SUM(CASE WHEN l.expires_on>=? THEN l.qty ELSE 0 END),0) qty FROM vt_products p LEFT JOIN vt_lots l ON l.tenant_id=p.tenant_id AND l.product_id=p.id WHERE p.tenant_id=? AND p.active=1 AND p.min_qty>0 GROUP BY p.id HAVING qty<p.min_qty ORDER BY p.name',[today($c),$t]),
        'expiring'=>rows('SELECT l.id,l.lot,l.expires_on,l.qty,p.name,p.measure_unit,(l.expires_on<?) expired FROM vt_lots l JOIN vt_products p ON p.tenant_id=l.tenant_id AND p.id=l.product_id WHERE l.tenant_id=? AND l.qty>0 AND l.expires_on<=? ORDER BY l.expires_on',[today($c),$t,$soon])];
}
function stockRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (!can($c,'stock.read') && !can($c,'stock.write')) fail(403,'Sem permissão.','forbidden');
    $need=function() use($c) { if (!can($c,'stock.write')) fail(403,'Você não tem permissão para movimentar estoque.','forbidden'); };
    if ($route==='stock' && $method==='GET') {
        $items=rows('SELECT p.*,s.name supplier_name FROM vt_products p LEFT JOIN vt_suppliers s ON s.tenant_id=p.tenant_id AND s.id=p.supplier_id WHERE p.tenant_id=? ORDER BY p.active DESC,p.name',[$t]);
        $lots=rows('SELECT * FROM vt_lots WHERE tenant_id=? AND qty>0 ORDER BY expires_on',[$t]); $by=[]; foreach ($lots as $l) { $l['expired']=$l['expires_on']<today($c); $by[$l['product_id']][]=$l; }
        foreach ($items as &$i) { $i['lots']=$by[$i['id']]??[]; $i['total']=decQty(array_sum(array_map(fn($l)=>dbQty($l['qty']),$i['lots']))); $i['usable']=decQty(array_sum(array_map(fn($l)=>$l['expired']?0:dbQty($l['qty']),$i['lots']))); } unset($i);
        return ['items'=>$items,'alerts'=>stockAlerts($c),'categories'=>PRODUCT_CATEGORIES,'kinds'=>STOCK_KINDS,'suppliers'=>rows('SELECT id,name FROM vt_suppliers WHERE tenant_id=? AND active=1 ORDER BY name',[$t])];
    }
    if (($route==='stock/products' || preg_match('#^stock/products/(\d+)$#',$route,$m)) && $method==='POST') {
        $need(); $d=body(); $sup=idOrNull($d['supplier_id']??null); if ($sup) owned($c,'vt_suppliers',$sup,'Fornecedor');
        $sku=strtoupper(text($d,'sku',1,40)); if (!preg_match('/^[A-Z0-9._-]+$/',$sku)) fail(422,'Código inválido.','validation',['sku'=>'Use letras, números, ponto e hífen.']);
        $row=['sku'=>$sku,'name'=>text($d,'name',2,160),'category'=>choice($d['category']??'supply',array_keys(PRODUCT_CATEGORIES)),'measure_unit'=>text($d,'measure_unit',1,20),'min_qty'=>decQty(($d['min_qty']??'')===''||$d['min_qty']==='0'?0:qty($d['min_qty'],'estoque mínimo')),
            'sale_price'=>dec(cents($d['sale_price']??'0','preço de venda')),'controlled'=>flag($d,'controlled')?1:0,'manufacturer'=>text($d,'manufacturer',0,120),'supplier_id'=>$sup,'active'=>array_key_exists('active',$d)?(flag($d,'active')?1:0):1];
        return write($c,function() use($c,$t,$m,$row) {
            $id=(int)($m[1]??0); if (scalar('SELECT 1 FROM vt_products WHERE tenant_id=? AND sku=? AND id<>?',[$t,$row['sku'],$id])) fail(409,'Código já usado por outro produto.');
            if ($id) { lockOwned($c,'vt_products',$id,'Produto'); query('UPDATE vt_products SET '.implode(',',array_map(fn($k)=>"$k=?",array_keys($row))).',version=version+1 WHERE tenant_id=? AND id=?',array_merge(array_values($row),[$t,$id])); }
            else $id=insert('vt_products',$row+['tenant_id'=>$t]);
            trail($c,'stock.product_saved','vt_product',$id,['controlled'=>$row['controlled']]); return ['id'=>$id];
        });
    }
    if ($route==='suppliers' && $method==='POST') {
        $need(); $d=body(); $v=['name'=>text($d,'name',2,160),'contact'=>text($d,'contact',0,250)];
        return write($c,function() use($c,$t,$v) { $id=insert('vt_suppliers',$v+['tenant_id'=>$t]); trail($c,'stock.supplier_created','vt_supplier',$id); return ['id'=>$id]; });
    }
    // Entrada: lote e validade obrigatórios (cria o lote ou soma ao existente com a mesma validade).
    if ($route==='stock/in' && $method==='POST') {
        $need(); $d=body(); $p=owned($c,'vt_products',$d['product_id']??0,'Produto'); if (!$p['active']) fail(422,'Produto inativo.');
        $lot=strtoupper(text($d,'lot',1,40)); if (!preg_match('/^[\p{L}\p{N} ._\/-]+$/u',$lot)) fail(422,'Lote inválido.'); $exp=dateValue($d['expires_on']??''); $q=qty($d['qty']??'');
        if ($q<=0) fail(422,'Quantidade inválida.'); $cost=($d['unit_cost']??'')!==''?dec(cents($d['unit_cost'],'custo unitário')):null; $sup=idOrNull($d['supplier_id']??null); if ($sup) owned($c,'vt_suppliers',$sup,'Fornecedor');
        $key=($d['idempotency_key']??'')!==''?text($d,'idempotency_key',8,80):null;
        return write($c,function() use($c,$t,$p,$lot,$exp,$q,$cost,$sup,$key,$d) {
            if ($r=stockReplayed($c,$key)) return $r;
            $l=row('SELECT * FROM vt_lots WHERE tenant_id=? AND product_id=? AND lot=? FOR UPDATE',[$t,$p['id'],$lot]);
            if ($l && $l['expires_on']!==$exp) fail(422,"O lote $lot já existe com validade ".brDate($l['expires_on']).'. Confira a validade.');
            if ($l) query('UPDATE vt_lots SET qty=? WHERE tenant_id=? AND id=?',[decQty(dbQty($l['qty'])+$q),$t,$l['id']]); else $l=['id'=>insert('vt_lots',['tenant_id'=>$t,'product_id'=>$p['id'],'lot'=>$lot,'expires_on'=>$exp,'qty'=>decQty($q)])];
            $id=insert('vt_stock_movements',['tenant_id'=>$t,'product_id'=>$p['id'],'lot_id'=>$l['id'],'kind'=>'in','qty'=>decQty($q),'unit_cost'=>$cost,'supplier_id'=>$sup,'reason'=>text($d,'reason',0,300),'idempotency_key'=>$key,'actor_id'=>$c['id']]);
            trail($c,'stock.in','vt_stock_movement',$id,['product_id'=>(int)$p['id'],'lot'=>$lot,'qty'=>decQty($q)]); return ['id'=>$id,'lot_id'=>(int)$l['id'],'replayed'=>false];
        });
    }
    // Saída (venda/uso interno), consumo vinculado a animal ou atendimento, perda (motivo obrigatório).
    if (preg_match('#^stock/(out|consume|loss)$#',$route,$m) && $method==='POST') {
        $need(); $d=body(); $kind=$m[1]; $lot=owned($c,'vt_lots',$d['lot_id']??0,'Lote'); $q=qty($d['qty']??''); $reason=text($d,'reason',$kind==='loss'?5:0,300);
        $links=[]; $key=($d['idempotency_key']??'')!==''?text($d,'idempotency_key',8,80):null;
        if ($kind==='consume') {
            $animal=idOrNull($d['animal_id']??null); $enc=idOrNull($d['encounter_id']??null); $adm=idOrNull($d['admission_id']??null);
            if ($enc) { $e=owned($c,'vt_encounters',$enc,'Atendimento'); $animal??=(int)$e['animal_id']; if ((int)$e['animal_id']!==$animal) fail(422,'O atendimento é de outro animal.'); }
            if ($adm) { $a=owned($c,'vt_admissions',$adm,'Internação'); $animal??=(int)$a['animal_id']; if ((int)$a['animal_id']!==$animal) fail(422,'A internação é de outro animal.'); }
            if (!$animal) fail(422,'Consumo precisa do animal ou do atendimento.'); owned($c,'vt_animals',$animal,'Animal'); $links=['animal_id'=>$animal,'encounter_id'=>$enc,'admission_id'=>$adm];
        }
        return write($c,function() use($c,$lot,$q,$kind,$reason,$links,$key) { if ($r=stockReplayed($c,$key)) return $r; return ['id'=>stockExit($c,(int)$lot['id'],$q,$kind,$reason,$links,$key),'replayed'=>false]; });
    }
    // Ajuste (inventário): positivo ou negativo, sempre com motivo; nunca deixa o lote negativo.
    if ($route==='stock/adjust' && $method==='POST') {
        $need(); $d=body(); $lot=owned($c,'vt_lots',$d['lot_id']??0,'Lote'); $q=qty($d['qty']??'','quantidade',true); $reason=text($d,'reason',5,300); $key=($d['idempotency_key']??'')!==''?text($d,'idempotency_key',8,80):null;
        return write($c,function() use($c,$t,$lot,$q,$reason,$key) {
            if ($r=stockReplayed($c,$key)) return $r;
            if ($q<0) return ['id'=>stockExit($c,(int)$lot['id'],-$q,'adjust',$reason,[],$key),'replayed'=>false];
            $l=row('SELECT * FROM vt_lots WHERE tenant_id=? AND id=? FOR UPDATE',[$t,$lot['id']]); query('UPDATE vt_lots SET qty=? WHERE tenant_id=? AND id=?',[decQty(dbQty($l['qty'])+$q),$t,$l['id']]);
            $id=insert('vt_stock_movements',['tenant_id'=>$t,'product_id'=>$l['product_id'],'lot_id'=>$l['id'],'kind'=>'adjust','qty'=>decQty($q),'reason'=>$reason,'idempotency_key'=>$key,'actor_id'=>$c['id']]);
            trail($c,'stock.adjust','vt_stock_movement',$id,['lot_id'=>(int)$l['id'],'qty'=>decQty($q)]); return ['id'=>$id,'replayed'=>false];
        });
    }
    if ($route==='stock/movements' && $method==='GET') {
        [$from,$to]=period($c,$_GET,400); [$a,$b]=dayBounds($c,$from,$to); $w='m.tenant_id=? AND m.created_at>=? AND m.created_at<?'; $args=[$t,$a,$b];
        foreach (['product_id','animal_id','encounter_id'] as $k) if (($_GET[$k]??'')!=='') { $w.=" AND m.$k=?"; $args[]=integer($_GET[$k]); }
        return ['items'=>rows("SELECT m.id,m.kind,m.qty,m.unit_cost,m.reason,m.animal_id,m.encounter_id,m.admission_id,m.created_at,p.name product_name,p.measure_unit,l.lot,l.expires_on,a.name animal_name,u.name actor_name FROM vt_stock_movements m JOIN vt_products p ON p.tenant_id=m.tenant_id AND p.id=m.product_id JOIN vt_lots l ON l.tenant_id=m.tenant_id AND l.id=m.lot_id LEFT JOIN vt_animals a ON a.tenant_id=m.tenant_id AND a.id=m.animal_id JOIN users u ON u.id=m.actor_id WHERE $w ORDER BY m.id DESC LIMIT 1000",$args),'kinds'=>STOCK_KINDS];
    }
    fail(404,'Operação não encontrada.');
}
