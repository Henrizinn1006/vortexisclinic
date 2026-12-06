<?php
declare(strict_types=1);
// Avaliação antropométrica e evolução: medidas com unidade, método e equipamento; estimativas com método escolhido
// pelo nutricionista, parâmetros explícitos e limitações. Nenhuma classificação clínica automática.
namespace VC\NU;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

/** Medidas: rótulo, unidade e faixa física plausível. Zero é um valor válido; campo vazio significa ausente. */
const MEASURES=[
    'weight_kg'=>['Peso','kg',0.5,500,'basic'],'height_cm'=>['Estatura','cm',20,250,'basic'],
    'waist_cm'=>['Circunferência da cintura','cm',1,300,'circ'],'hip_cm'=>['Circunferência do quadril','cm',1,300,'circ'],'abdomen_cm'=>['Circunferência abdominal','cm',1,300,'circ'],
    'arm_cm'=>['Circunferência do braço','cm',1,120,'circ'],'calf_cm'=>['Circunferência da panturrilha','cm',1,120,'circ'],'neck_cm'=>['Circunferência do pescoço','cm',1,100,'circ'],
    'thigh_circ_cm'=>['Circunferência da coxa','cm',1,150,'circ'],'chest_circ_cm'=>['Circunferência do tórax','cm',1,250,'circ'],
    'sf_triceps_mm'=>['Dobra tricipital','mm',0,100,'skinfold'],'sf_biceps_mm'=>['Dobra bicipital','mm',0,100,'skinfold'],'sf_subscapular_mm'=>['Dobra subescapular','mm',0,100,'skinfold'],
    'sf_suprailiac_mm'=>['Dobra suprailíaca','mm',0,100,'skinfold'],'sf_abdominal_mm'=>['Dobra abdominal','mm',0,100,'skinfold'],'sf_thigh_mm'=>['Dobra da coxa','mm',0,100,'skinfold'],
    'sf_chest_mm'=>['Dobra peitoral','mm',0,100,'skinfold'],'sf_midaxillary_mm'=>['Dobra axilar média','mm',0,100,'skinfold'],'sf_calf_mm'=>['Dobra da panturrilha','mm',0,100,'skinfold'],
    'body_fat_pct'=>['Gordura corporal medida','%',0,80,'composition'],'fat_mass_kg'=>['Massa gorda medida','kg',0,300,'composition'],'lean_mass_kg'=>['Massa livre de gordura medida','kg',0,300,'composition'],
    'muscle_mass_kg'=>['Massa muscular medida','kg',0,200,'composition'],'body_water_pct'=>['Água corporal medida','%',0,100,'composition'],'visceral_fat_level'=>['Gordura visceral (nível do equipamento)','nível',0,60,'composition'],
    'phase_angle_deg'=>['Ângulo de fase','graus',0,20,'composition'],
];
const POPULATIONS=['adult'=>'Adulto','elderly'=>'Pessoa idosa','child_adolescent'=>'Criança ou adolescente','pregnant'=>'Gestante','lactating'=>'Lactante'];
/** Métodos de estimativa: população e faixa etária em que a equação foi validada. Fora disso o sistema recusa o cálculo. */
const FAT_METHODS=['jackson_pollock_3_siri'=>['Jackson & Pollock (3 dobras) + Siri',['adult'],'male'=>[18,61],'female'=>[18,55]]];
const BMR_METHODS=['mifflin_st_jeor_1990'=>['Mifflin-St Jeor (1990)',['adult','elderly'],19,78],'harris_benedict_roza_1984'=>['Harris-Benedict revisada por Roza & Shizgal (1984)',['adult','elderly'],18,120],'manual'=>['Valor informado pelo nutricionista',['adult','elderly','child_adolescent','pregnant','lactating'],0,130]];
const FORMULA_VERSION='nu-calc-1';
const GOAL_STATUS=['active'=>'Em acompanhamento','achieved'=>'Atingida','partial'=>'Parcialmente atingida','not_achieved'=>'Não atingida','canceled'=>'Cancelada'];

function numberValue(mixed $raw,string $label,float $min,float $max,int $decimals=2): ?string {
    if ($raw===null || $raw==='') return null; // ausente
    $v=str_replace(',','.',trim((string)$raw));
    if (!preg_match('/^\d{1,4}(\.\d{1,'.$decimals.'})?$/D',$v)) fail(422,"$label: use número com até $decimals casas decimais.");
    if ((float)$v<$min || (float)$v>$max) fail(422,"$label: valor fora da faixa aceita ($min a $max).");
    return $v;
}
function fmt(float $v,int $d): string { return number_format(round($v,$d),$d,'.',''); }
function ageAt(?string $birth,string $on): ?int { if (!$birth) return null; $b=new \DateTimeImmutable($birth); return (int)$b->diff(new \DateTimeImmutable($on))->y; }

/** IMC = peso (kg) / estatura (m)². Cálculo puro; a interpretação é do nutricionista. */
function bmi(string $weight,string $heightCm): string { $h=(float)$heightCm/100; return fmt((float)$weight/($h*$h),2); }
/** Densidade corporal por Jackson & Pollock (3 dobras) e % de gordura pela equação de Siri (495/D − 450). */
function jacksonPollock3(string $sex,int $age,float $sum): array {
    $d=$sex==='male'?1.10938-0.0008267*$sum+0.0000016*$sum*$sum-0.0002574*$age:1.0994921-0.0009929*$sum+0.0000023*$sum*$sum-0.0001392*$age;
    return ['density'=>fmt($d,5),'value'=>fmt(495/$d-450,2)];
}
function mifflin(string $sex,float $w,float $hCm,int $age): string { return fmt(10*$w+6.25*$hCm-5*$age+($sex==='male'?5:-161),2); }
function harrisRoza(string $sex,float $w,float $hCm,int $age): string { return fmt($sex==='male'?88.362+13.397*$w+4.799*$hCm-5.677*$age:447.593+9.247*$w+3.098*$hCm-4.330*$age,2); }

function assessmentContent(array $c,array $patient,string $on,array $d): array {
    $population=choice($d['population']??'adult',array_keys(POPULATIONS));
    $age=($d['age_years']??'')!==''?integer($d['age_years'],0,130):ageAt($patient['birth_date'],$on);
    $sex=choice($d['sex_for_equations']??'',['','female','male']);
    $src=is_array($d['measures']??null)?$d['measures']:[]; $measures=[];
    foreach (MEASURES as $k=>[$label,$unit,$min,$max]) {
        $m=$src[$k]??null; $raw=is_array($m)?($m['value']??null):$m;
        $v=numberValue($raw,$label,$min,$max); if ($v===null) continue;
        $measures[$k]=['value'=>$v,'unit'=>$unit,'method'=>is_array($m)?text($m,'method',0,120):'','equipment'=>is_array($m)?text($m,'equipment',0,120):''];
    }
    $extra=[]; foreach (array_slice(is_array($d['extra']??null)?$d['extra']:[],0,20) as $x) { if (!is_array($x) || ($x['value']??'')==='') continue; $extra[]=['label'=>text($x,'label',2,80),'unit'=>text($x,'unit',0,20),'value'=>numberValue($x['value'],text($x,'label',2,80),0,100000)]; }
    $calc=[];
    if (isset($measures['weight_kg'],$measures['height_cm'])) {
        $calc['bmi']=['value'=>bmi($measures['weight_kg']['value'],$measures['height_cm']['value']),'unit'=>'kg/m²','formula'=>'peso (kg) ÷ estatura (m)²','version'=>FORMULA_VERSION,'estimate'=>false,
            'limitations'=>$population==='child_adolescent'?'Em crianças e adolescentes o IMC deve ser avaliado por curvas de IMC para idade e sexo, que o sistema não aplica.':($population==='pregnant'?'Na gestação, a avaliação do IMC depende da idade gestacional e de curvas específicas, que o sistema não aplica.':'Não diferencia massa magra e gordura.')];
    }
    $fm=text($d,'fat_method',0,40);
    if ($fm!=='') {
        $def=FAT_METHODS[$fm]??fail(422,'Método de composição corporal inválido.');
        if (!in_array($population,$def[1],true)) fail(422,$def[0].' não se aplica à população selecionada ('.POPULATIONS[$population].').');
        if ($sex==='') fail(422,'Informe o sexo usado na equação para estimar a gordura corporal.');
        if ($age===null) fail(422,'Informe a idade usada na equação.');
        [$lo,$hi]=$def[$sex]; if ($age<$lo || $age>$hi) fail(422,"{$def[0]} foi validada para $lo a $hi anos neste sexo. Use outro método ou registre a medida de equipamento.");
        $sites=$sex==='male'?['sf_chest_mm','sf_abdominal_mm','sf_thigh_mm']:['sf_triceps_mm','sf_suprailiac_mm','sf_thigh_mm'];
        foreach ($sites as $k) if (!isset($measures[$k])) fail(422,'Para este método informe: '.implode(', ',array_map(fn($x)=>MEASURES[$x][0],$sites)).'.');
        $sum=array_sum(array_map(fn($k)=>(float)$measures[$k]['value'],$sites)); $r=jacksonPollock3($sex,$age,$sum);
        $calc['body_fat']=['method'=>$fm,'method_label'=>$def[0],'params'=>['sexo'=>$sex,'idade'=>$age,'soma_dobras_mm'=>fmt($sum,2),'dobras'=>$sites],'density'=>$r['density'],'value'=>$r['value'],'unit'=>'%','version'=>FORMULA_VERSION,'estimate'=>true,
            'limitations'=>'Estimativa por equação de regressão; depende da técnica de medida, do adipômetro e da semelhança com a população de validação.'];
    }
    $bm=text($d,'bmr_method',0,40);
    if ($bm!=='') {
        $def=BMR_METHODS[$bm]??fail(422,'Método de gasto energético inválido.');
        if (!in_array($population,$def[1],true)) fail(422,$def[0].' não se aplica à população selecionada ('.POPULATIONS[$population].'). Use um método específico e informe o valor manualmente.');
        if ($bm==='manual') { $value=numberValue($d['bmr_manual']??'','Gasto energético basal informado',1,10000); if ($value===null) fail(422,'Informe o gasto energético basal e a referência usada.'); $params=['referencia'=>text($d,'bmr_reference',3,200)]; }
        else {
            if (!isset($measures['weight_kg'],$measures['height_cm'])) fail(422,'Informe peso e estatura para estimar o gasto energético basal.');
            if ($sex==='') fail(422,'Informe o sexo usado na equação.'); if ($age===null) fail(422,'Informe a idade usada na equação.');
            if ($age<$def[2] || $age>$def[3]) fail(422,"{$def[0]} foi validada para {$def[2]} a {$def[3]} anos.");
            $w=(float)$measures['weight_kg']['value']; $h=(float)$measures['height_cm']['value'];
            $value=$bm==='mifflin_st_jeor_1990'?mifflin($sex,$w,$h,$age):harrisRoza($sex,$w,$h,$age); $params=['sexo'=>$sex,'idade'=>$age,'peso_kg'=>$measures['weight_kg']['value'],'estatura_cm'=>$measures['height_cm']['value']];
        }
        $calc['bmr']=['method'=>$bm,'method_label'=>$def[0],'params'=>$params,'value'=>$value,'unit'=>'kcal/dia','version'=>FORMULA_VERSION,'estimate'=>true,'limitations'=>'Estimativa populacional; pode diferir do gasto medido (ex.: calorimetria).'];
        $af=numberValue($d['activity_factor']??'','Fator de atividade',1,2.5,3);
        if ($af!==null) $calc['tee']=['method'=>'bmr_x_activity','method_label'=>'GEB × fator de atividade definido pelo nutricionista','params'=>['geb'=>$value,'fator_atividade'=>$af],'value'=>fmt((float)$value*(float)$af,2),'unit'=>'kcal/dia','version'=>FORMULA_VERSION,'estimate'=>true,'limitations'=>'O fator de atividade é escolhido pelo profissional.'];
    }
    return ['population'=>$population,'age_years'=>$age,'sex_for_equations'=>$sex,'measures'=>$measures,'extra'=>$extra,'calculations'=>$calc,'notes'=>text($d,'notes',0,4000)];
}
function assessmentPurpose(int $t,int $id,int $v): string { return "$t:nu_assessment:$id:$v"; }
function goalPurpose(int $t,int $id,int $v): string { return "$t:nu_goal:$id:$v"; }

/** Séries por data com valores reais e unidades. Medidas e estimativas ficam separadas; nenhuma classificação. */
function measureSeries(array $c,int $patient,?string $from=null,?string $to=null): array {
    $t=$c['tenant_id']; $groups=[]; $where=''; $args=[$t,$patient];
    if ($from) { $where=' AND assessed_on BETWEEN ? AND ?'; array_push($args,$from,$to); }
    foreach (rows("SELECT id,assessed_on,version,encrypted_payload FROM nu_assessments WHERE tenant_id=? AND patient_id=? AND status='final'$where ORDER BY assessed_on,id",$args) as $a) {
        $p=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        $add=function(string $key,string $label,string $unit,string $value,bool $estimate,string $method) use(&$groups,$a) {
            $g=$key.'|'.$unit.'|'.$method; $groups[$g]??=['key'=>$key,'label'=>$label,'unit'=>$unit,'method'=>$method,'estimate'=>$estimate,'points'=>[]];
            $groups[$g]['points'][]=['date'=>$a['assessed_on'],'value'=>$value,'assessment_id'=>(int)$a['id']];
        };
        foreach ($p['measures'] as $k=>$m) $add($k,MEASURES[$k][0]??$k,$m['unit'],$m['value'],false,$m['method']??'');
        foreach ($p['calculations'] as $k=>$x) $add($k,['bmi'=>'IMC (calculado)','body_fat'=>'Gordura corporal (estimada)','bmr'=>'Gasto energético basal (estimado)','tee'=>'Gasto energético total (estimado)'][$k]??$k,$x['unit'],$x['value'],(bool)$x['estimate'],$x['method_label']??($x['formula']??''));
    }
    foreach ($groups as &$g) { $f=$g['points'][0]; $l=end($g['points']); $g['first']=$f['value']; $g['last']=$l['value']; $g['difference']=count($g['points'])>1?fmt((float)$l['value']-(float)$f['value'],2):null;
        foreach ($g['points'] as $i=>&$pt) $pt['change']=$i?fmt((float)$pt['value']-(float)$g['points'][$i-1]['value'],2):null; }
    return array_values($groups);
}
function assessmentOwned(array $c,mixed $id,bool $write=false): array {
    $a=owned($c,'nu_assessments',$id,'Avaliação'); clinicalAccess($c,(int)$a['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$a['professional_id']!==$c['id']) fail(403,'Somente o nutricionista que registrou altera esta avaliação.','forbidden');
    return $a;
}
function assessmentsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='assessments/catalog' && $method==='GET') {
        return ['measures'=>array_map(fn($x)=>['label'=>$x[0],'unit'=>$x[1],'min'=>$x[2],'max'=>$x[3],'group'=>$x[4]],MEASURES),'populations'=>POPULATIONS,
            'fat_methods'=>array_map(fn($x)=>['label'=>$x[0],'populations'=>$x[1],'male'=>$x['male'],'female'=>$x['female']],FAT_METHODS),
            'bmr_methods'=>array_map(fn($x)=>['label'=>$x[0],'populations'=>$x[1],'min_age'=>$x[2],'max_age'=>$x[3]],BMR_METHODS),'formula_version'=>FORMULA_VERSION];
    }
    if ($route==='assessments' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows('SELECT a.id,a.assessed_on,a.status,a.version,a.created_at,u.name professional_name FROM nu_assessments a JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.assessed_on DESC,a.id DESC',[$t,$p])];
    }
    if ($route==='assessments' && $method==='POST') {
        $d=body(); $p=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $on=dateValue($d['assessed_on']??today($c)); if ($on>today($c)) fail(422,'A data da avaliação não pode estar no futuro.');
        $content=assessmentContent($c,$p,$on,$d); $final=flag($d,'finalize');
        if ($final && !$content['measures'] && !$content['extra']) fail(422,'Registre ao menos uma medida antes de finalizar.');
        return write($c,function() use($c,$t,$p,$on,$content,$final) {
            $id=insert('nu_assessments',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'assessed_on'=>$on,'encrypted_payload'=>'pending']);
            $cipher=encrypt(json($content),assessmentPurpose($t,$id,1)); query('UPDATE nu_assessments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'assessment',$id,1,$cipher,'Finalização'); query("UPDATE nu_assessments SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'assessment.created','nu_assessment',$id,['final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^assessments/(\d+)$#',$route,$m) && $method==='GET') {
        $a=assessmentOwned($c,$m[1]); $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        $prev=row("SELECT id,version,assessed_on,encrypted_payload FROM nu_assessments WHERE tenant_id=? AND patient_id=? AND status='final' AND (assessed_on<? OR (assessed_on=? AND id<?)) ORDER BY assessed_on DESC,id DESC LIMIT 1",[$t,$a['patient_id'],$a['assessed_on'],$a['assessed_on'],$a['id']]);
        $comparison=[];
        if ($prev) { $px=json_decode(decrypt($prev['encrypted_payload'],assessmentPurpose($t,(int)$prev['id'],(int)$prev['version'])),true);
            foreach ($x['measures'] as $k=>$mm) if (isset($px['measures'][$k]) && $px['measures'][$k]['unit']===$mm['unit']) $comparison[]=['key'=>$k,'label'=>MEASURES[$k][0],'unit'=>$mm['unit'],'previous'=>$px['measures'][$k]['value'],'current'=>$mm['value'],'difference'=>fmt((float)$mm['value']-(float)$px['measures'][$k]['value'],2)]; }
        write($c,fn()=>trail($c,'assessment.viewed','nu_assessment',(int)$a['id']));
        return ['id'=>(int)$a['id'],'patient_id'=>(int)$a['patient_id'],'assessed_on'=>$a['assessed_on'],'status'=>$a['status'],'version'=>(int)$a['version'],'content'=>$x,
            'previous'=>$prev?['id'=>(int)$prev['id'],'assessed_on'=>$prev['assessed_on']]:null,'comparison'=>$comparison,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$a['professional_id']]),'can_edit'=>(int)$a['professional_id']===$c['id'] && can($c,'clinical.write'),'revisions'=>revisionList($c,'assessment',(int)$a['id'])];
    }
    if (preg_match('#^assessments/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') {
        $a=assessmentOwned($c,$m[1]); return revisionGet($c,'assessment',(int)$a['id'],integer($m[2]),assessmentPurpose($t,(int)$a['id'],integer($m[2])));
    }
    if (preg_match('#^assessments/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $a=assessmentOwned($c,$m[1],true); $a=lockOwned($c,'nu_assessments',(int)$a['id'],'Avaliação'); $id=(int)$a['id'];
            if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A avaliação foi alterada. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') {
                if ($a['status']==='final') return ['status'=>'final','already'=>true];
                $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,$id,(int)$a['version'])),true); if (!$x['measures'] && !$x['extra']) fail(422,'Registre ao menos uma medida antes de finalizar.');
                revisionSave($c,'assessment',$id,(int)$a['version'],$a['encrypted_payload'],'Finalização');
                query("UPDATE nu_assessments SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'assessment.finalized','nu_assessment',$id); return ['status'=>'final'];
            }
            $p=row('SELECT * FROM nu_patients WHERE tenant_id=? AND id=?',[$t,$a['patient_id']]); $content=assessmentContent($c,$p,$a['assessed_on'],$d);
            if ($action==='/revise') {
                if ($a['status']!=='final') fail(422,'Rascunhos são editados diretamente. Correções valem para avaliações finalizadas.');
                $reason=text($d,'reason',5,500); $v=(int)$a['version']+1; $cipher=encrypt(json($content),assessmentPurpose($t,$id,$v));
                revisionSave($c,'assessment',$id,$v,$cipher,$reason); query('UPDATE nu_assessments SET encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,$v,now(),$t,$id]);
                trail($c,'assessment.revised','nu_assessment',$id,['version'=>$v]); return ['version'=>$v];
            }
            if ($a['status']==='final') fail(422,'Avaliação finalizada: use a correção auditada, que mantém o histórico.');
            query('UPDATE nu_assessments SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),assessmentPurpose($t,$id,(int)$a['version'])),now(),$t,$id]);
            trail($c,'assessment.draft_saved','nu_assessment',$id); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/evolution$#',$route,$m) && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p);
        return ['series'=>measureSeries($c,$p),'note'=>'Valores registrados em avaliações finalizadas. Estimativas aparecem separadas das medidas. O sistema não classifica nem interpreta resultados.'];
    }
    // ---------- Metas individualizadas ----------
    if ($route==='goals' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($g)=>['id'=>(int)$g['id'],'status'=>$g['status'],'status_label'=>GOAL_STATUS[$g['status']],'deadline'=>$g['deadline'],'version'=>(int)$g['version'],'professional_name'=>$g['professional_name'],'updated_at'=>$g['updated_at']]+json_decode(decrypt($g['encrypted_payload'],goalPurpose($t,(int)$g['id'],(int)$g['version'])),true),
            rows('SELECT g.*,u.name professional_name FROM nu_goals g JOIN users u ON u.id=g.professional_id WHERE g.tenant_id=? AND g.patient_id=? ORDER BY FIELD(g.status,\'active\') DESC,g.deadline,g.id',[$t,$p])),'statuses'=>GOAL_STATUS];
    }
    if (($route==='goals' || preg_match('#^goals/(\d+)$#',$route,$m)) && $method==='POST') {
        $d=body(); $content=['category'=>choice($d['category']??'weight',['weight','measure','intake','habit','other']),'description'=>text($d,'description',3,500),'target'=>text($d,'target',0,40),'unit'=>text($d,'unit',0,20),'notes'=>text($d,'notes',0,1000)];
        $deadline=dateValue($d['deadline']??null,true); $status=choice($d['status']??'active',array_keys(GOAL_STATUS));
        if (empty($m[1])) {
            $p=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
            return write($c,function() use($c,$t,$p,$content,$deadline) { $id=insert('nu_goals',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'deadline'=>$deadline,'encrypted_payload'=>'pending']); query('UPDATE nu_goals SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),goalPurpose($t,$id,1)),$t,$id]); trail($c,'goal.created','nu_goal',$id); return ['id'=>$id]; });
        }
        return write($c,function() use($c,$t,$m,$d,$content,$deadline,$status) {
            $g=lockOwned($c,'nu_goals',(int)$m[1],'Meta'); clinicalAccess($c,(int)$g['patient_id'],'clinical.write');
            if ((int)$g['version']!==integer($d['version']??0)) fail(409,'A meta foi alterada. Recarregue.','version_conflict');
            $reason=text($d,'reason',5,500); $v=(int)$g['version']+1; $cipher=encrypt(json($content),goalPurpose($t,(int)$g['id'],$v));
            revisionSave($c,'goal',(int)$g['id'],(int)$g['version'],$g['encrypted_payload'],$reason);
            query('UPDATE nu_goals SET encrypted_payload=?,deadline=?,status=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,$deadline,$status,$v,now(),$t,$g['id']]);
            trail($c,'goal.updated','nu_goal',(int)$g['id'],['status'=>$status,'version'=>$v]); return ['version'=>$v];
        });
    }
    fail(404,'Operação não encontrada.');
}
/** Histórico genérico de versões cifradas (prontuário, avaliações, metas, exames). */
function revisionSave(array $c,string $entity,int $id,int $version,string $cipher,string $reason): void {
    query('INSERT IGNORE INTO nu_revisions(tenant_id,entity,entity_id,version,encrypted_payload,reason,actor_id) VALUES (?,?,?,?,?,?,?)',[$c['tenant_id'],$entity,$id,$version,$cipher,$reason,$c['id']]);
}
function revisionList(array $c,string $entity,int $id): array {
    return rows('SELECT r.version,r.reason,r.created_at,u.name actor_name FROM nu_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.entity=? AND r.entity_id=? ORDER BY r.version',[$c['tenant_id'],$entity,$id]);
}
function revisionGet(array $c,string $entity,int $id,int $version,string $purpose): array {
    $r=row('SELECT * FROM nu_revisions WHERE tenant_id=? AND entity=? AND entity_id=? AND version=?',[$c['tenant_id'],$entity,$id,$version]); if (!$r) fail(404,'Versão não encontrada.','not_found');
    return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],$purpose),true)];
}
