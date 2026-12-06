<?php
declare(strict_types=1);
// Prontuário nutricional: anamnese por modelos versionados, registros de consulta, exames informados, registros alimentares,
// linha do tempo e exportação. Conteúdo clínico cifrado. O sistema não gera diagnósticos nem condutas.
namespace VC\NU;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Assessments.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ANAMNESIS_FIELDS=['chief_complaint'=>['Queixa principal',3000],'goals'=>['Objetivos do paciente',3000],'food_history'=>['Histórico alimentar',6000],'conditions'=>['Condições de saúde informadas',4000],
    'medications'=>['Medicamentos em uso',3000],'supplements'=>['Suplementos',3000],'allergies'=>['Alergias alimentares',2000],'intolerances'=>['Intolerâncias',2000],'preferences'=>['Preferências e aversões',3000],
    'cultural_restrictions'=>['Restrições culturais, religiosas ou éticas',2000],'routine'=>['Rotina e horários',3000],'sleep'=>['Sono',1000],'physical_activity'=>['Atividade física',2000],
    'water_intake'=>['Ingestão hídrica',1000],'bowel'=>['Hábito intestinal',1000],'notes'=>['Observações',4000]];
const CONSULTATION_FIELDS=['subjective'=>['Relato do paciente',4000],'evolution'=>['Evolução',6000],'conduct'=>['Conduta registrada pelo nutricionista',6000],'guidance'=>['Orientações passadas',4000],'next_steps'=>['Próximos passos',2000],'notes'=>['Observações',4000]];
/** Marcadores estruturados usados nos alertas do planejamento. Correspondem às etiquetas dos alimentos. */
const ALERT_TAGS=['gluten'=>'Glúten','trigo'=>'Trigo','lactose'=>'Lactose','leite'=>'Proteína do leite','ovo'=>'Ovo','amendoim'=>'Amendoim','castanhas'=>'Castanhas e nozes','soja'=>'Soja',
    'peixe'=>'Peixe','crustaceos'=>'Crustáceos','gergelim'=>'Gergelim','sulfitos'=>'Sulfitos','carne_suina'=>'Carne suína','carnes'=>'Carnes (vegetariano)','origem_animal'=>'Origem animal (vegano)','alcool'=>'Álcool','cafeina'=>'Cafeína'];
const FREQUENCY=['never'=>'Nunca','rarely'=>'Raramente','monthly'=>'1 a 3 vezes por mês','weekly_1_2'=>'1 a 2 vezes por semana','weekly_3_4'=>'3 a 4 vezes por semana','daily'=>'Diariamente','multiple_daily'=>'Mais de uma vez por dia'];

function fieldsValue(mixed $fields): array {
    if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields)>80) fail(422,'Inclua de 1 a 80 campos no modelo.');
    $keys=[]; $out=[];
    foreach ($fields as $f) {
        if (!is_array($f)) fail(422,'Campo inválido.');
        $key=text($f,'key',1,40); if (!preg_match('/^[a-z0-9_]+$/D',$key) || isset($keys[$key])) fail(422,'Use identificadores únicos com letras minúsculas, números e sublinhado.'); $keys[$key]=true;
        $type=choice($f['type']??'',['text','textarea','select','boolean','date','number']); $item=['key'=>$key,'label'=>text($f,'label',1,200),'type'=>$type,'required'=>flag($f,'required')];
        if ($type==='select') { $opts=$f['options']??[]; if (!is_array($opts) || !$opts || count($opts)>30) fail(422,'Campos de seleção precisam de 1 a 30 opções.'); $item['options']=array_values(array_map(fn($o)=>is_string($o)&&trim($o)!==''&&mb_strlen($o)<=100?trim($o):fail(422,'Opção inválida.'),$opts)); }
        $out[]=$item;
    }
    return $out;
}
/** Respostas estruturadas. Obrigatórios são exigidos na finalização; rascunhos aceitam campos vazios. */
function answersValue(array $fields,mixed $answers,bool $strict): array {
    if (!is_array($answers)) fail(422,'Respostas inválidas.');
    $out=[];
    foreach ($fields as $f) {
        $v=$answers[$f['key']]??null;
        if ($v===null || $v==='') { if ($strict && $f['required']) fail(422,'Responda antes de finalizar: '.$f['label'],'validation',[$f['key']=>'Obrigatório.']); $out[$f['key']]=null; continue; }
        $out[$f['key']]=match($f['type']) {
            'text'=>is_string($v)&&mb_strlen($v)<=500?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'textarea'=>is_string($v)&&mb_strlen($v)<=5000?trim($v):fail(422,'Resposta muito longa: '.$f['label']),
            'select'=>is_string($v)&&in_array($v,$f['options'],true)?$v:fail(422,'Opção inválida: '.$f['label']),
            'boolean'=>in_array($v,[true,false,'sim','nao','1','0'],true)?($v===true||$v==='sim'||$v==='1'):fail(422,'Resposta inválida: '.$f['label']),
            'date'=>dateValue($v),
            'number'=>numberValue($v,$f['label'],-99999,99999),
        };
    }
    return $out;
}
function recordPurpose(int $t,int $id,int $v): string { return "$t:nu_record:$id:$v"; }
function labPurpose(int $t,int $id,int $v): string { return "$t:nu_lab:$id:$v"; }
function foodRecordPurpose(int $t,int $id): string { return "$t:nu_food_record:$id"; }
function recordContent(string $kind,array $d,?array $fields,bool $strict): array {
    $src=is_array($d['content']??null)?$d['content']:[]; $out=[];
    $def=$kind==='anamnesis'?ANAMNESIS_FIELDS:($kind==='consultation'?CONSULTATION_FIELDS:['notes'=>['Anotação',6000]]);
    foreach ($def as $k=>[,$max]) $out[$k]=text($src,$k,0,$max);
    if ($kind==='anamnesis') {
        $tags=is_array($d['alert_tags']??null)?$d['alert_tags']:[];
        $out['alert_tags']=array_values(array_unique(array_map(fn($x)=>is_string($x)&&isset(ALERT_TAGS[$x])?$x:fail(422,'Marcador de alerta inválido.'),$tags)));
        $out['answers']=$fields?answersValue($fields,$d['answers']??[],$strict):[];
    }
    if ($strict && $kind==='note' && $out['notes']==='') fail(422,'Escreva a anotação antes de finalizar.');
    return $out;
}
function recordOwned(array $c,mixed $id,bool $write=false): array {
    $r=owned($c,'nu_records',$id,'Registro'); clinicalAccess($c,(int)$r['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$r['professional_id']!==$c['id']) fail(403,'Somente o autor altera este registro.','forbidden');
    return $r;
}
function templateFields(array $c,?int $versionId): ?array {
    if (!$versionId) return null; $v=row('SELECT fields_json FROM nu_anamnesis_template_versions WHERE tenant_id=? AND id=?',[$c['tenant_id'],$versionId]); return $v?json_decode($v['fields_json'],true):null;
}
function foodRecordContent(array $c,string $kind,array $d): array {
    if ($kind==='frequency') {
        $items=[]; foreach (array_slice(is_array($d['items']??null)?$d['items']:[],0,80) as $i) { if (!is_array($i) || text($i,'food_group',0,120)==='') continue; $items[]=['food_group'=>text($i,'food_group',1,120),'frequency'=>choice($i['frequency']??'',array_keys(FREQUENCY)),'notes'=>text($i,'notes',0,300)]; }
        if (!$items) fail(422,'Inclua ao menos um grupo de alimentos.');
        return ['items'=>$items,'notes'=>text($d,'notes',0,2000)];
    }
    $entries=[];
    foreach (array_slice(is_array($d['entries']??null)?$d['entries']:[],0,100) as $e) {
        if (!is_array($e) || text($e,'description',0,300)==='') continue;
        $time=text($e,'time',0,5); if ($time!=='' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$time)) fail(422,'Horário inválido no registro alimentar.');
        $entries[]=['time'=>$time,'meal'=>text($e,'meal',0,60),'description'=>text($e,'description',1,300),'quantity'=>text($e,'quantity',0,80),'notes'=>text($e,'notes',0,300)];
    }
    if (!$entries) fail(422,'Inclua ao menos um alimento consumido.');
    $water=($d['water_ml']??'')===''?null:integer($d['water_ml'],0,20000);
    return ['entries'=>$entries,'water_ml'=>$water,'adherence_notes'=>text($d,'adherence_notes',0,2000),'notes'=>text($d,'notes',0,2000)];
}
function clinicalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Modelos de anamnese ----------
    if ($route==='anamnesis/templates' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT t.id,t.name,t.active,t.current_version,v.id version_id,v.fields_json FROM nu_anamnesis_templates t JOIN nu_anamnesis_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items,'standard_fields'=>array_map(fn($x)=>$x[0],ANAMNESIS_FIELDS),'alert_tags'=>ALERT_TAGS];
    }
    if (($route==='anamnesis/templates' || preg_match('#^anamnesis/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'settings.manage') && !can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $name=text($d,'name',2,160); $fields=fieldsValue($d['fields']??[]); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$fields,$active) {
            if (empty($m[1])) { $id=insert('nu_anamnesis_templates',['tenant_id'=>$t,'name'=>$name,'active'=>$active?1:0]); insert('nu_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'created_by'=>$c['id']]); trail($c,'anamnesis.template_created','nu_anamnesis_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'nu_anamnesis_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if (json_decode((string)scalar('SELECT fields_json FROM nu_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v]),true)!==$fields) { $v++; insert('nu_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'fields_json'=>json($fields),'created_by'=>$c['id']]); }
            query('UPDATE nu_anamnesis_templates SET name=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$v,$t,$o['id']]);
            trail($c,'anamnesis.template_updated','nu_anamnesis_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Registros do prontuário ----------
    if ($route==='records' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $kind=text($_GET,'kind',0,20); $where=''; $args=[$t,$p]; if ($kind!=='') { choice($kind,['anamnesis','consultation','note']); $where=' AND r.kind=?'; $args[]=$kind; }
        return ['items'=>rows("SELECT r.id,r.kind,r.recorded_on,r.status,r.version,r.appointment_id,u.name professional_name FROM nu_records r JOIN users u ON u.id=r.professional_id WHERE r.tenant_id=? AND r.patient_id=?$where ORDER BY r.recorded_on DESC,r.id DESC",$args)];
    }
    if ($route==='records' && $method==='POST') {
        $d=body(); $p=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $kind=choice($d['kind']??'',['anamnesis','consultation','note']); $on=dateValue($d['recorded_on']??today($c)); if ($on>today($c)) fail(422,'A data do registro não pode estar no futuro.');
        $tv=null; $fields=null;
        if ($kind==='anamnesis' && ($d['template_id']??'')!=='' && $d['template_id']!==null) { $tp=owned($c,'nu_anamnesis_templates',$d['template_id'],'Modelo'); if (!$tp['active']) fail(422,'Modelo inativo.'); $tv=(int)scalar('SELECT id FROM nu_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); $fields=templateFields($c,$tv); }
        $appointment=idOrNull($d['appointment_id']??null);
        if ($appointment) { $a=owned($c,'nu_appointments',$appointment,'Agendamento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O agendamento é de outro paciente.'); if (in_array($a['status'],['canceled','no_show','rescheduled'],true)) fail(422,'Agendamento cancelado ou com falta.'); $on=utcToLocal($c,$a['start_at'])->format('Y-m-d'); }
        $final=flag($d,'finalize'); $content=recordContent($kind,$d,$fields,$final);
        return write($c,function() use($c,$t,$p,$kind,$tv,$appointment,$on,$content,$final) {
            $id=insert('nu_records',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'kind'=>$kind,'template_version_id'=>$tv,'appointment_id'=>$appointment,'recorded_on'=>$on,'encrypted_payload'=>'pending']);
            $cipher=encrypt(json($content),recordPurpose($t,$id,1)); query('UPDATE nu_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'record',$id,1,$cipher,'Finalização'); query("UPDATE nu_records SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'record.created','nu_record',$id,['kind'=>$kind,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^records/(\d+)$#',$route,$m) && $method==='GET') {
        $r=recordOwned($c,$m[1]); $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $tpl=$r['template_version_id']?row('SELECT v.version,v.fields_json,t.name FROM nu_anamnesis_template_versions v JOIN nu_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$r['template_version_id']]):null;
        write($c,fn()=>trail($c,'record.viewed','nu_record',(int)$r['id']));
        return ['id'=>(int)$r['id'],'patient_id'=>(int)$r['patient_id'],'kind'=>$r['kind'],'recorded_on'=>$r['recorded_on'],'status'=>$r['status'],'version'=>(int)$r['version'],'appointment_id'=>$r['appointment_id'],'content'=>$x,
            'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true)]:null,'labels'=>array_map(fn($f)=>$f[0],$r['kind']==='anamnesis'?ANAMNESIS_FIELDS:($r['kind']==='consultation'?CONSULTATION_FIELDS:['notes'=>['Anotação']])),'alert_tags'=>ALERT_TAGS,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$r['professional_id']]),'can_edit'=>(int)$r['professional_id']===$c['id'] && can($c,'clinical.write'),'revisions'=>revisionList($c,'record',(int)$r['id'])];
    }
    if (preg_match('#^records/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') { $r=recordOwned($c,$m[1]); return revisionGet($c,'record',(int)$r['id'],integer($m[2]),recordPurpose($t,(int)$r['id'],integer($m[2]))); }
    if (preg_match('#^records/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $r=recordOwned($c,$m[1],true); $r=lockOwned($c,'nu_records',(int)$r['id'],'Registro'); $id=(int)$r['id']; $fields=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null);
            if ((int)$r['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') {
                if ($r['status']==='final') return ['status'=>'final','already'=>true];
                $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,$id,(int)$r['version'])),true);
                recordContent($r['kind'],['content'=>$x,'alert_tags'=>$x['alert_tags']??[],'answers'=>$x['answers']??[]],$fields,true); // valida obrigatórios
                revisionSave($c,'record',$id,(int)$r['version'],$r['encrypted_payload'],'Finalização');
                query("UPDATE nu_records SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'record.finalized','nu_record',$id); return ['status'=>'final'];
            }
            $content=recordContent($r['kind'],$d,$fields,$r['status']==='final');
            if ($action==='/revise') {
                if ($r['status']!=='final') fail(422,'Rascunhos são editados diretamente. Retificações valem para registros finalizados.');
                $reason=text($d,'reason',5,500); $v=(int)$r['version']+1; $cipher=encrypt(json($content),recordPurpose($t,$id,$v));
                revisionSave($c,'record',$id,$v,$cipher,$reason); query('UPDATE nu_records SET encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,$v,now(),$t,$id]);
                trail($c,'record.revised','nu_record',$id,['version'=>$v]); return ['version'=>$v];
            }
            if ($r['status']==='final') fail(422,'Registro finalizado: use a retificação, que mantém o histórico.');
            query('UPDATE nu_records SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),recordPurpose($t,$id,(int)$r['version'])),now(),$t,$id]);
            trail($c,'record.draft_saved','nu_record',$id); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/alerts$#',$route,$m) && $method==='GET') { $p=(int)owned($c,'nu_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p); return patientAlerts($c,$p)+['labels'=>ALERT_TAGS]; }
    // ---------- Exames informados ----------
    if ($route==='labs' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($l)=>['id'=>(int)$l['id'],'collected_on'=>$l['collected_on'],'attachment_id'=>$l['attachment_id'],'version'=>(int)$l['version'],'voided'=>(bool)$l['voided_at'],'author_name'=>$l['author_name']]+json_decode(decrypt($l['encrypted_payload'],labPurpose($t,(int)$l['id'],(int)$l['version'])),true),
            rows('SELECT l.*,u.name author_name FROM nu_lab_results l JOIN users u ON u.id=l.created_by WHERE l.tenant_id=? AND l.patient_id=? ORDER BY l.collected_on DESC,l.id DESC',[$t,$p])),'note'=>'Resultados e referências conforme informados pelo laboratório. O sistema não interpreta exames.'];
    }
    if (($route==='labs' || preg_match('#^labs/(\d+)(/void)?$#',$route,$m)) && $method==='POST') {
        $d=body();
        if (!empty($m[2])) return write($c,function() use($c,$t,$m,$d) { $l=lockOwned($c,'nu_lab_results',(int)$m[1],'Exame'); clinicalAccess($c,(int)$l['patient_id'],'clinical.write'); $reason=text($d,'reason',5,300); if (!$l['voided_at']) query('UPDATE nu_lab_results SET voided_at=? WHERE tenant_id=? AND id=?',[now(),$t,$l['id']]); trail($c,'lab.voided','nu_lab_result',(int)$l['id'],['reason'=>$reason]); return ['voided'=>true]; });
        $content=['exam'=>text($d,'exam',2,160),'result'=>text($d,'result',1,80),'unit'=>text($d,'unit',0,30),'reference'=>text($d,'reference',0,300),'laboratory'=>text($d,'laboratory',0,160),'notes'=>text($d,'notes',0,1000)];
        $on=dateValue($d['collected_on']??null); if ($on>today($c)) fail(422,'A data da coleta não pode estar no futuro.');
        if (empty($m[1])) {
            $p=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
            $att=idOrNull($d['attachment_id']??null); if ($att) { $x=owned($c,'nu_attachments',$att,'Anexo'); if ((int)$x['patient_id']!==(int)$p['id']) fail(422,'O anexo é de outro paciente.'); }
            return write($c,function() use($c,$t,$p,$on,$att,$content) { $id=insert('nu_lab_results',['tenant_id'=>$t,'patient_id'=>$p['id'],'collected_on'=>$on,'attachment_id'=>$att,'encrypted_payload'=>'pending','created_by'=>$c['id']]); query('UPDATE nu_lab_results SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),labPurpose($t,$id,1)),$t,$id]); trail($c,'lab.created','nu_lab_result',$id); return ['id'=>$id]; });
        }
        return write($c,function() use($c,$t,$m,$d,$on,$content) {
            $l=lockOwned($c,'nu_lab_results',(int)$m[1],'Exame'); clinicalAccess($c,(int)$l['patient_id'],'clinical.write'); if ($l['voided_at']) fail(422,'Registro anulado.');
            if ((int)$l['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue.','version_conflict');
            $reason=text($d,'reason',5,500); $v=(int)$l['version']+1; revisionSave($c,'lab',(int)$l['id'],(int)$l['version'],$l['encrypted_payload'],$reason);
            query('UPDATE nu_lab_results SET encrypted_payload=?,collected_on=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),labPurpose($t,(int)$l['id'],$v)),$on,$v,now(),$t,$l['id']]);
            trail($c,'lab.corrected','nu_lab_result',(int)$l['id'],['version'=>$v]); return ['version'=>$v];
        });
    }
    // ---------- Registros alimentares (recordatório 24 h, diário, frequência) ----------
    if ($route==='food-records' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($r)=>['id'=>(int)$r['id'],'kind'=>$r['kind'],'record_on'=>$r['record_on'],'source'=>$r['source'],'self_report'=>$r['source']==='portal','author_name'=>$r['author_name']??'Paciente (portal)','created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],foodRecordPurpose($t,(int)$r['id'])),true)],
            rows('SELECT f.*,u.name author_name FROM nu_food_records f LEFT JOIN users u ON u.id=f.author_id WHERE f.tenant_id=? AND f.patient_id=? ORDER BY f.record_on DESC,f.id DESC LIMIT 200',[$t,$p])),'frequency'=>FREQUENCY];
    }
    if ($route==='food-records' && $method==='POST') {
        $d=body(); $p=owned($c,'nu_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $kind=choice($d['kind']??'',['recall24h','diary','frequency']); $on=dateValue($d['record_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.');
        $content=foodRecordContent($c,$kind,$d);
        return write($c,function() use($c,$t,$p,$kind,$on,$content) { $id=insert('nu_food_records',['tenant_id'=>$t,'patient_id'=>$p['id'],'kind'=>$kind,'record_on'=>$on,'source'=>'professional','author_id'=>$c['id'],'encrypted_payload'=>'pending']); query('UPDATE nu_food_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),foodRecordPurpose($t,$id)),$t,$id]); trail($c,'food_record.created','nu_food_record',$id,['kind'=>$kind]); return ['id'=>$id]; });
    }
    // ---------- Linha do tempo ----------
    if ($route==='record/timeline' && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $items=array_merge(
            rows("SELECT 'record' type,x.id,x.recorded_on date,x.kind sub,x.status,u.name author,'' title FROM nu_records x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'assessment' type,x.id,x.assessed_on date,'' sub,x.status,u.name author,'' title FROM nu_assessments x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'meal_plan' type,mp.id,DATE(v.published_at) date,CONCAT('v',v.version) sub,'published' status,u.name author,mp.title FROM nu_meal_plan_versions v JOIN nu_meal_plans mp ON mp.tenant_id=v.tenant_id AND mp.id=v.plan_id JOIN users u ON u.id=v.published_by WHERE v.tenant_id=? AND mp.patient_id=?",[$t,$p]),
            rows("SELECT 'lab' type,x.id,x.collected_on date,'' sub,IF(x.voided_at IS NULL,'','voided') status,u.name author,'' title FROM nu_lab_results x JOIN users u ON u.id=x.created_by WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'food_record' type,x.id,x.record_on date,x.kind sub,x.source status,COALESCE(u.name,'Paciente (portal)') author,'' title FROM nu_food_records x LEFT JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            can($c,'documents')?rows("SELECT 'document' type,x.id,DATE(x.created_at) date,x.kind sub,x.status,u.name author,x.title FROM nu_documents x JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=? AND x.voided_at IS NULL",[$t,$p]):[],
            can($c,'attachments')?rows("SELECT 'attachment' type,x.id,x.taken_on date,x.category sub,'' status,u.name author,x.title FROM nu_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL",[$t,$p]):[]
        );
        usort($items,fn($a,$b)=>[$b['date'],$b['type'],$b['id']]<=>[$a['date'],$a['type'],$a['id']]);
        return ['items'=>$items];
    }
    if ($route==='record/pdf' && $method==='GET') {
        $p=owned($c,'nu_patients',$_GET['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id']); $pid=(int)$p['id'];
        $html='<h1>Prontuário nutricional</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).($p['birth_date']?' · Nasc. '.esc(brDate($p['birth_date'])):'').' · Exportado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p><p class="muted">Somente registros finalizados, na versão vigente. Versões anteriores ficam no histórico do sistema.</p>';
        $kinds=['anamnesis'=>'Anamnese','consultation'=>'Consulta','note'=>'Anotação'];
        foreach (rows("SELECT r.*,u.name author,mm.professional_registration reg FROM nu_records r JOIN users u ON u.id=r.professional_id JOIN nu_memberships mm ON mm.tenant_id=r.tenant_id AND mm.user_id=r.professional_id WHERE r.tenant_id=? AND r.patient_id=? AND r.status='final' ORDER BY r.recorded_on,r.id",[$t,$pid]) as $r) {
            $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true); $def=$r['kind']==='anamnesis'?ANAMNESIS_FIELDS:($r['kind']==='consultation'?CONSULTATION_FIELDS:['notes'=>['Anotação']]);
            $html.='<h2>'.esc($kinds[$r['kind']]).' · '.esc(brDate($r['recorded_on'])).' · v'.(int)$r['version'].'</h2><p class="muted">'.esc($r['author']).($r['reg']?' · '.esc($r['reg']):'').'</p><table>';
            foreach ($def as $k=>[$l]) if (($x[$k]??'')!=='') $html.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
            if (!empty($x['alert_tags'])) $html.='<tr><th>Marcadores de alerta</th><td>'.esc(implode(', ',array_map(fn($k)=>ALERT_TAGS[$k]??$k,$x['alert_tags']))).'</td></tr>';
            if (!empty($x['answers'])) { $f=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null)??[]; foreach ($f as $ff) { $v=$x['answers'][$ff['key']]??null; if ($v!==null && $v!=='') $html.='<tr><th>'.esc($ff['label']).'</th><td>'.esc($v===true?'Sim':($v===false?'Não':$v)).'</td></tr>'; } }
            $html.='</table>';
        }
        foreach (rows("SELECT a.*,u.name author FROM nu_assessments a JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? AND a.status='final' ORDER BY a.assessed_on,a.id",[$t,$pid]) as $a) {
            $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
            $html.='<h2>Avaliação antropométrica · '.esc(brDate($a['assessed_on'])).' · v'.(int)$a['version'].'</h2><p class="muted">'.esc($a['author']).' · População: '.esc(POPULATIONS[$x['population']]).'</p><table><tr><th>Medida</th><th>Valor</th><th>Método / equipamento</th></tr>';
            foreach ($x['measures'] as $k=>$mm) $html.='<tr><td>'.esc(MEASURES[$k][0]).'</td><td>'.esc(str_replace('.',',',$mm['value']).' '.$mm['unit']).'</td><td>'.esc(trim($mm['method'].' '.$mm['equipment'])).'</td></tr>';
            foreach ($x['calculations'] as $k=>$cc) $html.='<tr><td>'.esc(['bmi'=>'IMC (calculado)','body_fat'=>'Gordura corporal (estimativa)','bmr'=>'Gasto energético basal (estimativa)','tee'=>'Gasto energético total (estimativa)'][$k]).'</td><td>'.esc(str_replace('.',',',$cc['value']).' '.$cc['unit']).'</td><td>'.esc($cc['method_label']??$cc['formula']).' · '.esc($cc['limitations']).'</td></tr>';
            $html.='</table>';
        }
        $labs=rows('SELECT * FROM nu_lab_results WHERE tenant_id=? AND patient_id=? AND voided_at IS NULL ORDER BY collected_on',[$t,$pid]);
        if ($labs) { $html.='<h2>Exames informados</h2><table><tr><th>Data</th><th>Exame</th><th>Resultado</th><th>Referência do laboratório</th></tr>'; foreach ($labs as $l) { $x=json_decode(decrypt($l['encrypted_payload'],labPurpose($t,(int)$l['id'],(int)$l['version'])),true); $html.='<tr><td>'.esc(brDate($l['collected_on'])).'</td><td>'.esc($x['exam']).'</td><td>'.esc($x['result'].' '.$x['unit']).'</td><td>'.esc($x['reference']).'</td></tr>'; } $html.='</table>'; }
        $html.='<p class="muted" style="margin-top:20px">Documento gerado pelo Vortexis Nutrition, sem assinatura digital certificada. Requisitos de prontuário e assinatura devem ser validados conforme normas do CFN/CRN.</p>';
        write($c,fn()=>trail($c,'record.pdf_exported','nu_patient',$pid));
        sendFile(pdfBytes($html),'application/pdf','prontuario-nutricional-'.$pid.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
