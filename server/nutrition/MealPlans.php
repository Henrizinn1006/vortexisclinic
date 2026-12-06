<?php
declare(strict_types=1);
// Planos alimentares: editor com refeições, itens, substituições e orientações; totais por refeição e por dia com meta e diferença;
// alertas de alergias e restrições; rascunho, revisão e publicação com composição congelada; PDF e lista de compras.
// Nada é prescrito automaticamente: o nutricionista monta, revisa e aprova.
namespace VC\NU;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Foods.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,encrypt,decrypt};

function draftPurpose(int $t,int $id): string { return "$t:nu_meal_plan_draft:$id"; }
function snapshotPurpose(int $t,int $id,int $v): string { return "$t:nu_meal_plan:$id:$v"; }
function planAccess(array $c,array $plan,bool $write=false): void {
    if ($plan['patient_id']) { clinicalAccess($c,(int)$plan['patient_id'],$write?'clinical.write':'clinical.read'); return; }
    if (!$c['is_professional'] || !can($c,$write?'clinical.write':'clinical.read')) fail(403,'Somente nutricionistas usam modelos de plano.','forbidden');
}
function planOwned(array $c,mixed $id,bool $write=false): array { $p=owned($c,'nu_meal_plans',$id,'Plano alimentar'); planAccess($c,$p,$write); return $p; }
function itemValue(array $c,array $i,string $where): array {
    $type=choice($i['type']??'food',['food','recipe']); $ref=integer($i['ref_id']??0);
    $food=$type==='food'?owned($c,'nu_foods',$ref,'Alimento'):null; if ($type==='recipe') owned($c,'nu_recipes',$ref,'Receita');
    $unit=choice($i['unit']??'g',$type==='food'?['g','ml','portion']:['g','portion']);
    if ($food && $unit!=='portion' && $unit!==$food['base_unit']) fail(422,"$where: {$food['name']} é cadastrado em {$food['base_unit']}. Use essa unidade ou uma medida caseira do alimento.");
    if ($unit==='portion' && $type==='food' && !scalar('SELECT 1 FROM nu_food_portions WHERE tenant_id=? AND food_id=? LIMIT 1',[$c['tenant_id'],$ref])) fail(422,"$where: o alimento não tem medida caseira cadastrada.");
    $amount=str_replace(',','.',trim((string)($i['amount']??''))); if (!preg_match('/^\d{1,5}(\.\d{1,3})?$/D',$amount) || (float)$amount<=0) fail(422,"$where: informe uma quantidade positiva.");
    $portion=$unit==='portion'&&$type==='food'?integer($i['portion_id']??0):null;
    if ($portion && !scalar('SELECT 1 FROM nu_food_portions WHERE tenant_id=? AND id=? AND food_id=?',[$c['tenant_id'],$portion,$ref])) fail(422,"$where: a medida caseira não pertence ao alimento.");
    return ['type'=>$type,'ref_id'=>$ref,'amount'=>$amount,'unit'=>$unit,'portion_id'=>$portion,'preparation'=>text($i,'preparation',0,160),'notes'=>text($i,'notes',0,300)];
}
/** Valida o rascunho enviado pelo editor. Quantidades positivas, unidades compatíveis; arredondamento só na apresentação. */
function draftValue(array $c,array $d): array {
    $targets=[]; foreach (MACROS as $k) $targets[$k]=nutrientValue(($d['targets'][$k]??null)===''?null:($d['targets'][$k]??null),NUTRIENTS[$k][0].' (meta)');
    $meals=[]; foreach (array_slice(is_array($d['meals']??null)?$d['meals']:[],0,12) as $mi=>$meal) {
        if (!is_array($meal)) fail(422,'Refeição inválida.'); $name=text($meal,'name',2,80); $time=text($meal,'time',0,5);
        if ($time!=='' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$time)) fail(422,"$name: horário inválido.");
        $items=[]; foreach (array_slice(is_array($meal['items']??null)?$meal['items']:[],0,40) as $ii=>$i) {
            if (!is_array($i)) continue; $item=itemValue($c,$i,"$name, item ".($ii+1)); $subs=[];
            foreach (array_slice(is_array($i['substitutions']??null)?$i['substitutions']:[],0,10) as $si=>$s) if (is_array($s)) $subs[]=itemValue($c,$s,"$name, substituição ".($si+1));
            $item['substitutions']=$subs; $items[]=$item;
        }
        $meals[]=['name'=>$name,'time'=>$time,'notes'=>text($meal,'notes',0,500),'items'=>$items];
    }
    return ['targets'=>$targets,'meals'=>$meals,'guidance'=>text($d,'guidance',0,6000)];
}
/** Composição atual do rascunho, alertas de alergias/restrições do paciente e totais. */
function evaluate(array $c,array $draft,?int $patient): array {
    $foodIds=[]; $recipeIds=[];
    foreach ($draft['meals'] as $meal) foreach ($meal['items'] as $i) foreach (array_merge([$i],$i['substitutions']) as $x) { if ($x['type']==='food') $foodIds[]=$x['ref_id']; else $recipeIds[]=$x['ref_id']; }
    $foods=foodsById($c,$foodIds); $recipes=[]; foreach (array_unique($recipeIds) as $r) $recipes[$r]=recipeComposition($c,$r);
    $alertInfo=$patient?patientAlerts($c,$patient):['tags'=>[]]; $tags=$alertInfo['tags']; $alerts=[];
    $resolve=function(array $x) use($foods,$recipes,$tags,&$alerts) {
        if ($x['type']==='food') { $f=$foods[$x['ref_id']]; $s=scaleFood($f,$x['amount'],$x['unit'],$x['portion_id']); $name=$f['name']; $allergens=$f['allergens']; $src=$f['source'].($f['source_version']?' '.$f['source_version']:''); }
        else { $r=$recipes[$x['ref_id']]; $s=scaleRecipe($r,$x['amount'],$x['unit']); $name=$r['name'].' (receita)'; $allergens=$r['allergens']; $src='Receita v'.$r['version']; }
        $hit=array_values(array_intersect($allergens,$tags)); if ($hit) $alerts[]=['item'=>$name,'tags'=>$hit];
        return $x+['name'=>$name,'source'=>$src,'allergens'=>$allergens,'alert_tags'=>$hit]+$s;
    };
    $mealsOut=[]; $dayParts=[];
    foreach ($draft['meals'] as $meal) {
        $items=[]; $parts=[];
        foreach ($meal['items'] as $i) { $r=$resolve($i); $r['substitutions']=array_map($resolve,$i['substitutions']); $items[]=$r; $parts[]=$r['nutrients']; }
        $sum=sumNutrients($parts); $dayParts[]=$sum['totals']+['__incomplete'=>$sum['incomplete']];
        $mealsOut[]=['name'=>$meal['name'],'time'=>$meal['time'],'notes'=>$meal['notes'],'items'=>$items,'totals'=>$sum['totals'],'incomplete'=>$sum['incomplete']];
    }
    $day=sumNutrients(array_map(fn($m)=>$m['totals'],$mealsOut)); $inc=array_values(array_unique(array_merge($day['incomplete'],...array_map(fn($m)=>$m['incomplete'],$mealsOut))));
    $diff=[]; foreach (MACROS as $k) $diff[$k]=$draft['targets'][$k]===null?null:round($day['totals'][$k]-(float)$draft['targets'][$k],4);
    $seen=[]; $alerts=array_values(array_filter($alerts,function($a) use(&$seen) { $k=$a['item'].implode(',',$a['tags']); if (isset($seen[$k])) return false; return $seen[$k]=true; }));
    return ['targets'=>$draft['targets'],'meals'=>$mealsOut,'guidance'=>$draft['guidance'],'day_totals'=>$day['totals'],'incomplete'=>$inc,'difference'=>$diff,'alerts'=>$alerts,'patient_alerts'=>$alertInfo,'alert_labels'=>ALERT_TAGS,'nutrients'=>array_map(fn($x)=>['label'=>$x[0],'unit'=>$x[1]],NUTRIENTS)];
}
function planDraft(array $c,array $plan): array { return json_decode(decrypt($plan['encrypted_draft'],draftPurpose($c['tenant_id'],(int)$plan['id'])),true); }
function snapshot(array $c,int $plan,int $version): array {
    $v=row('SELECT * FROM nu_meal_plan_versions WHERE tenant_id=? AND plan_id=? AND version=?',[$c['tenant_id'],$plan,$version]); if (!$v) fail(404,'Versão publicada não encontrada.','not_found');
    return json_decode(decrypt($v['encrypted_snapshot'],snapshotPurpose($c['tenant_id'],$plan,$version)),true)+['version'=>(int)$v['version'],'published_at'=>$v['published_at'],'review_note'=>$v['review_note'],'published_by'=>(int)$v['published_by']];
}
/** Lista de compras a partir de uma versão publicada: ingredientes somados por alimento para N dias (receitas expandidas proporcionalmente). */
function shoppingList(array $c,array $snap,int $days): array {
    $acc=[];
    $add=function(string $name,string $unit,float $amount) use(&$acc) { $k=$name.'|'.$unit; $acc[$k]??=['name'=>$name,'unit'=>$unit,'amount'=>0.0]; $acc[$k]['amount']+=$amount; };
    foreach ($snap['meals'] as $meal) foreach ($meal['items'] as $i) {
        if ($i['type']==='food') $add($i['name'],$i['base_unit'],$i['base_amount']*$days);
        else foreach ($i['recipe_ingredients']??[] as $ing) $add($ing['name'],$ing['unit'],$ing['amount']*$days);
    }
    $out=array_values($acc); usort($out,fn($a,$b)=>strcmp($a['name'],$b['name'])); foreach ($out as &$o) $o['amount']=round($o['amount'],1);
    return $out;
}
function planPdf(array $c,array $plan,array $snap): string {
    $p=$plan['patient_id']?row('SELECT name FROM nu_patients WHERE tenant_id=? AND id=?',[$c['tenant_id'],$plan['patient_id']]):null;
    $pro=row('SELECT u.name,m.professional_registration reg FROM users u JOIN nu_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$c['tenant_id'],$snap['published_by']]);
    $fmt=fn($v)=>$v===null?'—':str_replace('.',',',(string)round((float)$v,1));
    $html='<h1>'.esc($plan['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).($p?' · Paciente: '.esc($p['name']):'').' · Versão '.(int)$snap['version'].' publicada em '.esc(utcToLocal($c,$snap['published_at'])->format('d/m/Y')).'</p><p>Nutricionista: <strong>'.esc($pro['name']).'</strong>'.($pro['reg']?' · '.esc($pro['reg']):'').'</p>';
    foreach ($snap['meals'] as $meal) {
        $html.='<h2>'.esc($meal['name']).($meal['time']?' · '.esc($meal['time']):'').'</h2><table><tr><th style="width:38%">Alimento</th><th>Quantidade</th><th>Substituições</th></tr>';
        foreach ($meal['items'] as $i) $html.='<tr><td>'.esc($i['name']).($i['preparation']?'<br><span class="muted">'.esc($i['preparation']).'</span>':'').($i['notes']?'<br><span class="muted">'.esc($i['notes']).'</span>':'').'</td><td>'.esc($i['amount_label']).'</td><td>'.esc(implode('; ',array_map(fn($s)=>$s['name'].' — '.$s['amount_label'],$i['substitutions']))).'</td></tr>';
        $html.='</table>'.($meal['notes']?'<p class="muted">'.nl2br(esc($meal['notes'])).'</p>':'');
    }
    if ($snap['guidance']!=='') $html.='<h2>Orientações</h2><div class="box">'.nl2br(esc($snap['guidance'])).'</div>';
    $html.='<h2>Totais diários estimados</h2><table><tr>'; foreach (MACROS as $k) $html.='<th>'.esc(NUTRIENTS[$k][0]).' ('.NUTRIENTS[$k][1].')</th>'; $html.='</tr><tr>';
    foreach (MACROS as $k) $html.='<td>'.$fmt($snap['day_totals'][$k]).(in_array($k,$snap['incomplete'],true)?' *':'').'</td>'; $html.='</tr></table>';
    if ($snap['incomplete']) $html.='<p class="muted">* Total incompleto: há alimentos sem esse dado na tabela de composição usada.</p>';
    $html.='<p class="muted" style="margin-top:18px">Plano elaborado, revisado e aprovado pelo nutricionista. Composição calculada a partir das tabelas de composição indicadas no sistema; valores são estimativas. Documento sem assinatura digital certificada.</p>';
    return $html;
}
function mealPlansRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='meal-plans' && $method==='GET') {
        if (($_GET['templates']??'')==='1') { if (!$c['is_professional'] || !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden'); return ['items'=>rows('SELECT mp.id,mp.title,mp.status,mp.draft_version,mp.updated_at,u.name professional_name FROM nu_meal_plans mp JOIN users u ON u.id=mp.professional_id WHERE mp.tenant_id=? AND mp.is_template=1 ORDER BY mp.title',[$t])]; }
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows('SELECT mp.id,mp.title,mp.status,mp.draft_version,mp.published_version,mp.updated_at,u.name professional_name,(SELECT MAX(published_at) FROM nu_meal_plan_versions v WHERE v.tenant_id=mp.tenant_id AND v.plan_id=mp.id) published_at FROM nu_meal_plans mp JOIN users u ON u.id=mp.professional_id WHERE mp.tenant_id=? AND mp.patient_id=? ORDER BY mp.id DESC',[$t,$p])];
    }
    if ($route==='meal-plans' && $method==='POST') {
        $d=body(); $template=flag($d,'is_template'); $patient=null;
        if (!$template) { $patient=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$patient['id'],'clinical.write'); }
        elseif (!$c['is_professional'] || !can($c,'clinical.write')) fail(403,'Somente nutricionistas criam modelos.','forbidden');
        $title=text($d,'title',3,160); $draft=draftValue($c,$d);
        return write($c,function() use($c,$t,$template,$patient,$title,$draft) {
            $id=insert('nu_meal_plans',['tenant_id'=>$t,'patient_id'=>$patient?$patient['id']:null,'professional_id'=>$c['id'],'title'=>$title,'is_template'=>$template?1:0,'encrypted_draft'=>'pending']);
            query('UPDATE nu_meal_plans SET encrypted_draft=? WHERE tenant_id=? AND id=?',[encrypt(json($draft),draftPurpose($t,$id)),$t,$id]);
            trail($c,'meal_plan.created','nu_meal_plan',$id,['template'=>$template]); return ['id'=>$id];
        });
    }
    if (preg_match('#^meal-plans/(\d+)$#',$route,$m) && $method==='GET') {
        $p=planOwned($c,$m[1]); $draft=planDraft($c,$p);
        $versions=rows('SELECT v.version,v.published_at,v.review_note,u.name published_by_name FROM nu_meal_plan_versions v JOIN users u ON u.id=v.published_by WHERE v.tenant_id=? AND v.plan_id=? ORDER BY v.version',[$t,$p['id']]);
        $published=$p['published_version']?snapshot($c,(int)$p['id'],(int)$p['published_version']):null;
        return ['id'=>(int)$p['id'],'patient_id'=>$p['patient_id']?(int)$p['patient_id']:null,'title'=>$p['title'],'is_template'=>(bool)$p['is_template'],'status'=>$p['status'],'draft_version'=>(int)$p['draft_version'],'published_version'=>$p['published_version']?(int)$p['published_version']:null,
            'draft'=>$draft,'evaluation'=>evaluate($c,$draft,$p['patient_id']?(int)$p['patient_id']:null),'versions'=>$versions,'unpublished_changes'=>$published && ($published['source_draft_version']??0)!==(int)$p['draft_version'],
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$p['professional_id']]),'can_edit'=>can($c,'clinical.write') && $p['status']!=='archived'];
    }
    if (preg_match('#^meal-plans/(\d+)/versions/(\d+)$#',$route,$m) && $method==='GET') { $p=planOwned($c,$m[1]); return snapshot($c,(int)$p['id'],integer($m[2])); }
    if (preg_match('#^meal-plans/(\d+)(/publish|/archive|/duplicate)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        if ($action==='/duplicate') {
            $src=planOwned($c,$m[1]); $draft=planDraft($c,$src); $template=flag($d,'is_template'); $patient=null;
            if (!$template) { $patient=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$patient['id'],'clinical.write'); } elseif (!can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
            $title=text($d,'title',3,160);
            return write($c,function() use($c,$t,$src,$draft,$template,$patient,$title) {
                $id=insert('nu_meal_plans',['tenant_id'=>$t,'patient_id'=>$patient?$patient['id']:null,'professional_id'=>$c['id'],'title'=>$title,'is_template'=>$template?1:0,'encrypted_draft'=>'pending']);
                query('UPDATE nu_meal_plans SET encrypted_draft=? WHERE tenant_id=? AND id=?',[encrypt(json($draft),draftPurpose($t,$id)),$t,$id]);
                trail($c,'meal_plan.duplicated','nu_meal_plan',$id,['from'=>(int)$src['id']]); return ['id'=>$id];
            });
        }
        return write($c,function() use($c,$t,$m,$d,$action) {
            $p=planOwned($c,$m[1],true); $p=lockOwned($c,'nu_meal_plans',(int)$p['id'],'Plano alimentar'); $id=(int)$p['id'];
            if ((int)$p['draft_version']!==integer($d['draft_version']??0)) fail(409,'O plano foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            if ($p['status']==='archived') fail(422,'Plano arquivado.');
            if ($action==='/archive') { query("UPDATE nu_meal_plans SET status='archived',updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); trail($c,'meal_plan.archived','nu_meal_plan',$id); return ['status'=>'archived']; }
            if ($action==='/publish') {
                if ($p['is_template']) fail(422,'Modelos não são publicados. Duplique o modelo para um paciente.');
                if (!flag($d,'reviewed')) fail(422,'Confirme que revisou o plano antes de publicar.','review_required');
                $draft=planDraft($c,$p); if (!array_filter($draft['meals'],fn($x)=>$x['items'])) fail(422,'Inclua ao menos um alimento antes de publicar.');
                $ev=evaluate($c,$draft,(int)$p['patient_id']);
                if ($ev['alerts'] && !flag($d,'alerts_acknowledged')) fail(422,'Há itens que coincidem com alergias ou restrições registradas. Revise e confirme ciência dos alertas para publicar.','alerts_pending');
                // Congela composição usada, nomes, fatores de medida e ingredientes de receitas: mudanças futuras na biblioteca não alteram esta versão.
                foreach ($ev['meals'] as &$meal) foreach ($meal['items'] as &$i) if ($i['type']==='recipe') { $rc=recipeComposition($c,(int)$i['ref_id']); $ratio=$i['base_amount']/(float)$rc['yield_grams']; $i['recipe_ingredients']=array_map(fn($g)=>['name'=>$g['name'],'unit'=>$g['unit'],'amount'=>round((float)$g['amount']*$ratio,4)],$rc['items']); }
                unset($meal,$i);
                $v=(int)(scalar('SELECT COALESCE(MAX(version),0) FROM nu_meal_plan_versions WHERE tenant_id=? AND plan_id=?',[$t,$id]))+1;
                $snap=$ev+['source_draft_version'=>(int)$p['draft_version']]; unset($snap['patient_alerts'],$snap['alert_labels']);
                insert('nu_meal_plan_versions',['tenant_id'=>$t,'plan_id'=>$id,'version'=>$v,'encrypted_snapshot'=>encrypt(json($snap),snapshotPurpose($t,$id,$v)),'review_note'=>text($d,'review_note',0,500),'published_by'=>$c['id'],'published_at'=>now()]);
                query("UPDATE nu_meal_plans SET status='published',published_version=?,updated_at=? WHERE tenant_id=? AND id=?",[$v,now(),$t,$id]);
                trail($c,'meal_plan.published','nu_meal_plan',$id,['version'=>$v,'alerts'=>count($ev['alerts'])]); return ['version'=>$v];
            }
            $draft=draftValue($c,$d); $title=text($d,'title',3,160);
            query('UPDATE nu_meal_plans SET title=?,encrypted_draft=?,draft_version=draft_version+1,updated_at=? WHERE tenant_id=? AND id=?',[$title,encrypt(json($draft),draftPurpose($t,$id)),now(),$t,$id]);
            trail($c,'meal_plan.draft_saved','nu_meal_plan',$id,['draft_version'=>(int)$p['draft_version']+1]); return ['draft_version'=>(int)$p['draft_version']+1];
        });
    }
    if (preg_match('#^meal-plans/(\d+)/preview$#',$route,$m) && $method==='POST') {
        // Cálculo ao vivo para o editor, sem gravar.
        $p=planOwned($c,$m[1]); return evaluate($c,draftValue($c,body()),$p['patient_id']?(int)$p['patient_id']:null);
    }
    if (preg_match('#^meal-plans/(\d+)/(pdf|shopping)$#',$route,$m) && $method==='GET') {
        $p=planOwned($c,$m[1]); $v=($_GET['version']??'')!==''?integer($_GET['version']):($p['published_version']?(int)$p['published_version']:0);
        if (!$v) fail(422,'Publique o plano após revisão antes de exportar.','not_published');
        $snap=snapshot($c,(int)$p['id'],$v);
        if ($m[2]==='shopping') return ['version'=>$v,'days'=>$days=integer($_GET['days']??7,1,31),'items'=>shoppingList($c,$snap,$days),'note'=>'Quantidades somadas do plano publicado, em unidade-base de cada alimento. Ajuste conforme perdas e preparo.'];
        write($c,fn()=>trail($c,'meal_plan.pdf_exported','nu_meal_plan',(int)$p['id'],['version'=>$v]));
        sendFile(pdfBytes(planPdf($c,$p,$snap)),'application/pdf','plano-alimentar-'.$p['id'].'-v'.$v.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
