<?php
declare(strict_types=1);
// Prontuário odontológico: anamnese configurável e versionada, evoluções, avaliações periodontais e ortodônticas com medições manuais,
// exames informados, anotações, histórico de aparelhos, linha do tempo e exportação. Conteúdo cifrado.
// O auxiliar autorizado pode preparar rascunhos; somente o dentista da equipe de cuidado valida (finaliza). Nada é diagnosticado ou prescrito pelo sistema.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Chart.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const RECORD_KINDS=['anamnesis'=>'Anamnese','evolution'=>'Evolução','periodontal'=>'Avaliação periodontal','orthodontic'=>'Avaliação ortodôntica','exam'=>'Exame registrado','note'=>'Anotação'];
const RECORD_FIELDS=[
    'anamnesis'=>['chief_complaint'=>['Queixa principal',3000],'medical_history'=>['Histórico médico informado',6000],'dental_history'=>['Histórico odontológico',6000],'allergies'=>['Alergias informadas',2000],
        'medications'=>['Medicamentos em uso',3000],'conditions'=>['Condições de saúde informadas',4000],'habits'=>['Hábitos (ex.: tabagismo, bruxismo informado)',2000],'previous_treatments'=>['Tratamentos anteriores',3000],'notes'=>['Observações',4000]],
    'evolution'=>['procedures_performed'=>['Procedimentos executados',6000],'findings'=>['Achados registrados pelo profissional',6000],'anesthesia'=>['Anestesia utilizada (registro)',1000],'materials'=>['Materiais utilizados',2000],'guidance'=>['Orientações ao paciente',4000],'next_steps'=>['Próximos passos',2000],'notes'=>['Observações',4000]],
    'periodontal'=>['notes'=>['Observações do profissional',6000]],
    'orthodontic'=>['facial_analysis'=>['Análise facial (registro)',3000],'appliance_plan'=>['Aparelho e mecânica registrados pelo profissional',3000],'notes'=>['Observações',4000]],
    'exam'=>['exam_type'=>['Exame',200],'result_informed'=>['Resultado conforme laudo',6000],'notes'=>['Observações',3000]],
    'note'=>['notes'=>['Anotação',6000]],
];
const ORTHO_EVENTS=['installation'=>'Instalação','maintenance'=>'Manutenção','replacement'=>'Troca','removal'=>'Remoção','retention'=>'Contenção'];
const MOLAR_CLASSES=['','I','II_1','II_2','III'];

function numberValue(mixed $raw,string $label,float $min,float $max,int $decimals=2): ?string {
    if ($raw===null || $raw==='') return null;
    $v=str_replace(',','.',trim((string)$raw)); $neg=str_starts_with($v,'-'); if ($neg) $v=substr($v,1);
    if (!preg_match('/^\d{1,5}(\.\d{1,'.$decimals.'})?$/D',$v)) fail(422,"$label: use número com até $decimals casas decimais.");
    $f=($neg?-1:1)*(float)$v; if ($f<$min || $f>$max) fail(422,"$label: valor fora da faixa aceita ($min a $max).");
    return ($neg?'-':'').$v;
}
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
function recordPurpose(int $t,int $id,int $v): string { return "$t:dt_record:$id:$v"; }
function orthoPurpose(int $t,int $id): string { return "$t:dt_ortho:$id"; }
/** Sondagem periodontal registrada manualmente: 6 sítios por dente (MV, V, DV, ML, L, DL), em mm. Sem índice ou classificação automática. */
function periodontalValue(mixed $src): array {
    if (!is_array($src)) return [];
    if (count($src)>64) fail(422,'Registro periodontal inválido.');
    $out=[];
    foreach ($src as $tooth=>$v) {
        if (!is_array($v)) continue; $t=toothValue($tooth,'mixed');
        $six=function($arr,string $label,int $max) use($t) { if ($arr===null || $arr==='') return array_fill(0,6,null); if (!is_array($arr) || count($arr)!==6) fail(422,"$label do dente $t: informe 6 sítios."); return array_map(fn($x)=>$x===null||$x===''?null:integer($x,0,$max),$arr); };
        $row=['pd'=>$six($v['pd']??null,'Profundidade de sondagem',20),'rec'=>$six($v['rec']??null,'Recessão',20),
            'bop'=>array_map(fn($x)=>(bool)$x,array_pad(is_array($v['bop']??null)?array_slice($v['bop'],0,6):[],6,false)),
            'mobility'=>($v['mobility']??'')===''?null:integer($v['mobility'],0,3),'furcation'=>($v['furcation']??'')===''?null:integer($v['furcation'],0,3),'plaque'=>!empty($v['plaque'])];
        $out[(string)$t]=$row;
    }
    ksort($out); return $out;
}
function orthoMeasuresValue(mixed $src): array {
    $src=is_array($src)?$src:[];
    return ['overjet_mm'=>numberValue($src['overjet_mm']??null,'Sobressaliência',-20,20,1),'overbite_mm'=>numberValue($src['overbite_mm']??null,'Sobremordida',-20,20,1),
        'molar_right'=>choice($src['molar_right']??'',MOLAR_CLASSES),'molar_left'=>choice($src['molar_left']??'',MOLAR_CLASSES),
        'canine_right'=>choice($src['canine_right']??'',MOLAR_CLASSES),'canine_left'=>choice($src['canine_left']??'',MOLAR_CLASSES),'midline_mm'=>numberValue($src['midline_mm']??null,'Desvio de linha média',-20,20,1)];
}
function recordContent(string $kind,array $d,?array $fields,bool $strict): array {
    $src=is_array($d['content']??null)?$d['content']:[]; $out=[];
    foreach (RECORD_FIELDS[$kind] as $k=>[,$max]) $out[$k]=text($src,$k,0,$max);
    if ($kind==='anamnesis') $out['alert_tags']=array_values(array_unique(array_map(fn($x)=>is_string($x)&&isset(ALERT_TAGS[$x])?$x:fail(422,'Marcador de alerta inválido.'),is_array($d['alert_tags']??null)?$d['alert_tags']:[])));
    if ($kind==='periodontal') $out['probing']=periodontalValue($d['probing']??[]);
    if ($kind==='orthodontic') $out['measures']=orthoMeasuresValue($d['measures']??[]);
    if ($kind==='exam') $out['exam_date']=dateValue($d['exam_date']??null,true);
    $out['answers']=$fields?answersValue($fields,$d['answers']??[],$strict):[];
    if ($strict && $kind==='note' && $out['notes']==='') fail(422,'Escreva a anotação antes de finalizar.');
    if ($strict && $kind==='exam' && $out['exam_type']==='') fail(422,'Informe o exame antes de finalizar.');
    return $out;
}
function recordOwned(array $c,mixed $id,string $perm='clinical.read'): array { $r=owned($c,'dt_records',$id,'Registro'); clinicalAccess($c,(int)$r['patient_id'],$perm); return $r; }
function templateFields(array $c,?int $versionId): ?array {
    if (!$versionId) return null; $v=row('SELECT fields_json FROM dt_anamnesis_template_versions WHERE tenant_id=? AND id=?',[$c['tenant_id'],$versionId]); return $v?json_decode($v['fields_json'],true):null;
}
/** Histórico genérico de versões cifradas (prontuário e planos). */
function revisionSave(array $c,string $entity,int $id,int $version,string $cipher,string $reason): void {
    query('INSERT IGNORE INTO dt_revisions(tenant_id,entity,entity_id,version,encrypted_payload,reason,actor_id) VALUES (?,?,?,?,?,?,?)',[$c['tenant_id'],$entity,$id,$version,$cipher,$reason,$c['id']]);
}
function revisionList(array $c,string $entity,int $id): array {
    return rows('SELECT r.version,r.reason,r.created_at,u.name actor_name FROM dt_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.entity=? AND r.entity_id=? ORDER BY r.version',[$c['tenant_id'],$entity,$id]);
}
function revisionGet(array $c,string $entity,int $id,int $version,string $purpose): array {
    $r=row('SELECT * FROM dt_revisions WHERE tenant_id=? AND entity=? AND entity_id=? AND version=?',[$c['tenant_id'],$entity,$id,$version]); if (!$r) fail(404,'Versão não encontrada.','not_found');
    return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],$purpose),true)];
}
function clinicalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Modelos (anamnese, periodontal, ortodôntico, outros) ----------
    if ($route==='anamnesis/templates' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT t.id,t.name,t.kind,t.active,t.current_version,v.id version_id,v.fields_json FROM dt_anamnesis_templates t JOIN dt_anamnesis_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.kind,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items,'kinds'=>RECORD_KINDS,'standard_fields'=>array_map(fn($f)=>array_map(fn($x)=>$x[0],$f),RECORD_FIELDS),'alert_tags'=>ALERT_TAGS,'ortho_events'=>ORTHO_EVENTS,'molar_classes'=>MOLAR_CLASSES];
    }
    if (($route==='anamnesis/templates' || preg_match('#^anamnesis/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'settings.manage') && !can($c,'clinical.validate')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $name=text($d,'name',2,160); $kind=choice($d['kind']??'anamnesis',['anamnesis','periodontal','orthodontic','other']); $fields=fieldsValue($d['fields']??[]); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$kind,$fields,$active) {
            if (empty($m[1])) { $id=insert('dt_anamnesis_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'active'=>$active?1:0]); insert('dt_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'created_by'=>$c['id']]); trail($c,'template.created','dt_anamnesis_template',$id,['kind'=>$kind]); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'dt_anamnesis_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if (json_decode((string)scalar('SELECT fields_json FROM dt_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v]),true)!==$fields) { $v++; insert('dt_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'fields_json'=>json($fields),'created_by'=>$c['id']]); }
            query('UPDATE dt_anamnesis_templates SET name=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,$v,$t,$o['id']]);
            trail($c,'template.updated','dt_anamnesis_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Registros do prontuário ----------
    if ($route==='records' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $kind=text($_GET,'kind',0,20); $where=''; $args=[$t,$p]; if ($kind!=='') { choice($kind,array_keys(RECORD_KINDS)); $where=' AND r.kind=?'; $args[]=$kind; }
        return ['items'=>rows("SELECT r.id,r.kind,r.recorded_on,r.status,r.version,r.appointment_id,u.name professional_name,f.name finalized_by_name FROM dt_records r JOIN users u ON u.id=r.professional_id LEFT JOIN users f ON f.id=r.finalized_by WHERE r.tenant_id=? AND r.patient_id=?$where ORDER BY r.recorded_on DESC,r.id DESC",$args)];
    }
    if ($route==='records' && $method==='POST') {
        $d=body(); $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $kind=choice($d['kind']??'',array_keys(RECORD_KINDS)); $on=dateValue($d['recorded_on']??today($c)); if ($on>today($c)) fail(422,'A data do registro não pode estar no futuro.');
        $tv=null; $fields=null;
        if (($d['template_id']??'')!=='' && $d['template_id']!==null) {
            $tp=owned($c,'dt_anamnesis_templates',$d['template_id'],'Modelo'); if (!$tp['active']) fail(422,'Modelo inativo.');
            if (($tp['kind']==='other'?'exam':$tp['kind'])!==$kind && !($tp['kind']==='other' && in_array($kind,['exam','note','evolution'],true))) fail(422,'O modelo é de outro tipo de registro.');
            $tv=(int)scalar('SELECT id FROM dt_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); $fields=templateFields($c,$tv);
        }
        $appointment=idOrNull($d['appointment_id']??null);
        if ($appointment) { $a=owned($c,'dt_appointments',$appointment,'Atendimento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O atendimento é de outro paciente.'); if (in_array($a['status'],['canceled','no_show','rescheduled'],true)) fail(422,'Atendimento cancelado ou com falta.'); $on=utcToLocal($c,$a['start_at'])->format('Y-m-d'); }
        $final=flag($d,'finalize'); if ($final) validateAccess($c,(int)$p['id']);
        $content=recordContent($kind,$d,$fields,$final);
        return write($c,function() use($c,$t,$p,$kind,$tv,$appointment,$on,$content,$final) {
            $id=insert('dt_records',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'kind'=>$kind,'template_version_id'=>$tv,'appointment_id'=>$appointment,'recorded_on'=>$on,'encrypted_payload'=>'pending']);
            $cipher=encrypt(json($content),recordPurpose($t,$id,1)); query('UPDATE dt_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'record',$id,1,$cipher,'Finalização'); query("UPDATE dt_records SET status='final',finalized_at=?,finalized_by=? WHERE tenant_id=? AND id=?",[now(),$c['id'],$t,$id]); }
            trail($c,'record.created','dt_record',$id,['kind'=>$kind,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^records/(\d+)$#',$route,$m) && $method==='GET') {
        $r=recordOwned($c,$m[1]); $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $tpl=$r['template_version_id']?row('SELECT v.version,v.fields_json,t.name FROM dt_anamnesis_template_versions v JOIN dt_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$r['template_version_id']]):null;
        write($c,fn()=>trail($c,'record.viewed','dt_record',(int)$r['id']));
        return ['id'=>(int)$r['id'],'patient_id'=>(int)$r['patient_id'],'kind'=>$r['kind'],'recorded_on'=>$r['recorded_on'],'status'=>$r['status'],'version'=>(int)$r['version'],'appointment_id'=>$r['appointment_id'],'content'=>$x,
            'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true)]:null,'labels'=>array_map(fn($f)=>$f[0],RECORD_FIELDS[$r['kind']]),'alert_tags'=>ALERT_TAGS,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$r['professional_id']]),'finalized_by_name'=>$r['finalized_by']?scalar('SELECT name FROM users WHERE id=?',[$r['finalized_by']]):null,
            'can_edit'=>$r['status']==='draft' && (int)$r['professional_id']===$c['id'] && can($c,'clinical.write'),'can_validate'=>$c['is_professional'] && can($c,'clinical.validate'),'revisions'=>revisionList($c,'record',(int)$r['id'])];
    }
    if (preg_match('#^records/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') { $r=recordOwned($c,$m[1]); return revisionGet($c,'record',(int)$r['id'],integer($m[2]),recordPurpose($t,(int)$r['id'],integer($m[2]))); }
    if (preg_match('#^records/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $r=recordOwned($c,$m[1],'clinical.write'); $r=lockOwned($c,'dt_records',(int)$r['id'],'Registro'); $id=(int)$r['id']; $fields=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null);
            if ((int)$r['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') {
                validateAccess($c,(int)$r['patient_id']);
                if ($r['status']==='final') return ['status'=>'final','already'=>true];
                $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,$id,(int)$r['version'])),true);
                recordContent($r['kind'],['content'=>$x,'alert_tags'=>$x['alert_tags']??[],'answers'=>$x['answers']??[],'probing'=>$x['probing']??[],'measures'=>$x['measures']??[],'exam_date'=>$x['exam_date']??null],$fields,true);
                revisionSave($c,'record',$id,(int)$r['version'],$r['encrypted_payload'],'Finalização');
                query("UPDATE dt_records SET status='final',finalized_at=?,finalized_by=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),$c['id'],now(),$t,$id]); trail($c,'record.finalized','dt_record',$id,['author'=>(int)$r['professional_id']]); return ['status'=>'final'];
            }
            if ($action==='/revise') {
                if ($r['status']!=='final') fail(422,'Rascunhos são editados diretamente. Retificações valem para registros finalizados.');
                validateAccess($c,(int)$r['patient_id']);
                $content=recordContent($r['kind'],$d,$fields,true); $reason=text($d,'reason',5,500); $v=(int)$r['version']+1; $cipher=encrypt(json($content),recordPurpose($t,$id,$v));
                revisionSave($c,'record',$id,$v,$cipher,$reason); query('UPDATE dt_records SET encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,$v,now(),$t,$id]);
                trail($c,'record.revised','dt_record',$id,['version'=>$v]); return ['version'=>$v];
            }
            if ($r['status']==='final') fail(422,'Registro finalizado: use a retificação, que mantém o histórico.');
            if ((int)$r['professional_id']!==$c['id']) fail(403,'Somente o autor altera o rascunho.','forbidden');
            $content=recordContent($r['kind'],$d,$fields,false);
            query('UPDATE dt_records SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),recordPurpose($t,$id,(int)$r['version'])),now(),$t,$id]);
            trail($c,'record.draft_saved','dt_record',$id); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/alerts$#',$route,$m) && $method==='GET') { $p=(int)owned($c,'dt_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p); return patientAlerts($c,$p)+['labels'=>ALERT_TAGS]; }
    // ---------- Ortodontia: aparelhos, manutenções e retornos ----------
    if ($route==='ortho-events' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($e)=>['id'=>(int)$e['id'],'kind'=>$e['kind'],'kind_label'=>ORTHO_EVENTS[$e['kind']],'event_on'=>$e['event_on'],'appliance'=>$e['appliance'],'next_return_on'=>$e['next_return_on'],'professional_name'=>$e['professional_name'],'notes'=>decrypt($e['encrypted_notes'],orthoPurpose($t,(int)$e['id']))],
            rows('SELECT e.*,u.name professional_name FROM dt_ortho_events e JOIN users u ON u.id=e.professional_id WHERE e.tenant_id=? AND e.patient_id=? ORDER BY e.event_on DESC,e.id DESC',[$t,$p])),'kinds'=>ORTHO_EVENTS];
    }
    if ($route==='ortho-events' && $method==='POST') {
        $d=body(); $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); validateAccess($c,(int)$p['id']);
        $kind=choice($d['kind']??'',array_keys(ORTHO_EVENTS)); $on=dateValue($d['event_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.');
        $next=dateValue($d['next_return_on']??null,true); if ($next && $next<=$on) fail(422,'O retorno deve ser posterior ao evento.');
        $appointment=idOrNull($d['appointment_id']??null); if ($appointment) { $a=owned($c,'dt_appointments',$appointment,'Atendimento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O atendimento é de outro paciente.'); }
        $appliance=text($d,'appliance',2,120); $notes=text($d,'notes',0,2000);
        return write($c,function() use($c,$t,$p,$kind,$on,$next,$appointment,$appliance,$notes) { $id=insert('dt_ortho_events',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment,'kind'=>$kind,'event_on'=>$on,'appliance'=>$appliance,'next_return_on'=>$next,'encrypted_notes'=>'pending']); query('UPDATE dt_ortho_events SET encrypted_notes=? WHERE tenant_id=? AND id=?',[encrypt($notes,orthoPurpose($t,$id)),$t,$id]); trail($c,'ortho.event','dt_ortho_event',$id,['kind'=>$kind]); return ['id'=>$id]; });
    }
    // ---------- Linha do tempo ----------
    if ($route==='record/timeline' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $items=array_merge(
            rows("SELECT 'record' type,x.id,x.recorded_on date,x.kind sub,x.status,u.name author,'' title FROM dt_records x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'chart' type,x.id,x.charted_on date,x.dentition sub,x.status,u.name author,'' title FROM dt_chart_versions x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'plan' type,x.id,DATE(x.created_at) date,'' sub,x.status,u.name author,x.title FROM dt_treatment_plans x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'ortho' type,x.id,x.event_on date,x.kind sub,'' status,u.name author,x.appliance title FROM dt_ortho_events x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            can($c,'documents')?rows("SELECT 'document' type,x.id,DATE(x.created_at) date,x.kind sub,x.status,u.name author,x.title FROM dt_documents x JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=? AND x.voided_at IS NULL",[$t,$p]):[],
            can($c,'attachments')?rows("SELECT 'attachment' type,x.id,x.taken_on date,x.category sub,'' status,u.name author,x.title FROM dt_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL",[$t,$p]):[]
        );
        usort($items,fn($a,$b)=>[$b['date'],$b['type'],$b['id']]<=>[$a['date'],$a['type'],$a['id']]);
        return ['items'=>$items];
    }
    if ($route==='record/pdf' && $method==='GET') {
        $p=owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id']); $pid=(int)$p['id'];
        $html='<h1>Prontuário odontológico</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).($p['birth_date']?' · Nasc. '.esc(brDate($p['birth_date'])):'').' · Exportado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p><p class="muted">Somente registros validados, na versão vigente. Versões anteriores e adendos ficam no histórico do sistema.</p>';
        foreach (rows("SELECT r.*,u.name author,f.name validator,mm.professional_registration reg FROM dt_records r JOIN users u ON u.id=r.professional_id LEFT JOIN users f ON f.id=r.finalized_by LEFT JOIN dt_memberships mm ON mm.tenant_id=r.tenant_id AND mm.user_id=r.finalized_by WHERE r.tenant_id=? AND r.patient_id=? AND r.status='final' ORDER BY r.recorded_on,r.id",[$t,$pid]) as $r) {
            $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
            $html.='<h2>'.esc(RECORD_KINDS[$r['kind']]).' · '.esc(brDate($r['recorded_on'])).' · v'.(int)$r['version'].'</h2><p class="muted">Registrado por '.esc($r['author']).' · validado por '.esc($r['validator']).($r['reg']?' · '.esc($r['reg']):'').'</p><table>';
            foreach (RECORD_FIELDS[$r['kind']] as $k=>[$l]) if (($x[$k]??'')!=='') $html.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
            if (!empty($x['alert_tags'])) $html.='<tr><th>Alertas informados</th><td>'.esc(implode(', ',array_map(fn($k)=>ALERT_TAGS[$k]??$k,$x['alert_tags']))).'</td></tr>';
            if (!empty($x['measures'])) foreach ($x['measures'] as $k=>$v) if ($v!==null && $v!=='') $html.='<tr><th>'.esc(['overjet_mm'=>'Sobressaliência (mm)','overbite_mm'=>'Sobremordida (mm)','molar_right'=>'Relação molar direita','molar_left'=>'Relação molar esquerda','canine_right'=>'Relação canina direita','canine_left'=>'Relação canina esquerda','midline_mm'=>'Desvio de linha média (mm)'][$k]).'</th><td>'.esc(str_replace(['.','_'],[',',' div. '],(string)$v)).'</td></tr>';
            if (!empty($x['probing'])) { $html.='<tr><th>Sondagem (mm)</th><td>'; foreach ($x['probing'] as $tooth=>$pr) $html.=esc($tooth).': PS '.esc(implode('-',array_map(fn($v)=>$v??'·',$pr['pd']))).' / R '.esc(implode('-',array_map(fn($v)=>$v??'·',$pr['rec']))).($pr['mobility']!==null?' · Mob. '.$pr['mobility']:'').'<br>'; $html.='</td></tr>'; }
            if (!empty($x['answers'])) { $f=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null)??[]; foreach ($f as $ff) { $v=$x['answers'][$ff['key']]??null; if ($v!==null && $v!=='') $html.='<tr><th>'.esc($ff['label']).'</th><td>'.esc($v===true?'Sim':($v===false?'Não':$v)).'</td></tr>'; } }
            $html.='</table>';
        }
        $html.='<p class="muted" style="margin-top:20px">Documento gerado pelo Vortexis Dental, sem assinatura digital certificada. Requisitos de prontuário, guarda e assinatura devem ser validados conforme as normas do CFO/CRO e a LGPD.</p>';
        write($c,fn()=>trail($c,'record.pdf_exported','dt_patient',$pid));
        sendFile(pdfBytes($html),'application/pdf','prontuario-odontologico-'.$pid.'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
