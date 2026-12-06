<?php
declare(strict_types=1);
// Prontuário fisioterapêutico: modelos de avaliação, avaliações e reavaliações com medidas, planos terapêuticos versionados,
// sessões realizadas, alta e linha do tempo. Todo conteúdo clínico é cifrado. Nenhuma inferência ou recomendação automática.
namespace VC\PH;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const SPECIALTIES=['ortopedica'=>'Ortopédica','esportiva'=>'Esportiva','neurologica'=>'Neurológica','respiratoria'=>'Respiratória','outra'=>'Outra'];
const MEASURE_TYPES=['pain'=>['Dor (0 a 10)','0-10',0,10],'rom'=>['Amplitude de movimento','graus',0,360],'strength'=>['Força muscular','grau',0,5],'balance'=>['Equilíbrio','pontos',0,1000],'functional'=>['Capacidade funcional','pontos',0,1000],'mobility'=>['Mobilidade','cm',0,1000],'numeric'=>['Medida numérica','',-100000,100000]];
const ASSESSMENT_FIELDS=['chief_complaint'=>3000,'history'=>6000,'antecedents'=>4000,'medications'=>3000,'contraindications'=>3000,'exams_note'=>3000,'patient_goals'=>3000,'functional_eval'=>6000,'physio_diagnosis'=>3000,'body_region'=>200,'laterality'=>20,'method'=>500,'notes'=>6000];
const SESSION_FIELDS=['techniques'=>4000,'parameters'=>4000,'response'=>4000,'complications'=>3000,'home_guidance'=>4000,'next_steps'=>3000,'notes'=>4000];
const PLAN_STATUS=['draft'=>['active','closed'],'active'=>['suspended','completed','closed'],'suspended'=>['active','completed','closed'],'completed'=>[],'closed'=>[]];

function fieldsValue(mixed $fields): array {
    if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields)>80) fail(422,'Inclua de 1 a 80 campos no modelo.');
    $keys=[]; $out=[];
    foreach ($fields as $f) {
        if (!is_array($f)) fail(422,'Campo inválido.');
        $key=text($f,'key',1,40); if (!preg_match('/^[a-z0-9_]+$/D',$key) || isset($keys[$key])) fail(422,'Use identificadores únicos com letras minúsculas, números e sublinhado.'); $keys[$key]=true;
        $type=choice($f['type']??'',['text','textarea','select','boolean','date']); $item=['key'=>$key,'label'=>text($f,'label',1,200),'type'=>$type,'required'=>flag($f,'required')];
        if ($type==='select') { $opts=$f['options']??[]; if (!is_array($opts) || !$opts || count($opts)>30) fail(422,'Campos de seleção precisam de 1 a 30 opções.'); $item['options']=array_values(array_map(fn($o)=>is_string($o)&&trim($o)!==''&&mb_strlen($o)<=100?trim($o):fail(422,'Opção inválida.'),$opts)); }
        $out[]=$item;
    }
    return $out;
}
function answersValue(array $fields,mixed $answers): array {
    if (!is_array($answers)) fail(422,'Respostas inválidas.');
    $out=[];
    foreach ($fields as $f) {
        $v=$answers[$f['key']]??null;
        if ($v===null || $v==='') { if ($f['required']) fail(422,'Responda: '.$f['label'],'validation',[$f['key']=>'Obrigatório.']); $out[$f['key']]=null; continue; }
        $out[$f['key']]=match($f['type']) {
            'text'=>is_string($v)&&mb_strlen($v)<=500?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'textarea'=>is_string($v)&&mb_strlen($v)<=5000?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'select'=>is_string($v)&&in_array($v,$f['options'],true)?$v:fail(422,'Opção inválida: '.$f['label']),
            'boolean'=>in_array($v,[true,false,'sim','nao','1','0'],true)?($v===true||$v==='sim'||$v==='1'):fail(422,'Resposta inválida: '.$f['label']),
            'date'=>dateValue($v),
        };
    }
    return $out;
}
function measuresDef(mixed $list): array {
    if ($list===null) return []; if (!is_array($list) || !array_is_list($list) || count($list)>60) fail(422,'Inclua até 60 medidas no modelo.');
    $out=[]; $keys=[];
    foreach ($list as $m) {
        if (!is_array($m)) fail(422,'Medida inválida.'); $key=text($m,'key',1,40); if (!preg_match('/^[a-z0-9_]+$/D',$key) || isset($keys[$key])) fail(422,'Use identificadores únicos de medida com letras minúsculas, números e sublinhado.'); $keys[$key]=true;
        $type=choice($m['type']??'',array_keys(MEASURE_TYPES)); [, $unit,$min,$max]=MEASURE_TYPES[$type];
        $out[]=['key'=>$key,'label'=>text($m,'label',1,160),'type'=>$type,'unit'=>$type==='numeric'||$type==='balance'||$type==='functional'||$type==='mobility'?(text($m,'unit',0,20)?:$unit):$unit,'instrument'=>text($m,'instrument',0,80),'sided'=>flag($m,'sided'),'min'=>$min,'max'=>$max];
    }
    return $out;
}
/** Medidas registradas: valor numérico validado na faixa do tipo, com unidade, instrumento, lado, contexto e autor. */
function measurementsValue(array $c,array $defs,mixed $items): array {
    if ($items===null) return []; if (!is_array($items) || count($items)>200) fail(422,'Medidas inválidas.');
    $byKey=array_column($defs,null,'key'); $out=[];
    foreach ($items as $i) {
        if (!is_array($i)) fail(422,'Medida inválida.');
        $raw=$i['value']??''; if ($raw===''||$raw===null) continue;
        $v=str_replace(',','.',trim((string)$raw)); if (!preg_match('/^-?\d{1,6}(\.\d{1,2})?$/D',$v)) fail(422,'Valor de medida inválido: use número com até duas casas.');
        $key=text($i,'key',1,40);
        if (isset($byKey[$key])) { $d=$byKey[$key]; $label=$d['label']; $type=$d['type']; $unit=$d['unit']; $instrument=$d['instrument']?:text($i,'instrument',0,80); $min=$d['min']; $max=$d['max']; }
        else { if (!preg_match('/^[a-z0-9_]+$/D',$key)) fail(422,'Identificador de medida inválido.'); $type=choice($i['type']??'numeric',array_keys(MEASURE_TYPES)); [$label0,$u0,$min,$max]=MEASURE_TYPES[$type]; $label=text($i,'label',1,160); $unit=in_array($type,['pain','rom','strength'],true)?$u0:text($i,'unit',0,20); $instrument=text($i,'instrument',0,80); }
        if ((float)$v<$min || (float)$v>$max) fail(422,"$label: valor fora da faixa permitida ($min a $max $unit).");
        $side=choice($i['side']??'',['','direito','esquerdo','bilateral','nao_se_aplica']);
        $out[]=['key'=>$key,'label'=>$label,'type'=>$type,'unit'=>$unit,'instrument'=>$instrument,'side'=>$side,'context'=>text($i,'context',0,200),'value'=>$v,'author_id'=>$c['id']];
    }
    return $out;
}
function assessmentPurpose(int $t,int $id,int $v): string { return "$t:ph_assessment:$id:$v"; }
function planPurpose(int $t,int $id,int $v): string { return "$t:ph_plan:$id:$v"; }
function sessionPurpose(int $t,int $id,int $v): string { return "$t:ph_session:$id:$v"; }
function assessmentContent(array $c,array $d,?array $tplVersion,int $patient,?int $plan): array {
    $src=$d['content']??[]; if (!is_array($src)) fail(422,'Conteúdo inválido.'); $out=[];
    foreach (ASSESSMENT_FIELDS as $k=>$max) $out[$k]=text($src,$k,0,$max);
    if ($out['laterality']!=='') choice($out['laterality'],['direito','esquerdo','bilateral','nao_se_aplica']);
    $out['answers']=$tplVersion?answersValue(json_decode($tplVersion['fields_json'],true),$d['answers']??[]):[];
    $out['measurements']=measurementsValue($c,$tplVersion?json_decode($tplVersion['measures_json'],true):[],$d['measurements']??[]);
    $out['goal_review']=[];
    if ($plan && is_array($d['goal_review']??null)) {
        $goals=array_column(planContent($c,(int)$plan)['objectives'],null,'id');
        foreach ($d['goal_review'] as $g) { if (!is_array($g) || !isset($goals[(string)($g['goal_id']??'')])) continue; $out['goal_review'][]=['goal_id'=>(string)$g['goal_id'],'status'=>choice($g['status']??'',['achieved','partial','not_achieved','not_assessed']),'note'=>text($g,'note',0,500)]; }
    }
    $disc=$d['discharge']??null; $out['discharge']=is_array($disc)?['reason'=>text($disc,'reason',0,1000),'guidance'=>text($disc,'guidance',0,3000),'referral'=>text($disc,'referral',0,1000)]:null;
    return $out;
}
function assessmentOwned(array $c,mixed $id,bool $write=false): array {
    $a=owned($c,'ph_assessments',$id,'Avaliação'); clinicalAccess($c,(int)$a['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$a['professional_id']!==$c['id']) fail(403,'Somente o fisioterapeuta responsável altera esta avaliação.','forbidden');
    return $a;
}
function planOwned(array $c,mixed $id,bool $write=false): array {
    $p=owned($c,'ph_treatment_plans',$id,'Plano terapêutico'); clinicalAccess($c,(int)$p['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && !isManager($c) && (int)$p['professional_id']!==$c['id']) fail(403,'Somente o fisioterapeuta responsável altera este plano.','forbidden');
    return $p;
}
function planContent(array $c,int $plan): array {
    $p=row('SELECT current_version FROM ph_treatment_plans WHERE tenant_id=? AND id=?',[$c['tenant_id'],$plan]); if (!$p) fail(404,'Plano não encontrado.');
    $v=row('SELECT encrypted_payload FROM ph_plan_versions WHERE tenant_id=? AND plan_id=? AND version=?',[$c['tenant_id'],$plan,$p['current_version']]);
    return json_decode(decrypt($v['encrypted_payload'],planPurpose($c['tenant_id'],$plan,(int)$p['current_version'])),true);
}
function planInput(array $d,?array $previous=null): array {
    $src=$d['content']??[]; if (!is_array($src)) fail(422,'Conteúdo inválido.');
    $objectives=$src['objectives']??[]; if (!is_array($objectives) || !$objectives || count($objectives)>30) fail(422,'Cadastre de 1 a 30 objetivos.');
    $existing=array_column($previous['objectives']??[],null,'id'); $out=[]; $n=count($existing);
    foreach ($objectives as $o) {
        if (!is_array($o)) fail(422,'Objetivo inválido.');
        $id=(string)($o['id']??''); if ($id==='' || !isset($existing[$id])) $id='g'.(++$n).bin2hex(random_bytes(2));
        $out[]=['id'=>$id,'text'=>text($o,'text',3,500),'indicator'=>text($o,'indicator',0,200),'target'=>text($o,'target',0,100),'deadline'=>dateValue($o['deadline']??null,true)];
    }
    return ['objectives'=>$out,'frequency'=>text($src,'frequency',0,200),'estimated_duration'=>text($src,'estimated_duration',0,200),'interventions'=>text($src,'interventions',0,6000),'precautions'=>text($src,'precautions',0,3000),'notes'=>text($src,'notes',0,4000),'discharge'=>$previous['discharge']??null];
}
function savePlanVersion(array $c,array $plan,array $content,string $status,string $reason): int {
    $t=$c['tenant_id']; $v=(int)$plan['current_version']+1;
    insert('ph_plan_versions',['tenant_id'=>$t,'plan_id'=>$plan['id'],'version'=>$v,'status'=>$status,'encrypted_payload'=>encrypt(json($content),planPurpose($t,(int)$plan['id'],$v)),'reason'=>$reason,'actor_id'=>$c['id']]);
    return $v;
}
function sessionContent(array $c,array $d): array {
    $src=$d['content']??[]; if (!is_array($src)) fail(422,'Conteúdo inválido.'); $out=[];
    foreach (SESSION_FIELDS as $k=>$max) $out[$k]=text($src,$k,0,$max);
    foreach (['pain_before','pain_after'] as $k) { $v=$src[$k]??null; $out[$k]=($v===null||$v==='')?null:integer($v,0,10); }
    $ex=$src['exercises']??[]; if (!is_array($ex) || count($ex)>40) fail(422,'Exercícios inválidos.'); $out['exercises']=[];
    foreach ($ex as $e) { if (!is_array($e)) fail(422,'Exercício inválido.'); $eid=idOrNull($e['exercise_id']??null); $name=$eid?(string)owned($c,'ph_exercises',$eid,'Exercício')['name']:text($e,'name',2,160);
        $out['exercises'][]=['exercise_id'=>$eid,'name'=>$name,'sets'=>text($e,'sets',0,20),'reps'=>text($e,'reps',0,20),'load'=>text($e,'load',0,40),'time'=>text($e,'time',0,40),'notes'=>text($e,'notes',0,300)]; }
    return $out;
}
function sessionOwned(array $c,mixed $id,bool $write=false): array {
    $s=owned($c,'ph_sessions',$id,'Sessão'); clinicalAccess($c,(int)$s['patient_id'],$write?'clinical.write':'clinical.read');
    if (!isManager($c) && (int)$s['professional_id']!==$c['id']) fail(403,'Somente o fisioterapeuta responsável acessa este registro.','forbidden');
    return $s;
}
/** Séries longitudinais: agrupa somente medidas compatíveis (mesma chave, unidade, instrumento e lado). Sem interpretação. */
function measureSeries(array $c,int $patient): array {
    $t=$c['tenant_id']; $groups=[];
    foreach (rows("SELECT id,kind,assessed_on,version,encrypted_payload FROM ph_assessments WHERE tenant_id=? AND patient_id=? AND status='final' ORDER BY assessed_on,id",[$t,$patient]) as $a) {
        $p=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        foreach ($p['measurements']??[] as $m) {
            $g=$m['key'].'|'.$m['unit'].'|'.$m['instrument'].'|'.$m['side'];
            $groups[$g]??=['key'=>$m['key'],'label'=>$m['label'],'type'=>$m['type'],'unit'=>$m['unit'],'instrument'=>$m['instrument'],'side'=>$m['side'],'points'=>[]];
            $groups[$g]['points'][]=['date'=>$a['assessed_on'],'value'=>$m['value'],'assessment_id'=>(int)$a['id'],'kind'=>$a['kind'],'context'=>$m['context']];
        }
    }
    foreach ($groups as &$g) { $f=$g['points'][0]; $l=end($g['points']); $g['first']=$f['value']; $g['last']=$l['value']; $g['difference']=count($g['points'])>1?number_format((float)$l['value']-(float)$f['value'],2,'.',''):null; }
    return array_values($groups);
}
function clinicalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Modelos de avaliação ----------
    if ($route==='assessments/templates' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT t.id,t.name,t.specialty,t.active,t.current_version,v.id version_id,v.fields_json,v.measures_json FROM ph_assessment_templates t JOIN ph_assessment_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.specialty,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); $i['measures']=json_decode($i['measures_json'],true); unset($i['fields_json'],$i['measures_json']); }
        return ['items'=>$items,'specialties'=>SPECIALTIES,'measure_types'=>array_map(fn($x)=>['label'=>$x[0],'unit'=>$x[1],'min'=>$x[2],'max'=>$x[3]],MEASURE_TYPES)];
    }
    if (($route==='assessments/templates' || preg_match('#^assessments/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'settings.manage') && !can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $name=text($d,'name',2,160); $sp=choice($d['specialty']??'',array_keys(SPECIALTIES)); $fields=($d['fields']??[])===[]?[]:fieldsValue($d['fields']); $measures=measuresDef($d['measures']??[]);
        if (!$fields && !$measures) fail(422,'Inclua ao menos um campo ou uma medida.'); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$sp,$fields,$measures,$active) {
            if (empty($m[1])) { $id=insert('ph_assessment_templates',['tenant_id'=>$t,'name'=>$name,'specialty'=>$sp,'active'=>$active?1:0]); insert('ph_assessment_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'measures_json'=>json($measures),'created_by'=>$c['id']]); trail($c,'assessment.template_created','ph_assessment_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'ph_assessment_templates',(int)$m[1],'Modelo'); $cur=row('SELECT fields_json,measures_json FROM ph_assessment_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$o['current_version']]);
            $v=(int)$o['current_version'];
            if (json_decode($cur['fields_json'],true)!==$fields || json_decode($cur['measures_json'],true)!==$measures) { $v++; insert('ph_assessment_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'fields_json'=>json($fields),'measures_json'=>json($measures),'created_by'=>$c['id']]); }
            query('UPDATE ph_assessment_templates SET name=?,specialty=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$sp,$active?1:0,$v,$t,$o['id']]);
            trail($c,'assessment.template_updated','ph_assessment_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Avaliações ----------
    if ($route==='assessments' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows('SELECT a.id,a.kind,a.specialty,a.assessed_on,a.status,a.version,a.plan_id,a.created_at,u.name professional_name,tp.title plan_title FROM ph_assessments a JOIN users u ON u.id=a.professional_id LEFT JOIN ph_treatment_plans tp ON tp.tenant_id=a.tenant_id AND tp.id=a.plan_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.assessed_on DESC,a.id DESC',[$t,$p])];
    }
    if ($route==='assessments' && $method==='POST') {
        $d=body(); $p=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        if (!$c['is_professional']) fail(403,'Somente fisioterapeutas registram avaliações.','forbidden');
        $kind=choice($d['kind']??'initial',['initial','reassessment','discharge']); $on=dateValue($d['assessed_on']??today($c)); if ($on>today($c)) fail(422,'A data da avaliação não pode estar no futuro.');
        $tplVersion=null; $sp=text($d,'specialty',0,40); if ($sp!=='') choice($sp,array_keys(SPECIALTIES));
        if (($d['template_id']??'')!=='' && $d['template_id']!==null) { $tp=owned($c,'ph_assessment_templates',$d['template_id'],'Modelo'); if (!$tp['active']) fail(422,'Modelo inativo.'); $tplVersion=row('SELECT * FROM ph_assessment_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); $sp=$tp['specialty']; }
        $plan=idOrNull($d['plan_id']??null); if ($plan) { $pl=owned($c,'ph_treatment_plans',$plan,'Plano'); if ((int)$pl['patient_id']!==(int)$p['id']) fail(422,'O plano é de outro paciente.'); }
        if ($kind!=='initial' && !$plan) fail(422,'Vincule a reavaliação ou a avaliação de alta ao plano terapêutico.');
        $content=assessmentContent($c,$d,$tplVersion,(int)$p['id'],$plan); $final=flag($d,'finalize');
        return write($c,function() use($c,$t,$p,$kind,$sp,$on,$tplVersion,$plan,$content,$final) {
            $id=insert('ph_assessments',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'template_version_id'=>$tplVersion['id']??null,'kind'=>$kind,'specialty'=>$sp,'assessed_on'=>$on,'plan_id'=>$plan,'encrypted_payload'=>'pending','created_by'=>$c['id']]);
            query('UPDATE ph_assessments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),assessmentPurpose($t,$id,1)),$t,$id]);
            if ($final) { insert('ph_assessment_revisions',['tenant_id'=>$t,'assessment_id'=>$id,'version'=>1,'encrypted_payload'=>encrypt(json($content),assessmentPurpose($t,$id,1)),'reason'=>'Finalização','actor_id'=>$c['id']]); query("UPDATE ph_assessments SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'assessment.created','ph_assessment',$id,['kind'=>$kind,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^assessments/(\d+)$#',$route,$m) && $method==='GET') {
        $a=assessmentOwned($c,$m[1]); $content=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        $tpl=$a['template_version_id']?row('SELECT v.version,v.fields_json,v.measures_json,t.name FROM ph_assessment_template_versions v JOIN ph_assessment_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$a['template_version_id']]):null;
        $goals=$a['plan_id']?planContent($c,(int)$a['plan_id'])['objectives']:[];
        write($c,fn()=>trail($c,'assessment.viewed','ph_assessment',(int)$a['id']));
        return ['id'=>(int)$a['id'],'patient_id'=>(int)$a['patient_id'],'kind'=>$a['kind'],'specialty'=>$a['specialty'],'assessed_on'=>$a['assessed_on'],'status'=>$a['status'],'version'=>(int)$a['version'],'plan_id'=>$a['plan_id'],'content'=>$content,
            'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true),'measures'=>json_decode($tpl['measures_json'],true)]:null,'plan_goals'=>$goals,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$a['professional_id']]),'can_edit'=>(int)$a['professional_id']===$c['id'] && can($c,'clinical.write'),
            'revisions'=>rows('SELECT r.version,r.reason,r.created_at,u.name actor_name FROM ph_assessment_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.assessment_id=? ORDER BY r.version',[$t,$a['id']])];
    }
    if (preg_match('#^assessments/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') {
        $a=assessmentOwned($c,$m[1]); $r=row('SELECT * FROM ph_assessment_revisions WHERE tenant_id=? AND assessment_id=? AND version=?',[$t,$a['id'],integer($m[2])]); if (!$r) fail(404,'Versão não encontrada.','not_found');
        return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$r['version'])),true)];
    }
    if (preg_match('#^assessments/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $a=assessmentOwned($c,$m[1],true); $a=lockOwned($c,'ph_assessments',(int)$a['id'],'Avaliação');
            if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A avaliação foi alterada. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') {
                if ($a['status']==='final') return ['status'=>'final','already'=>true];
                $plain=decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version']));
                insert('ph_assessment_revisions',['tenant_id'=>$t,'assessment_id'=>$a['id'],'version'=>$a['version'],'encrypted_payload'=>encrypt($plain,assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),'reason'=>'Finalização','actor_id'=>$c['id']]);
                query("UPDATE ph_assessments SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$a['id']]); trail($c,'assessment.finalized','ph_assessment',(int)$a['id']); return ['status'=>'final'];
            }
            $tplVersion=$a['template_version_id']?row('SELECT * FROM ph_assessment_template_versions WHERE tenant_id=? AND id=?',[$t,$a['template_version_id']]):null;
            $content=assessmentContent($c,$d,$tplVersion,(int)$a['patient_id'],$a['plan_id']?(int)$a['plan_id']:null);
            if ($action==='/revise') {
                if ($a['status']!=='final') fail(422,'Rascunhos são editados diretamente. Retificações valem para avaliações finalizadas.');
                $reason=text($d,'reason',5,500); $v=(int)$a['version']+1;
                insert('ph_assessment_revisions',['tenant_id'=>$t,'assessment_id'=>$a['id'],'version'=>$v,'encrypted_payload'=>encrypt(json($content),assessmentPurpose($t,(int)$a['id'],$v)),'reason'=>$reason,'actor_id'=>$c['id']]);
                query('UPDATE ph_assessments SET encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),assessmentPurpose($t,(int)$a['id'],$v)),$v,now(),$t,$a['id']]);
                trail($c,'assessment.revised','ph_assessment',(int)$a['id'],['version'=>$v]); return ['version'=>$v];
            }
            if ($a['status']==='final') fail(422,'Avaliação finalizada: use a retificação, que mantém o histórico.');
            query('UPDATE ph_assessments SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),now(),$t,$a['id']]);
            trail($c,'assessment.draft_saved','ph_assessment',(int)$a['id']); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/measures$#',$route,$m) && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p); return ['series'=>measureSeries($c,$p),'note'=>'Comparações apenas entre medidas com mesma unidade, instrumento e lado. Sem interpretação automática.'];
    }
    // ---------- Planos terapêuticos ----------
    if ($route==='plans' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows("SELECT tp.id,tp.title,tp.status,tp.planned_sessions,tp.reassessment_on,tp.started_on,tp.ended_on,tp.current_version,tp.version,u.name professional_name,(SELECT COUNT(*) FROM ph_sessions s WHERE s.tenant_id=tp.tenant_id AND s.plan_id=tp.id AND s.status='final') done_sessions,(SELECT COUNT(*) FROM ph_appointments a WHERE a.tenant_id=tp.tenant_id AND a.plan_id=tp.id AND a.status IN ('scheduled','confirmed')) scheduled_sessions FROM ph_treatment_plans tp JOIN users u ON u.id=tp.professional_id WHERE tp.tenant_id=? AND tp.patient_id=? ORDER BY tp.id DESC",[$t,$p])];
    }
    if ($route==='plans' && $method==='POST') {
        $d=body(); $p=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        if (!$c['is_professional']) fail(403,'Somente fisioterapeutas criam planos terapêuticos.','forbidden');
        $assessment=idOrNull($d['assessment_id']??null); if ($assessment) { $a=owned($c,'ph_assessments',$assessment,'Avaliação'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'A avaliação é de outro paciente.'); }
        $content=planInput($d); $title=text($d,'title',3,160); $planned=integer($d['planned_sessions']??0,0,500);
        $re=dateValue($d['reassessment_on']??null,true) ?? (new \DateTimeImmutable(today($c)))->modify('+'.tenantSettings($t)['default_reassessment_days'].' days')->format('Y-m-d');
        return write($c,function() use($c,$t,$p,$assessment,$content,$title,$planned,$re) {
            $id=insert('ph_treatment_plans',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'assessment_id'=>$assessment,'title'=>$title,'planned_sessions'=>$planned,'reassessment_on'=>$re,'current_version'=>1,'created_by'=>$c['id']]);
            insert('ph_plan_versions',['tenant_id'=>$t,'plan_id'=>$id,'version'=>1,'status'=>'draft','encrypted_payload'=>encrypt(json($content),planPurpose($t,$id,1)),'reason'=>'Criação','actor_id'=>$c['id']]);
            if ($assessment) query('UPDATE ph_assessments SET plan_id=COALESCE(plan_id,?) WHERE tenant_id=? AND id=?',[$id,$t,$assessment]);
            trail($c,'plan.created','ph_treatment_plan',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^plans/(\d+)$#',$route,$m) && $method==='GET') {
        $p=planOwned($c,$m[1]); $id=(int)$p['id']; write($c,fn()=>trail($c,'plan.viewed','ph_treatment_plan',$id));
        return $p+['content'=>planContent($c,$id),'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$p['professional_id']]),'transitions'=>PLAN_STATUS[$p['status']],
            'can_edit'=>can($c,'clinical.write') && (isManager($c) || (int)$p['professional_id']===$c['id']),
            'versions'=>rows('SELECT v.version,v.status,v.reason,v.created_at,u.name actor_name FROM ph_plan_versions v JOIN users u ON u.id=v.actor_id WHERE v.tenant_id=? AND v.plan_id=? ORDER BY v.version',[$t,$id]),
            'done_sessions'=>(int)scalar("SELECT COUNT(*) FROM ph_sessions WHERE tenant_id=? AND plan_id=? AND status='final'",[$t,$id]),
            'scheduled_sessions'=>(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND plan_id=? AND status IN ('scheduled','confirmed')",[$t,$id]),
            'missed_sessions'=>(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND plan_id=? AND status='no_show'",[$t,$id]),
            'assessments'=>rows('SELECT id,kind,assessed_on,status FROM ph_assessments WHERE tenant_id=? AND (plan_id=? OR id=?) ORDER BY assessed_on',[$t,$id,$p['assessment_id']??0])];
    }
    if (preg_match('#^plans/(\d+)/versions/(\d+)$#',$route,$m) && $method==='GET') {
        $p=planOwned($c,$m[1]); $v=row('SELECT * FROM ph_plan_versions WHERE tenant_id=? AND plan_id=? AND version=?',[$t,$p['id'],integer($m[2])]); if (!$v) fail(404,'Versão não encontrada.','not_found');
        return ['version'=>(int)$v['version'],'status'=>$v['status'],'reason'=>$v['reason'],'created_at'=>$v['created_at'],'content'=>json_decode(decrypt($v['encrypted_payload'],planPurpose($t,(int)$p['id'],(int)$v['version'])),true)];
    }
    if (preg_match('#^plans/(\d+)(/status)?$#',$route,$m) && $method==='POST') {
        $d=body(); $isStatus=!empty($m[2]);
        return write($c,function() use($c,$t,$m,$d,$isStatus) {
            $p=planOwned($c,$m[1],true); $p=lockOwned($c,'ph_treatment_plans',(int)$p['id'],'Plano');
            if ((int)$p['version']!==integer($d['version']??0)) fail(409,'O plano foi alterado por outra pessoa. Recarregue.','version_conflict');
            $current=planContent($c,(int)$p['id']);
            if (!$isStatus) {
                if (in_array($p['status'],['completed','closed'],true)) fail(422,'Planos encerrados não podem ser alterados.');
                $content=planInput($d,$current); $reason=text($d,'reason',0,500);
                if ($p['status']!=='draft' && mb_strlen($reason)<5) fail(422,'Justifique a alteração do plano (mínimo de 5 caracteres).');
                $v=savePlanVersion($c,$p,$content,$p['status'],$reason?:'Edição do rascunho');
                query('UPDATE ph_treatment_plans SET title=?,planned_sessions=?,reassessment_on=?,current_version=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[text($d,'title',3,160),integer($d['planned_sessions']??$p['planned_sessions'],0,500),dateValue($d['reassessment_on']??null,true),$v,now(),$t,$p['id']]);
                trail($c,'plan.updated','ph_treatment_plan',(int)$p['id'],['version'=>$v]); return ['version'=>$v];
            }
            $to=choice($d['status']??'',['active','suspended','completed','closed']);
            if (!in_array($to,PLAN_STATUS[$p['status']],true)) fail(422,'Mudança de estado não permitida para o plano.');
            $reason=text($d,'reason',$to==='active'&&$p['status']==='draft'?0:5,500);
            $content=$current;
            if (in_array($to,['completed','closed'],true)) {
                $disc=$d['discharge']??[]; if (!is_array($disc)) fail(422,'Dados de alta inválidos.');
                $final=idOrNull($disc['final_assessment_id']??null); if ($final) { $fa=owned($c,'ph_assessments',$final,'Avaliação final'); if ((int)$fa['patient_id']!==(int)$p['patient_id']) fail(422,'A avaliação final é de outro paciente.'); }
                if ($to==='completed' && !$final) fail(422,'Para registrar alta, vincule a avaliação final.');
                $content['discharge']=['type'=>$to==='completed'?'alta':'interrupcao','reason'=>$reason,'final_assessment_id'=>$final,'guidance'=>text($disc,'guidance',0,3000),'referral'=>text($disc,'referral',0,1000),'date'=>today($c)];
                if (scalar("SELECT 1 FROM ph_appointments WHERE tenant_id=? AND plan_id=? AND status IN ('scheduled','confirmed') AND start_at>? LIMIT 1",[$t,$p['id'],now()])) fail(409,'Há sessões futuras vinculadas ao plano. Cancele ou desvincule antes de encerrar.');
            }
            $v=savePlanVersion($c,$p,$content,$to,$reason?:'Ativação');
            $started=$p['started_on']??($to==='active'?today($c):null); $ended=in_array($to,['completed','closed'],true)?today($c):$p['ended_on'];
            query('UPDATE ph_treatment_plans SET status=?,current_version=?,version=version+1,started_on=?,ended_on=?,updated_at=? WHERE tenant_id=? AND id=?',[$to,$v,$started,$ended,now(),$t,$p['id']]);
            trail($c,'plan.status','ph_treatment_plan',(int)$p['id'],['from'=>$p['status'],'to'=>$to]); return ['status'=>$to,'version'=>$v];
        });
    }
    // ---------- Sessões realizadas ----------
    if ($route==='sessions' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $where='s.tenant_id=? AND s.patient_id=?'; $args=[$t,$p]; if (!isManager($c)) { $where.=' AND s.professional_id=?'; $args[]=$c['id']; }
        if (($_GET['plan_id']??'')!=='') { $where.=' AND s.plan_id=?'; $args[]=integer($_GET['plan_id']); }
        return ['items'=>rows("SELECT s.id,s.session_on,s.status,s.version,s.plan_id,s.appointment_id,s.duration_minutes,u.name professional_name,tp.title plan_title FROM ph_sessions s JOIN users u ON u.id=s.professional_id LEFT JOIN ph_treatment_plans tp ON tp.tenant_id=s.tenant_id AND tp.id=s.plan_id WHERE $where ORDER BY s.session_on DESC,s.id DESC",$args)];
    }
    if ($route==='sessions' && $method==='POST') {
        $d=body(); $p=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        if (!$c['is_professional']) fail(403,'Somente fisioterapeutas registram sessões.','forbidden');
        $appointment=idOrNull($d['appointment_id']??null); $plan=idOrNull($d['plan_id']??null); $on=dateValue($d['session_on']??today($c)); $duration=($d['duration_minutes']??'')===''?null:integer($d['duration_minutes'],1,720);
        if ($appointment) { $a=owned($c,'ph_appointments',$appointment,'Agendamento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O agendamento é de outro paciente.'); if (in_array($a['status'],['canceled','no_show','rescheduled'],true)) fail(422,'Agendamento cancelado ou com falta: não há sessão realizada.'); if (!isManager($c) && (int)$a['professional_id']!==$c['id']) fail(403,'O agendamento pertence a outro fisioterapeuta.','forbidden'); $plan=$plan??($a['plan_id']?(int)$a['plan_id']:null); $on=utcToLocal($c,$a['start_at'])->format('Y-m-d'); $duration=$duration??intdiv(strtotime($a['end_at'].' UTC')-strtotime($a['start_at'].' UTC'),60); }
        if ($on>today($c)) fail(422,'Não é possível registrar sessão futura como realizada.');
        if ($plan) { $pl=owned($c,'ph_treatment_plans',$plan,'Plano'); if ((int)$pl['patient_id']!==(int)$p['id']) fail(422,'O plano é de outro paciente.'); if (!in_array($pl['status'],['active','suspended'],true)) fail(422,'O plano não está ativo.'); }
        $content=sessionContent($c,$d); $final=flag($d,'finalize');
        return write($c,function() use($c,$t,$p,$appointment,$plan,$on,$duration,$content,$final) {
            if ($appointment && scalar('SELECT id FROM ph_sessions WHERE tenant_id=? AND appointment_id=?',[$t,$appointment])) fail(409,'Este agendamento já possui registro de sessão.');
            $id=insert('ph_sessions',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment,'plan_id'=>$plan,'session_on'=>$on,'duration_minutes'=>$duration,'encrypted_payload'=>'pending','created_by'=>$c['id']]);
            query('UPDATE ph_sessions SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),sessionPurpose($t,$id,1)),$t,$id]);
            if ($final) { insert('ph_session_revisions',['tenant_id'=>$t,'session_id'=>$id,'version'=>1,'encrypted_payload'=>encrypt(json($content),sessionPurpose($t,$id,1)),'reason'=>'Finalização','actor_id'=>$c['id']]); query("UPDATE ph_sessions SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'session.created','ph_session',$id,['final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^sessions/(\d+)$#',$route,$m) && $method==='GET') {
        $s=sessionOwned($c,$m[1]); $content=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version'])),true);
        write($c,fn()=>trail($c,'session.viewed','ph_session',(int)$s['id']));
        $meta=row('SELECT u.name professional_name,pt.name patient_name,tp.title plan_title FROM ph_sessions s JOIN users u ON u.id=s.professional_id JOIN ph_patients pt ON pt.tenant_id=s.tenant_id AND pt.id=s.patient_id LEFT JOIN ph_treatment_plans tp ON tp.tenant_id=s.tenant_id AND tp.id=s.plan_id WHERE s.tenant_id=? AND s.id=?',[$t,$s['id']]);
        return ['id'=>(int)$s['id'],'patient_id'=>(int)$s['patient_id'],'plan_id'=>$s['plan_id'],'appointment_id'=>$s['appointment_id'],'session_on'=>$s['session_on'],'duration_minutes'=>$s['duration_minutes'],'status'=>$s['status'],'version'=>(int)$s['version'],'content'=>$content,
            'can_edit'=>(int)$s['professional_id']===$c['id'] && can($c,'clinical.write'),'revisions'=>rows('SELECT r.version,r.reason,r.created_at,u.name actor_name FROM ph_session_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.session_id=? ORDER BY r.version',[$t,$s['id']])]+$meta;
    }
    if (preg_match('#^sessions/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') {
        $s=sessionOwned($c,$m[1]); $r=row('SELECT * FROM ph_session_revisions WHERE tenant_id=? AND session_id=? AND version=?',[$t,$s['id'],integer($m[2])]); if (!$r) fail(404,'Versão não encontrada.','not_found');
        return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$r['version'])),true)];
    }
    if (preg_match('#^sessions/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $s=sessionOwned($c,$m[1],true); $s=lockOwned($c,'ph_sessions',(int)$s['id'],'Sessão');
            if ((int)$s['professional_id']!==$c['id']) fail(403,'Somente o fisioterapeuta responsável altera o registro.','forbidden');
            if ((int)$s['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') {
                if ($s['status']==='final') return ['status'=>'final','already'=>true];
                $plain=decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version']));
                insert('ph_session_revisions',['tenant_id'=>$t,'session_id'=>$s['id'],'version'=>$s['version'],'encrypted_payload'=>encrypt($plain,sessionPurpose($t,(int)$s['id'],(int)$s['version'])),'reason'=>'Finalização','actor_id'=>$c['id']]);
                query("UPDATE ph_sessions SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$s['id']]); trail($c,'session.finalized','ph_session',(int)$s['id']); return ['status'=>'final'];
            }
            $content=sessionContent($c,$d);
            if ($action==='/revise') {
                if ($s['status']!=='final') fail(422,'Rascunhos são editados diretamente. Retificações valem para registros finalizados.');
                $reason=text($d,'reason',5,500); $v=(int)$s['version']+1;
                insert('ph_session_revisions',['tenant_id'=>$t,'session_id'=>$s['id'],'version'=>$v,'encrypted_payload'=>encrypt(json($content),sessionPurpose($t,(int)$s['id'],$v)),'reason'=>$reason,'actor_id'=>$c['id']]);
                query('UPDATE ph_sessions SET encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),sessionPurpose($t,(int)$s['id'],$v)),$v,now(),$t,$s['id']]);
                trail($c,'session.revised','ph_session',(int)$s['id'],['version'=>$v]); return ['version'=>$v];
            }
            if ($s['status']==='final') fail(422,'Registro finalizado: use a retificação, que mantém o histórico.');
            query('UPDATE ph_sessions SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),sessionPurpose($t,(int)$s['id'],(int)$s['version'])),now(),$t,$s['id']]);
            trail($c,'session.draft_saved','ph_session',(int)$s['id']); return ['saved'=>true];
        });
    }
    // ---------- Linha do tempo do prontuário ----------
    if ($route==='record' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p); $own=isManager($c)?'':' AND x.professional_id='.(int)$c['id'];
        $items=array_merge(
            rows("SELECT 'assessment' type,x.id,x.assessed_on date,x.kind sub,x.status,u.name author FROM ph_assessments x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'plan' type,x.id,DATE(x.created_at) date,x.status sub,x.status,u.name author,x.title FROM ph_treatment_plans x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'session' type,x.id,x.session_on date,'' sub,x.status,u.name author FROM ph_sessions x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?$own",[$t,$p]),
            can($c,'documents')?rows("SELECT 'document' type,x.id,DATE(x.created_at) date,x.kind sub,x.status,u.name author,x.title FROM ph_documents x JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=? AND x.voided_at IS NULL",[$t,$p]):[],
            can($c,'attachments')?rows("SELECT 'attachment' type,x.id,x.taken_on date,x.category sub,'' status,u.name author,x.title FROM ph_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL",[$t,$p]):[]
        );
        usort($items,fn($a,$b)=>[$b['date'],$b['type']]<=>[$a['date'],$a['type']]);
        return ['items'=>$items];
    }
    if ($route==='record/pdf' && $method==='GET') {
        $p=owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id']); $pid=(int)$p['id'];
        if (!isManager($c) && !scalar('SELECT 1 FROM ph_treatment_plans WHERE tenant_id=? AND patient_id=? AND professional_id=? UNION SELECT 1 FROM ph_assessments WHERE tenant_id=? AND patient_id=? AND professional_id=? LIMIT 1',[$t,$pid,$c['id'],$t,$pid,$c['id']])) fail(403,'Somente o gestor ou o fisioterapeuta responsável exporta o prontuário.','forbidden');
        $labels=['initial'=>'Avaliação inicial','reassessment'=>'Reavaliação','discharge'=>'Avaliação de alta']; $fl=['chief_complaint'=>'Queixa principal','history'=>'História','antecedents'=>'Antecedentes','medications'=>'Medicações informadas','contraindications'=>'Contraindicações','exams_note'=>'Exames','patient_goals'=>'Objetivos do paciente','functional_eval'=>'Avaliação funcional','physio_diagnosis'=>'Diagnóstico fisioterapêutico (registrado pelo profissional)','body_region'=>'Região','laterality'=>'Lateralidade','method'=>'Método','notes'=>'Observações'];
        $html='<h1>Prontuário fisioterapêutico</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).($p['birth_date']?' · Nasc. '.esc(brDate($p['birth_date'])):'').' · Exportado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p><p class="muted">Contém somente registros finalizados, na versão vigente. Versões anteriores ficam no histórico do sistema.</p>';
        foreach (rows("SELECT a.*,u.name author,m.professional_registration reg FROM ph_assessments a JOIN users u ON u.id=a.professional_id JOIN ph_memberships m ON m.tenant_id=a.tenant_id AND m.user_id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? AND a.status='final' ORDER BY a.assessed_on,a.id",[$t,$pid]) as $a) {
            $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
            $html.='<h2>'.esc($labels[$a['kind']]).' · '.esc(brDate($a['assessed_on'])).' · v'.(int)$a['version'].'</h2><p class="muted">'.esc($a['author']).($a['reg']?' · '.esc($a['reg']):'').'</p><table>';
            foreach ($fl as $k=>$l) if (($x[$k]??'')!=='') $html.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
            $html.='</table>';
            if ($x['measurements']) { $html.='<table><tr><th>Medida</th><th>Valor</th><th>Unidade</th><th>Instrumento</th><th>Lado</th><th>Contexto</th></tr>'; foreach ($x['measurements'] as $mm) $html.='<tr><td>'.esc($mm['label']).'</td><td>'.esc($mm['value']).'</td><td>'.esc($mm['unit']).'</td><td>'.esc($mm['instrument']).'</td><td>'.esc($mm['side']).'</td><td>'.esc($mm['context']).'</td></tr>'; $html.='</table>'; }
        }
        foreach (rows('SELECT tp.*,u.name author FROM ph_treatment_plans tp JOIN users u ON u.id=tp.professional_id WHERE tp.tenant_id=? AND tp.patient_id=? AND tp.status<>? ORDER BY tp.id',[$t,$pid,'draft']) as $pl) {
            $x=planContent($c,(int)$pl['id']); $html.='<h2>Plano terapêutico: '.esc($pl['title']).' ('.esc($pl['status']).') · v'.(int)$pl['current_version'].'</h2><p class="muted">'.esc($pl['author']).' · Sessões previstas: '.(int)$pl['planned_sessions'].' · Reavaliação: '.esc(brDate($pl['reassessment_on'])).'</p><ul>';
            foreach ($x['objectives'] as $o) $html.='<li>'.esc($o['text']).($o['indicator']?' — indicador: '.esc($o['indicator']):'').($o['target']?' · meta: '.esc($o['target']):'').'</li>';
            $html.='</ul><p><strong>Frequência:</strong> '.esc($x['frequency']).' · <strong>Duração estimada:</strong> '.esc($x['estimated_duration']).'</p><p><strong>Intervenções planejadas:</strong> '.nl2br(esc($x['interventions'])).'</p><p><strong>Precauções:</strong> '.nl2br(esc($x['precautions'])).'</p>';
            if ($x['discharge']) $html.='<div class="box"><strong>'.($x['discharge']['type']==='alta'?'Alta':'Interrupção').' em '.esc(brDate($x['discharge']['date'])).':</strong> '.esc($x['discharge']['reason']).'<br>Orientações: '.nl2br(esc($x['discharge']['guidance'])).'<br>Encaminhamento: '.esc($x['discharge']['referral']).'</div>';
        }
        $sl=['techniques'=>'Técnicas','parameters'=>'Parâmetros','response'=>'Resposta do paciente','complications'=>'Intercorrências','home_guidance'=>'Orientações domiciliares','next_steps'=>'Próximos passos','notes'=>'Observações'];
        $html.='<h2>Sessões realizadas</h2>';
        foreach (rows("SELECT s.*,u.name author FROM ph_sessions s JOIN users u ON u.id=s.professional_id WHERE s.tenant_id=? AND s.patient_id=? AND s.status='final' ORDER BY s.session_on,s.id",[$t,$pid]) as $s) {
            $x=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version'])),true);
            $html.='<div class="box"><strong>'.esc(brDate($s['session_on'])).'</strong> · '.esc($s['author']).' · v'.(int)$s['version'].($x['pain_before']!==null?' · Dor antes '.(int)$x['pain_before']:'').($x['pain_after']!==null?' / depois '.(int)$x['pain_after']:'').'<br>';
            foreach ($sl as $k=>$l) if (($x[$k]??'')!=='') $html.='<strong>'.esc($l).':</strong> '.nl2br(esc($x[$k])).'<br>';
            if ($x['exercises']) $html.='<strong>Exercícios:</strong> '.esc(implode('; ',array_map(fn($e)=>$e['name'].($e['sets']?' '.$e['sets'].'x'.$e['reps']:'').($e['load']?' '.$e['load']:''),$x['exercises'])));
            $html.='</div>';
        }
        $html.='<p class="muted" style="margin-top:20px">Documento gerado pelo Vortexis Physio. Não possui assinatura digital certificada. Requisitos de prontuário e assinatura devem ser validados conforme normas do COFFITO/CREFITO.</p>';
        write($c,fn()=>trail($c,'record.pdf_exported','ph_patient',$pid));
        sendFile(pdfBytes($html),'application/pdf','prontuario-'.$pid.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
