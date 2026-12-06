<?php
declare(strict_types=1);
// Catálogo de procedimentos configurado pela clínica. O sistema não prescreve técnicas nem sugere tratamentos.
namespace VC\AE;

use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer};

function procedureList(array $c,bool $activeOnly=false): array {
    $items=rows('SELECT * FROM ae_procedures WHERE tenant_id=?'.($activeOnly?' AND active=1':'').' ORDER BY active DESC,category,name',[$c['tenant_id']]);
    $pros=rows('SELECT procedure_id,professional_id FROM ae_procedure_professionals WHERE tenant_id=?',[$c['tenant_id']]);
    $sup=rows('SELECT s.procedure_id,s.item_id,s.quantity,i.name,i.unit FROM ae_procedure_supplies s JOIN ae_inventory_items i ON i.tenant_id=s.tenant_id AND i.id=s.item_id WHERE s.tenant_id=?',[$c['tenant_id']]);
    foreach ($items as &$p) {
        $p['professional_ids']=array_map('intval',array_column(array_filter($pros,fn($x)=>(int)$x['procedure_id']===(int)$p['id']),'professional_id'));
        $p['supplies']=array_values(array_filter($sup,fn($x)=>(int)$x['procedure_id']===(int)$p['id']));
    }
    return $items;
}
function procedureInput(array $c,array $d): array {
    $v=['name'=>text($d,'name',2,160),'category'=>text($d,'category',0,80),'description'=>text($d,'description',0,4000),
        'duration_minutes'=>integer($d['duration_minutes']??0,5,720),'price'=>dec(cents($d['price']??'0','preço')),'estimated_cost'=>dec(cents($d['estimated_cost']??'0','custo estimado')),
        'pre_guidance'=>text($d,'pre_guidance',0,4000),'post_guidance'=>text($d,'post_guidance',0,4000),'requires_room'=>flag($d,'requires_room')?1:0,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
    $pros=$d['professional_ids']??[]; if (!is_array($pros)) fail(422,'Profissionais inválidos.');
    $valid=professionalIds($c['tenant_id']); $pros=array_values(array_unique(array_map(fn($x)=>integer($x),$pros)));
    foreach ($pros as $p) if (!in_array($p,$valid,true)) fail(422,'Profissional inválido para este procedimento.');
    $supplies=$d['supplies']??[]; if (!is_array($supplies) || count($supplies)>40) fail(422,'Insumos inválidos.'); $s=[];
    foreach ($supplies as $item) { if (!is_array($item)) fail(422,'Insumo inválido.'); $id=(int)owned($c,'ae_inventory_items',$item['item_id']??0,'Insumo')['id']; if (isset($s[$id])) fail(422,'Insumo repetido.'); $s[$id]=decQty(qty((string)($item['quantity']??''),'quantidade do insumo')); if (str_starts_with($s[$id],'-')) fail(422,'Quantidade inválida.'); }
    return [$v,$pros,$s];
}
function proceduresRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx();
    if ($route==='procedures' && $method==='GET') {
        if (!can($c,'procedures.manage') && !can($c,'schedule.read') && !can($c,'clients.read') && !can($c,'packages.read')) fail(403,'Você não tem permissão para esta operação.','forbidden');
        $items=procedureList($c,!can($c,'procedures.manage') || ($_GET['active']??'')==='1');
        if (!can($c,'finance.read') && !can($c,'procedures.manage')) foreach ($items as &$i) unset($i['estimated_cost']);
        return ['items'=>$items];
    }
    if (($route==='procedures' || preg_match('#^procedures/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('procedures.manage'); $d=body(); [$v,$pros,$supplies]=procedureInput($c,$d); $t=$c['tenant_id'];
        return write($c,function() use($c,$t,$m,$d,$v,$pros,$supplies) {
            if (empty($m[1])) $id=insert('ae_procedures',$v+['tenant_id'=>$t]);
            else {
                $old=lockOwned($c,'ae_procedures',(int)$m[1],'Procedimento'); if ((int)$old['version']!==integer($d['version']??0)) fail(409,'O procedimento foi alterado por outra pessoa. Recarregue.','version_conflict');
                $id=(int)$old['id']; $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
                query("UPDATE ae_procedures SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$id]));
                query('DELETE FROM ae_procedure_professionals WHERE tenant_id=? AND procedure_id=?',[$t,$id]); query('DELETE FROM ae_procedure_supplies WHERE tenant_id=? AND procedure_id=?',[$t,$id]);
            }
            foreach ($pros as $p) insert('ae_procedure_professionals',['tenant_id'=>$t,'procedure_id'=>$id,'professional_id'=>$p]);
            foreach ($supplies as $item=>$q) insert('ae_procedure_supplies',['tenant_id'=>$t,'procedure_id'=>$id,'item_id'=>$item,'quantity'=>$q]);
            trail($c,empty($m[1])?'procedure.created':'procedure.updated','ae_procedure',$id,['price'=>$v['price'],'active'=>$v['active']]); return ['id'=>$id];
        });
    }
    fail(404,'Operação não encontrada.');
}
