<?php
declare(strict_types=1);
// Prontuário médico longitudinal: histórico (antecedentes pessoais e familiares) versionado por modelo e especialidade, anotações,
// adendos após finalização, linha do tempo, PDF e exportação clínica autorizada (destinatário e finalidade). Conteúdo cifrado.
// O sistema não diagnostica, não prescreve e não sugere condutas: a decisão é sempre do médico.
namespace VC\MD;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Encounters.php';
require_once __DIR__.'/Exams.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

/** Histórico clínico (antecedentes). Cada campo aceita valor, "não avaliado" ou "não se aplica". */
const HISTORY_FIELDS=['personal_history'=>['Antecedentes pessoais',5000],'family_history'=>['Antecedentes familiares',4000],'surgical_history'=>['Cirurgias e procedimentos',3000],
    'hospitalizations'=>['Internações',3000],'habits'=>['Hábitos (tabagismo, álcool, atividade física, sono)',3000],'social'=>['Contexto social e ocupacional',3000],
    'immunizations'=>['Vacinação informada',2000],'gyneco_obstetric'=>['Antecedentes gineco-obstétricos',3000],'notes'=>['Observações',4000]];
const AGE_BANDS=['todas'=>'Todas as idades','0-11'=>'Pediatria (0 a 11)','12-17'=>'Adolescentes','adulto'=>'Adulto','idoso'=>'Idoso'];
const FIELD_STATES=['value','not_assessed','not_applicable'];

function recordPurpose(int $t,int $id,int $v): string { return "$t:md_record:$id:$v"; }
/** Campo padrão: texto, ou marcado como não avaliado / não se aplica. */
function standardField(array $src,string $k,int $max): array|string {
    $raw=$src[$k]??''; if (is_array($raw)) { $st=choice($raw['state']??'value',FIELD_STATES); return $st==='value'?['state'=>'value','value'=>text($raw,'value',0,$max)]:['state'=>$st,'value'=>null]; }
    return text($src,$k,0,$max);
}
function recordContent(string $kind,array $d,?array $fields,bool $strict): array {
    $src=is_array($d['content']??null)?$d['content']:[]; $out=[];
    if ($kind==='history') {
        foreach (HISTORY_FIELDS as $k=>[,$max]) $out[$k]=standardField($src,$k,$max);
        $out['informant']=choice($d['informant']??($src['informant']??'patient_report'),array_keys(INFORMANTS));
        $out['answers']=$fields?answersValue($fields,$d['answers']??[],$strict):[];
        if ($strict && is_string($out['personal_history']) && $out['personal_history']==='') fail(422,'Registre os antecedentes pessoais (ou marque não avaliado) antes de finalizar.');
    } else { $out['notes']=text($src,'notes',0,6000); if ($strict && $out['notes']==='') fail(422,'Escreva a anotação antes de finalizar.'); }
    return $out;
}
function recordOwned(array $c,mixed $id,bool $write=false): array {
    $r=owned($c,'md_records',$id,'Registro'); clinicalAccess($c,(int)$r['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$r['professional_id']!==$c['id']) fail(403,'Somente o autor altera este registro.','forbidden');
    return $r;
}
function shown(mixed $v): string { if (is_array($v)) return ($v['state']??'')==='not_assessed'?'Não avaliado':(($v['state']??'')==='not_applicable'?'Não se aplica':(string)($v['value']??'')); return $v===true?'Sim':($v===false?'Não':(string)$v); }

/** Seções do prontuário em HTML para PDF e exportação. Somente registros finalizados. */
function recordHtml(array $c,array $p,string $from,string $to,array $sections): string {
    $t=$c['tenant_id']; $pid=(int)$p['id']; $h='';
    if (in_array('summary',$sections,true)) $h.=summaryHtml($c,$pid);
    if (in_array('history',$sections,true)) foreach (rows("SELECT r.*,u.name author,mm.crm,mm.crm_uf FROM md_records r JOIN users u ON u.id=r.professional_id JOIN md_memberships mm ON mm.tenant_id=r.tenant_id AND mm.user_id=r.professional_id WHERE r.tenant_id=? AND r.patient_id=? AND r.status='final' AND r.recorded_on BETWEEN ? AND ? ORDER BY r.recorded_on,r.id",[$t,$pid,$from,$to]) as $r) {
        $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $h.='<h2>'.($r['kind']==='history'?'Histórico clínico':'Anotação').' · '.esc(brDate($r['recorded_on'])).'</h2><p class="muted">'.esc($r['author']).($r['crm']?' · CRM '.esc($r['crm'].'/'.$r['crm_uf']):'').'</p><table>';
        $def=$r['kind']==='history'?HISTORY_FIELDS:['notes'=>['Anotação']];
        if ($r['kind']==='history') $h.='<tr><th>Fonte das informações</th><td>'.esc(INFORMANTS[$x['informant']??'patient_report']??'').'</td></tr>';
        foreach ($def as $k=>[$l]) { $v=shown($x[$k]??''); if ($v!=='') $h.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($v)).'</td></tr>'; }
        foreach (templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null)??[] as $f) { $v=shown($x['answers'][$f['key']]??''); if ($v!=='') $h.='<tr><th>'.esc($f['label']).'</th><td>'.esc($v).($f['unit']??''?' '.esc($f['unit']):'').'</td></tr>'; }
        foreach (addendaList($c,'record',(int)$r['id']) as $a) $h.='<tr><th>Adendo · '.esc(utcToLocal($c,$a['created_at'])->format('d/m/Y H:i')).'</th><td>'.esc($a['author_name']).': '.nl2br(esc($a['text'])).' <em>('.esc($a['reason']).')</em></td></tr>';
        $h.='</table>';
    }
    if (in_array('encounters',$sections,true)) $h.=encountersHtml($c,$pid,$from,$to);
    if (in_array('exams',$sections,true)) $h.=examsHtml($c,$pid,$from,$to);
    return $h;
}
const EXPORT_SECTIONS=['summary'=>'Alergias, medicamentos em uso e últimos sinais vitais','history'=>'Histórico clínico e anotações','encounters'=>'Consultas','exams'=>'Exames (pedidos, resultados e interpretação)'];
const RECIPIENT_KINDS=['patient'=>'Paciente','guardian'=>'Responsável legal','professional'=>'Outro profissional de saúde','insurer'=>'Operadora / auditoria','other'=>'Outro'];

function clinicalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Modelos (histórico e consulta), versionados por especialidade e faixa etária ----------
    if ($route==='anamnesis/templates' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT t.id,t.name,t.kind,t.specialty,t.age_band,t.active,t.current_version,v.id version_id,v.fields_json FROM md_anamnesis_templates t JOIN md_anamnesis_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.kind,t.specialty,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items,'standard_fields'=>array_map(fn($x)=>$x[0],HISTORY_FIELDS),'encounter_fields'=>array_map(fn($x)=>$x[0],ENCOUNTER_FIELDS),'informants'=>INFORMANTS,'kinds'=>['history'=>'Histórico clínico','encounter'=>'Consulta (campos extras por especialidade)'],'age_bands'=>AGE_BANDS];
    }
    if (($route==='anamnesis/templates' || preg_match('#^anamnesis/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'settings.manage') && !can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $name=text($d,'name',2,160); $fields=fieldsValue($d['fields']??[]); $active=!array_key_exists('active',$d)||flag($d,'active');
        $kind=choice($d['kind']??'history',['history','encounter']); $spec=text($d,'specialty',0,120); $age=choice($d['age_band']??'todas',array_keys(AGE_BANDS));
        return write($c,function() use($c,$t,$m,$name,$fields,$active,$kind,$spec,$age) {
            if (empty($m[1])) { $id=insert('md_anamnesis_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'specialty'=>$spec,'age_band'=>$age,'active'=>$active?1:0]); insert('md_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'created_by'=>$c['id']]); trail($c,'anamnesis.template_created','md_anamnesis_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'md_anamnesis_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if (json_decode((string)scalar('SELECT fields_json FROM md_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v]),true)!==$fields) { $v++; insert('md_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'fields_json'=>json($fields),'created_by'=>$c['id']]); }
            if ($o['kind']!==$kind) fail(422,'O tipo do modelo não muda depois de criado.');
            query('UPDATE md_anamnesis_templates SET name=?,specialty=?,age_band=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$spec,$age,$active?1:0,$v,$t,$o['id']]);
            trail($c,'anamnesis.template_updated','md_anamnesis_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Histórico clínico e anotações ----------
    if ($route==='records' && $method==='GET') {
        $p=(int)owned($c,'md_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows("SELECT r.id,r.kind,r.recorded_on,r.status,r.version,r.appointment_id,u.name professional_name,t.name template_name,(SELECT COUNT(*) FROM md_addenda a WHERE a.tenant_id=r.tenant_id AND a.entity='record' AND a.entity_id=r.id) addenda FROM md_records r JOIN users u ON u.id=r.professional_id LEFT JOIN md_anamnesis_template_versions v ON v.tenant_id=r.tenant_id AND v.id=r.template_version_id LEFT JOIN md_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE r.tenant_id=? AND r.patient_id=? ORDER BY r.recorded_on DESC,r.id DESC",[$t,$p])];
    }
    if ($route==='records' && $method==='POST') {
        $d=body(); $p=owned($c,'md_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $kind=choice($d['kind']??'',['history','note']); $on=dateValue($d['recorded_on']??today($c)); if ($on>today($c)) fail(422,'A data do registro não pode estar no futuro.');
        $tv=null; $fields=null;
        if ($kind==='history' && idOrNull($d['template_id']??null)) { $tp=owned($c,'md_anamnesis_templates',$d['template_id'],'Modelo'); if (!$tp['active'] || $tp['kind']!=='history') fail(422,'Modelo inválido ou inativo.'); $tv=(int)scalar('SELECT id FROM md_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); $fields=templateFields($c,$tv); }
        $final=flag($d,'finalize'); $content=recordContent($kind,$d,$fields,$final);
        return write($c,function() use($c,$t,$p,$kind,$tv,$on,$content,$final) {
            $id=insert('md_records',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'kind'=>$kind,'template_version_id'=>$tv,'recorded_on'=>$on,'encrypted_payload'=>'pending']);
            $cipher=encrypt(json($content),recordPurpose($t,$id,1)); query('UPDATE md_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'record',$id,1,$cipher,'Finalização'); query("UPDATE md_records SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'record.created','md_record',$id,['kind'=>$kind,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^records/(\d+)$#',$route,$m) && $method==='GET') {
        $r=recordOwned($c,$m[1]); $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $tpl=$r['template_version_id']?row('SELECT v.version,v.fields_json,t.name FROM md_anamnesis_template_versions v JOIN md_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$r['template_version_id']]):null;
        write($c,fn()=>trail($c,'record.viewed','md_record',(int)$r['id']));
        return ['id'=>(int)$r['id'],'patient_id'=>(int)$r['patient_id'],'kind'=>$r['kind'],'recorded_on'=>$r['recorded_on'],'status'=>$r['status'],'version'=>(int)$r['version'],'finalized_at'=>$r['finalized_at'],'content'=>$x,
            'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true)]:null,'labels'=>array_map(fn($f)=>$f[0],$r['kind']==='history'?HISTORY_FIELDS:['notes'=>['Anotação']]),'informants'=>INFORMANTS,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$r['professional_id']]),'can_edit'=>$r['status']==='draft' && (int)$r['professional_id']===$c['id'] && can($c,'clinical.write'),'can_addendum'=>$r['status']==='final' && can($c,'clinical.write'),'addenda'=>addendaList($c,'record',(int)$r['id'])];
    }
    if (preg_match('#^records/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $r=recordOwned($c,$m[1]); clinicalAccess($c,(int)$r['patient_id'],'clinical.write'); if ($r['status']!=='final') fail(422,'Rascunhos são editados diretamente. Adendos valem para registros finalizados.');
        return write($c,fn()=>['id'=>addendumAdd($c,'record',(int)$r['id'],$d)]);
    }
    if (preg_match('#^records/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $r=recordOwned($c,$m[1],true); $r=lockOwned($c,'md_records',(int)$r['id'],'Registro'); $id=(int)$r['id']; $fields=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null);
            if ((int)$r['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($r['status']==='final') { if ($action==='/finalize') return ['status'=>'final','already'=>true]; fail(422,'Registro finalizado: o original é preservado. Use um adendo identificado.'); }
            if ($action==='/finalize') {
                $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,$id,(int)$r['version'])),true);
                recordContent($r['kind'],['content'=>$x,'answers'=>$x['answers']??[],'informant'=>$x['informant']??'patient_report'],$fields,true);
                revisionSave($c,'record',$id,(int)$r['version'],$r['encrypted_payload'],'Finalização');
                query("UPDATE md_records SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'record.finalized','md_record',$id); return ['status'=>'final'];
            }
            $content=recordContent($r['kind'],$d,$fields,false);
            query('UPDATE md_records SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),recordPurpose($t,$id,(int)$r['version'])),now(),$t,$id]);
            trail($c,'record.draft_saved','md_record',$id); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/alerts$#',$route,$m) && $method==='GET') { $p=(int)owned($c,'md_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p); return patientAlerts($c,$p); }
    // ---------- Linha do tempo ----------
    if ($route==='record/timeline' && $method==='GET') {
        $p=(int)owned($c,'md_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $items=array_merge(
            rows("SELECT 'record' type,x.id,x.recorded_on date,x.kind sub,x.status,u.name author,'' title FROM md_records x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'encounter' type,x.id,DATE(x.started_at) date,'' sub,x.status,u.name author,'' title FROM md_encounters x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'exam_order' type,x.id,x.requested_on date,'' sub,x.status,u.name author,'' title FROM md_exam_orders x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'exam_result' type,x.id,x.reported_on date,'' sub,x.status,u.name author,'' title FROM md_exam_results x JOIN users u ON u.id=x.recorded_by WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'vital' type,x.id,DATE(x.measured_at) date,'' sub,IF(x.error_at IS NULL,'valid','error') status,u.name author,'' title FROM md_vitals x JOIN users u ON u.id=x.recorded_by WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            can($c,'documents')?rows("SELECT 'document' type,x.id,DATE(x.created_at) date,x.kind sub,x.status,u.name author,x.title FROM md_documents x JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=? AND x.voided_at IS NULL",[$t,$p]):[],
            can($c,'attachments')?rows("SELECT 'attachment' type,x.id,x.taken_on date,x.category sub,'' status,u.name author,x.title FROM md_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL",[$t,$p]):[]
        );
        usort($items,fn($a,$b)=>[$b['date'],$b['type'],$b['id']]<=>[$a['date'],$a['type'],$a['id']]);
        return ['items'=>$items];
    }
    // ---------- PDF do prontuário e exportação clínica autorizada ----------
    if (($route==='record/pdf' && $method==='GET') || ($route==='record/export' && $method==='POST')) {
        $export=$route==='record/export'; $d=$export?body():$_GET;
        $p=owned($c,'md_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],$export?'documents':'clinical.read'); $pid=(int)$p['id'];
        $from=dateValue($d['from']??'2000-01-01'); $to=dateValue($d['to']??today($c)); if ($to<$from) fail(422,'Período inválido.');
        $sections=$export?array_values(array_unique(array_map(fn($x)=>choice($x,array_keys(EXPORT_SECTIONS)),is_array($d['sections']??null)?$d['sections']:[]))):array_keys(EXPORT_SECTIONS);
        if (!$sections) fail(422,'Escolha ao menos uma seção.');
        $recipient=$export?text($d,'recipient',3,200):''; $purpose=$export?text($d,'purpose',5,300):''; $rkind=$export?choice($d['recipient_kind']??'other',array_keys(RECIPIENT_KINDS)):'other';
        // Terceiros (outro profissional, operadora, outro): só com autorização de compartilhamento registrada (e responsável legal ativo para menores).
        if (in_array($rkind,['professional','insurer','other'],true)) {
            if (!consentGranted($c,$pid,'external_sharing')) fail(422,'Registre a autorização de compartilhamento do paciente antes de exportar para terceiros.','consent_required');
            if (isMinor($c,$p) && !scalar('SELECT 1 FROM md_patient_guardians WHERE tenant_id=? AND patient_id=? AND is_legal=1 AND revoked_at IS NULL AND valid_from<=? AND (valid_until IS NULL OR valid_until>=?) LIMIT 1',[$t,$pid,today($c),today($c)])) fail(422,'Paciente menor: cadastre o responsável legal antes de compartilhar.','guardian_required');
        }
        $html='<h1>Prontuário médico</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).($p['birth_date']?' · Nasc. '.esc(brDate($p['birth_date'])):'').' · Período: '.esc(brDate($from)).' a '.esc(brDate($to)).' · Gerado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p>';
        if ($export) $html.='<p><strong>Destinatário:</strong> '.esc(RECIPIENT_KINDS[$rkind]).' · '.esc($recipient).' · <strong>Finalidade:</strong> '.esc($purpose).'</p>';
        $html.=recordHtml($c,$p,$from,$to,$sections).'<p class="muted" style="margin-top:20px">Somente registros finalizados. Documento sem assinatura digital qualificada. O conteúdo clínico é de responsabilidade do profissional que o registrou.</p>';
        write($c,function() use($c,$t,$pid,$export,$recipient,$rkind,$purpose,$sections,$from,$to) {
            if ($export) { $id=insert('md_exports',['tenant_id'=>$t,'patient_id'=>$pid,'recipient'=>$recipient,'recipient_kind'=>$rkind,'purpose'=>$purpose,'sections'=>implode(',',$sections),'period_from'=>$from,'period_to'=>$to,'actor_id'=>$c['id']]); trail($c,'record.exported','md_patient',$pid,['export_id'=>$id,'recipient_kind'=>$rkind,'sections'=>$sections]); }
            else trail($c,'record.pdf_exported','md_patient',$pid);
        });
        sendFile(pdfBytes($html),'application/pdf',($export?'exportacao-':'prontuario-').$pid.'.pdf');
    }
    if ($route==='record/exports' && $method==='GET') {
        $p=(int)owned($c,'md_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'documents');
        return ['items'=>rows('SELECT e.id,e.recipient,e.recipient_kind,e.purpose,e.sections,e.period_from,e.period_to,e.created_at,u.name actor_name FROM md_exports e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.patient_id=? ORDER BY e.id DESC',[$t,$p]),'sections'=>EXPORT_SECTIONS,'recipient_kinds'=>RECIPIENT_KINDS];
    }
    fail(404,'Operação não encontrada.');
}
