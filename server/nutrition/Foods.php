<?php
declare(strict_types=1);
// Biblioteca de alimentos do ambiente: composição por base (100 g, 100 ml ou porção), fonte e versão, medidas caseiras com fator
// específico, importação validada e receitas com cálculo proporcional. Valores desconhecidos ficam ausentes (nunca zero presumido).
namespace VC\NU;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Clinical.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice};

const NUTRIENTS=['energy_kcal'=>['Energia','kcal'],'protein_g'=>['Proteínas','g'],'carbohydrate_g'=>['Carboidratos','g'],'fat_g'=>['Gorduras totais','g'],'fiber_g'=>['Fibras','g'],
    'saturated_fat_g'=>['Gorduras saturadas','g'],'sugars_g'=>['Açúcares','g'],'cholesterol_mg'=>['Colesterol','mg'],'sodium_mg'=>['Sódio','mg'],'potassium_mg'=>['Potássio','mg'],
    'calcium_mg'=>['Cálcio','mg'],'iron_mg'=>['Ferro','mg'],'magnesium_mg'=>['Magnésio','mg'],'zinc_mg'=>['Zinco','mg'],'vitamin_a_mcg'=>['Vitamina A','µg'],
    'vitamin_c_mg'=>['Vitamina C','mg'],'vitamin_d_mcg'=>['Vitamina D','µg'],'vitamin_b12_mcg'=>['Vitamina B12','µg']];
const MACROS=['energy_kcal','protein_g','carbohydrate_g','fat_g','fiber_g'];
/** Marcadores sem valor numérico em tabelas de composição (traço, não analisado). Tratados como ausentes, nunca como zero. */
const MISSING_MARKS=['','tr','na','n/a','*','-','--','nd'];

function nutrientValue(mixed $v,string $label): ?string {
    if ($v===null) return null; $s=strtolower(trim((string)$v));
    if (in_array($s,MISSING_MARKS,true)) return null;
    $s=str_replace(',','.',$s);
    if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/D',$s)) fail(422,"$label: valor nutricional inválido ($v). Use número não negativo ou deixe em branco se desconhecido.");
    return $s;
}
function nutrientsValue(mixed $src): array { $src=is_array($src)?$src:[]; $out=[]; foreach (NUTRIENTS as $k=>[$l]) $out[$k]=nutrientValue($src[$k]??null,$l); return $out; }
function allergensValue(mixed $v): string {
    $list=is_array($v)?$v:array_filter(array_map('trim',explode(',',(string)$v)));
    foreach ($list as $x) if (!isset(ALERT_TAGS[$x])) fail(422,"Marcador de alérgeno desconhecido: $x.");
    return implode(',',array_values(array_unique($list)));
}
function decimalValue(mixed $v,string $label,float $min,float $max,int $dec=3): string {
    $s=str_replace(',','.',trim((string)$v)); if (!preg_match('/^\d{1,6}(\.\d{1,'.$dec.'})?$/D',$s) || (float)$s<$min || (float)$s>$max) fail(422,"$label: informe um número positivo válido."); return $s;
}
function foodRow(array $f): array {
    $f['nutrients']=json_decode($f['nutrients_json'],true); unset($f['nutrients_json']);
    $f['allergens']=$f['allergens']===''?[]:explode(',',$f['allergens']);
    $f['missing']=array_keys(array_filter($f['nutrients'],fn($v)=>$v===null)); return $f;
}
function foodsById(array $c,array $ids): array {
    $ids=array_values(array_unique(array_map('intval',$ids))); if (!$ids) return [];
    $out=[]; foreach (rows('SELECT * FROM nu_foods WHERE tenant_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')',array_merge([$c['tenant_id']],$ids)) as $f) $out[(int)$f['id']]=foodRow($f);
    if ($out) foreach (rows('SELECT id,food_id,label,amount FROM nu_food_portions WHERE tenant_id=? AND food_id IN ('.implode(',',array_keys($out)).')',[$c['tenant_id']]) as $p) $out[(int)$p['food_id']]['portions'][(int)$p['id']]=$p;
    return $out;
}
/**
 * Composição de uma quantidade de alimento: converte para a unidade-base do alimento (g, ml ou medida caseira com fator do próprio alimento)
 * e aplica a proporção. Nutriente desconhecido retorna null e marca o resultado como incompleto.
 */
function scaleFood(array $food,string $amount,string $unit,?int $portion): array {
    $qty=(float)$amount;
    if ($unit==='portion') { $p=$food['portions'][$portion??0]??fail(422,'Medida caseira inválida para '.$food['name'].'.'); $base=$qty*(float)$p['amount']; $label=$amount.' × '.$p['label'].' ('.rtrim(rtrim(number_format((float)$p['amount'],3,'.',''),'0'),'.').' '.$food['base_unit'].')'; }
    else { if ($unit!==$food['base_unit']) fail(422,$food['name'].' é cadastrado em '.$food['base_unit'].'. Use essa unidade ou uma medida caseira do alimento.'); $base=$qty; $label=$amount.' '.$unit; }
    $factor=$base/(float)$food['base_quantity']; $n=[];
    foreach (NUTRIENTS as $k=>$_) $n[$k]=$food['nutrients'][$k]===null?null:round((float)$food['nutrients'][$k]*$factor,4);
    return ['base_amount'=>round($base,4),'base_unit'=>$food['base_unit'],'amount_label'=>$label,'nutrients'=>$n];
}
function sumNutrients(array $list): array {
    $tot=[]; $incomplete=[];
    foreach (NUTRIENTS as $k=>$_) { $tot[$k]=0.0; foreach ($list as $n) { if ($n[$k]===null) { $incomplete[$k]=true; continue; } $tot[$k]+=$n[$k]; } $tot[$k]=round($tot[$k],4); }
    return ['totals'=>$tot,'incomplete'=>array_keys($incomplete)];
}
/** Receita: composição total dos ingredientes e por grama da preparação pronta (rendimento informado). */
function recipeComposition(array $c,int $recipe): array {
    $r=row('SELECT * FROM nu_recipes WHERE tenant_id=? AND id=?',[$c['tenant_id'],$recipe]); if (!$r) fail(404,'Receita não encontrada.','not_found');
    $items=rows('SELECT * FROM nu_recipe_items WHERE tenant_id=? AND recipe_id=? ORDER BY id',[$c['tenant_id'],$recipe]);
    $foods=foodsById($c,array_column($items,'food_id')); $parts=[]; $out=[];
    foreach ($items as $i) { $f=$foods[(int)$i['food_id']]; $s=scaleFood($f,$i['amount'],$f['base_unit'],null); $parts[]=$s['nutrients']; $out[]=['id'=>(int)$i['id'],'food_id'=>(int)$f['id'],'name'=>$f['name'],'amount'=>$i['amount'],'unit'=>$f['base_unit'],'note'=>$i['note'],'nutrients'=>$s['nutrients'],'allergens'=>$f['allergens']]; }
    $sum=sumNutrients($parts); $y=(float)$r['yield_grams']; $per100=[]; foreach ($sum['totals'] as $k=>$v) $per100[$k]=in_array($k,$sum['incomplete'],true)?null:round($v/$y*100,4);
    $portion=round($y/(int)$r['portions'],4);
    return $r+['items'=>$out,'totals'=>$sum['totals'],'incomplete'=>$sum['incomplete'],'per_100g'=>$per100,'portion_grams'=>$portion,'allergens'=>array_values(array_unique(array_merge([],...array_column($out,'allergens'))))];
}
function scaleRecipe(array $comp,string $amount,string $unit): array {
    $grams=$unit==='portion'?(float)$amount*$comp['portion_grams']:($unit==='g'?(float)$amount:fail(422,'Receitas aceitam gramas ou porções.'));
    $n=[]; foreach (NUTRIENTS as $k=>$_) $n[$k]=$comp['per_100g'][$k]===null?null:round($comp['per_100g'][$k]*$grams/100,4);
    return ['base_amount'=>round($grams,4),'base_unit'=>'g','amount_label'=>$unit==='portion'?"$amount porção(ões) (".rtrim(rtrim(number_format($comp['portion_grams'],2,'.',''),'0'),'.').' g cada)':"$amount g",'nutrients'=>$n];
}
function canFoods(array $c,bool $write=false): void {
    if ($write ? !can($c,'foods.manage') : !(can($c,'foods.manage') || can($c,'clinical.read'))) fail(403,'Você não tem permissão para a biblioteca de alimentos.','forbidden');
}
function foodInput(array $d): array {
    return ['name'=>text($d,'name',2,200),'food_group'=>text($d,'food_group',0,80),'base_unit'=>choice($d['base_unit']??'g',['g','ml']),'base_quantity'=>decimalValue($d['base_quantity']??'100','Quantidade de referência',0.01,100000,2),
        'nutrients_json'=>json(nutrientsValue($d['nutrients']??[])),'allergens'=>allergensValue($d['allergens']??[]),'source'=>text($d,'source',2,200),'source_version'=>text($d,'source_version',0,60),'source_code'=>text($d,'source_code',0,60)];
}
function portionsSave(array $c,int $food,mixed $list): void {
    if (!is_array($list)) return; $t=$c['tenant_id']; $keep=[];
    foreach (array_slice($list,0,30) as $p) {
        if (!is_array($p) || text($p,'label',0,100)==='') continue; $label=text($p,'label',2,100); $amount=decimalValue($p['amount']??'','Fator da medida '.$label,0.001,100000,3);
        $id=(int)(scalar('SELECT id FROM nu_food_portions WHERE tenant_id=? AND food_id=? AND label=?',[$t,$food,$label])?:0);
        if ($id) query('UPDATE nu_food_portions SET amount=? WHERE tenant_id=? AND id=?',[$amount,$t,$id]); else $id=insert('nu_food_portions',['tenant_id'=>$t,'food_id'=>$food,'label'=>$label,'amount'=>$amount]);
        $keep[]=$id;
    }
    // Medidas removidas: só saem se nenhum rascunho as referencia; versões publicadas guardam o fator usado.
    query('DELETE FROM nu_food_portions WHERE tenant_id=? AND food_id=?'.($keep?' AND id NOT IN ('.implode(',',$keep).')':''),[$t,$food]);
}
function foodsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='foods/catalog' && $method==='GET') { canFoods($c); return ['nutrients'=>array_map(fn($x)=>['label'=>$x[0],'unit'=>$x[1]],NUTRIENTS),'macros'=>MACROS,'allergens'=>ALERT_TAGS,'missing_marks'=>MISSING_MARKS]; }
    if ($route==='foods' && $method==='GET') {
        canFoods($c); [$p,$per,$off]=page($_GET,30); $q=text($_GET,'q',0,100); $where='tenant_id=?'; $args=[$t];
        if ($q!=='') { $where.=' AND (name LIKE ? OR food_group LIKE ? OR source_code=?)'; array_push($args,"%$q%","%$q%",$q); }
        if (($_GET['active']??'')==='1') $where.=' AND active=1';
        if (($_GET['group']??'')!=='') { $where.=' AND food_group=?'; $args[]=text($_GET,'group',0,80); }
        $total=(int)scalar("SELECT COUNT(*) FROM nu_foods WHERE $where",$args);
        $items=array_map('VC\\NU\\foodRow',rows("SELECT * FROM nu_foods WHERE $where ORDER BY active DESC,name LIMIT $per OFFSET $off",$args));
        $ports=$items?rows('SELECT id,food_id,label,amount FROM nu_food_portions WHERE tenant_id=? AND food_id IN ('.implode(',',array_map(fn($f)=>(int)$f['id'],$items)).') ORDER BY label',[$t]):[];
        foreach ($items as &$f) $f['portions']=array_values(array_filter($ports,fn($x)=>(int)$x['food_id']===(int)$f['id']));
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per,'groups'=>array_column(rows('SELECT DISTINCT food_group FROM nu_foods WHERE tenant_id=? AND food_group<>\'\' ORDER BY food_group',[$t]),'food_group')];
    }
    if (preg_match('#^foods/(\d+)$#',$route,$m) && $method==='GET') { canFoods($c); $f=foodsById($c,[(int)$m[1]])[(int)$m[1]]??fail(404,'Alimento não encontrado.','not_found'); $f['portions']=array_values($f['portions']??[]); return $f; }
    if (($route==='foods' || preg_match('#^foods/(\d+)$#',$route,$m)) && $method==='POST') {
        canFoods($c,true); $d=body(); $v=foodInput($d); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$d,$v,$active) {
            if (empty($m[1])) {
                if (scalar('SELECT 1 FROM nu_foods WHERE tenant_id=? AND source=? AND source_code=? AND name=?',[$t,$v['source'],$v['source_code'],$v['name']])) fail(409,'Já existe um alimento com este nome e fonte.');
                $id=insert('nu_foods',$v+['tenant_id'=>$t,'custom'=>1,'active'=>$active?1:0,'created_by'=>$c['id']]); portionsSave($c,$id,$d['portions']??[]); trail($c,'food.created','nu_food',$id); return ['id'=>$id];
            }
            $o=lockOwned($c,'nu_foods',(int)$m[1],'Alimento'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'O alimento foi alterado. Recarregue.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE nu_foods SET $sets,active=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$active?1:0,now(),$t,$o['id']]));
            if (array_key_exists('portions',$d)) portionsSave($c,(int)$o['id'],$d['portions']);
            trail($c,'food.updated','nu_food',(int)$o['id'],['version'=>(int)$o['version']+1]); return ['id'=>(int)$o['id']];
        });
    }
    /** Importação CSV (separador ; ou ,). Tudo ou nada: qualquer linha inválida cancela a importação e informa a linha. */
    if ($route==='foods/import' && $method==='POST') {
        canFoods($c,true);
        $source=text($_POST,'source',2,200); $version=text($_POST,'source_version',1,60);
        if (!flag($_POST,'license_confirmed')) fail(422,'Confirme que a clínica tem direito de uso da base importada.');
        $file=$_FILES['file']??null; if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size']>5*1024*1024) fail(422,'Envie um arquivo CSV de até 5 MB.');
        $raw=(string)file_get_contents($file['tmp_name']); if (str_starts_with($raw,"\xEF\xBB\xBF")) $raw=substr($raw,3);
        if (!mb_check_encoding($raw,'UTF-8')) $raw=mb_convert_encoding($raw,'UTF-8','Windows-1252');
        $lines=preg_split('/\r\n|\n|\r/',trim($raw)); if (count($lines)<2) fail(422,'O arquivo não tem linhas de dados.'); if (count($lines)>5001) fail(422,'Importe até 5.000 alimentos por arquivo.');
        $sep=substr_count($lines[0],';')>=substr_count($lines[0],',')?';':',';
        $head=array_map(fn($h)=>strtolower(trim($h)),str_getcsv($lines[0],$sep,'"','\\'));
        foreach (['name','base_unit','base_quantity'] as $req) if (!in_array($req,$head,true)) fail(422,"Coluna obrigatória ausente: $req.");
        $unknown=array_diff($head,array_merge(['name','food_group','base_unit','base_quantity','allergens','source_code'],array_keys(NUTRIENTS))); if ($unknown) fail(422,'Colunas não reconhecidas: '.implode(', ',$unknown).'.');
        $rows=[];
        foreach (array_slice($lines,1) as $n=>$line) {
            if (trim($line)==='') continue; $cols=str_getcsv($line,$sep,'"','\\'); if (count($cols)!==count($head)) fail(422,'Linha '.($n+2).': número de colunas diferente do cabeçalho.');
            $r=array_combine($head,$cols);
            try { $v=foodInput(['name'=>$r['name'],'food_group'=>$r['food_group']??'','base_unit'=>strtolower(trim($r['base_unit'])),'base_quantity'=>$r['base_quantity'],'nutrients'=>$r,'allergens'=>$r['allergens']??'','source'=>$source,'source_version'=>$version,'source_code'=>$r['source_code']??'']); }
            catch (\VC\ApiError $e) { fail(422,'Linha '.($n+2).': '.$e->getMessage()); }
            $rows[]=$v;
        }
        return write($c,function() use($c,$t,$rows,$source,$version) {
            $new=0; $updated=0;
            foreach ($rows as $v) {
                $id=scalar('SELECT id FROM nu_foods WHERE tenant_id=? AND source=? AND source_code=? AND name=?',[$t,$v['source'],$v['source_code'],$v['name']]);
                if ($id) { $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE nu_foods SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$id])); $updated++; }
                else { insert('nu_foods',$v+['tenant_id'=>$t,'custom'=>0,'created_by'=>$c['id']]); $new++; }
            }
            trail($c,'food.imported','nu_food',null,['source'=>$source,'version'=>$version,'new'=>$new,'updated'=>$updated]); return ['created'=>$new,'updated'=>$updated];
        });
    }
    // ---------- Receitas ----------
    if ($route==='recipes' && $method==='GET') {
        canFoods($c); $q=text($_GET,'q',0,100);
        $items=rows('SELECT id,name,yield_grams,portions,active,version FROM nu_recipes WHERE tenant_id=?'.($q!==''?' AND name LIKE ?':'').(($_GET['active']??'')==='1'?' AND active=1':'').' ORDER BY active DESC,name LIMIT 300',$q!==''?[$t,"%$q%"]:[$t]);
        return ['items'=>$items];
    }
    if (preg_match('#^recipes/(\d+)$#',$route,$m) && $method==='GET') { canFoods($c); owned($c,'nu_recipes',$m[1],'Receita'); return recipeComposition($c,(int)$m[1]); }
    if (($route==='recipes' || preg_match('#^recipes/(\d+)$#',$route,$m)) && $method==='POST') {
        canFoods($c,true); $d=body();
        $v=['name'=>text($d,'name',2,200),'yield_grams'=>decimalValue($d['yield_grams']??'','Rendimento (g)',1,100000,2),'portions'=>integer($d['portions']??1,1,500),'instructions'=>text($d,'instructions',0,6000),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        $items=[]; foreach (array_slice(is_array($d['items']??null)?$d['items']:[],0,60) as $i) { if (!is_array($i)) continue; $f=owned($c,'nu_foods',$i['food_id']??0,'Alimento'); $items[]=['food_id'=>(int)$f['id'],'amount'=>decimalValue($i['amount']??'','Quantidade de '.$f['name'],0.001,100000),'note'=>text($i,'note',0,160)]; }
        if (!$items) fail(422,'Inclua ao menos um ingrediente.');
        return write($c,function() use($c,$t,$m,$d,$v,$items) {
            if (empty($m[1])) $id=insert('nu_recipes',$v+['tenant_id'=>$t,'created_by'=>$c['id']]);
            else { $o=lockOwned($c,'nu_recipes',(int)$m[1],'Receita'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'A receita foi alterada. Recarregue.','version_conflict'); $id=(int)$o['id']; $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE nu_recipes SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$id])); query('DELETE FROM nu_recipe_items WHERE tenant_id=? AND recipe_id=?',[$t,$id]); }
            foreach ($items as $i) insert('nu_recipe_items',$i+['tenant_id'=>$t,'recipe_id'=>$id]);
            trail($c,empty($m[1])?'recipe.created':'recipe.updated','nu_recipe',$id); return ['id'=>$id];
        });
    }
    fail(404,'Operação não encontrada.');
}
