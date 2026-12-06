<?php
declare(strict_types=1);
// Prontuário fonoaudiológico: anamneses versionadas por área e faixa etária, anotações, adendos após finalização,
// linha do tempo, PDF e exportação clínica autorizada (com destinatário e finalidade). Conteúdo cifrado. O sistema não diagnostica.
namespace VC\SP;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Assessments.php';
require_once __DIR__.'/Therapy.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

/** Campos padrão da anamnese. Cada um aceita valor, "não avaliado" ou "não se aplica". */
const ANAMNESIS_FIELDS=['chief_complaint'=>['Queixa principal',3000],'development'=>['Histórico de desenvolvimento',6000],'communication'=>['Comunicação',4000],'schooling'=>['Escolaridade',2000],
    'feeding'=>['Alimentação',3000],'hearing'=>['Audição',3000],'voice'=>['Voz',3000],'history'=>['Antecedentes relevantes',4000],'medications'=>['Medicamentos informados',2000],
    'referrals'=>['Encaminhamentos e profissionais envolvidos',2000],'notes'=>['Observações',4000]];
const AGE_BANDS=['todas'=>'Todas as idades','0-3'=>'0 a 3 anos','4-11'=>'4 a 11 anos','12-17'=>'12 a 17 anos','adulto'=>'Adulto','idoso'=>'Idoso'];
const FIELD_STATES=['value','not_assessed','not_applicable'];

function recordPurpose(int $t,int $id,int $v): string { return "$t:sp_record:$id:$v"; }
/** Campo padrão: texto, ou marcado como não avaliado / não se aplica. */
function standardField(array $src,string $k,int $max): array|string {
    $raw=$src[$k]??''; if (is_array($raw)) { $st=choice($raw['state']??'value',FIELD_STATES); return $st==='value'?['state'=>'value','value'=>text($raw,'value',0,$max)]:['state'=>$st,'value'=>null]; }
    return text($src,$k,0,$max);
}
function recordContent(string $kind,array $d,?array $fields,bool $strict): array {
    $src=is_array($d['content']??null)?$d['content']:[]; $out=[];
    if ($kind==='anamnesis') {
        foreach (ANAMNESIS_FIELDS as $k=>[,$max]) $out[$k]=standardField($src,$k,$max);
        $tags=is_array($d['alert_tags']??null)?$d['alert_tags']:[];
        $out['alert_tags']=array_values(array_unique(array_map(fn($x)=>is_string($x)&&isset(ALERT_TAGS[$x])?$x:fail(422,'Marcador de alerta inválido.'),$tags)));
        $out['answers']=$fields?answersValue($fields,$d['answers']??[],$strict):[];
        if ($strict && (is_string($out['chief_complaint']) && $out['chief_complaint']==='')) fail(422,'Registre a queixa principal (ou marque não avaliado) antes de finalizar.');
    } else { $out['notes']=text($src,'notes',0,6000); if ($strict && $out['notes']==='') fail(422,'Escreva a anotação antes de finalizar.'); }
    return $out;
}
function recordOwned(array $c,mixed $id,bool $write=false): array {
    $r=owned($c,'sp_records',$id,'Registro'); clinicalAccess($c,(int)$r['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$r['professional_id']!==$c['id']) fail(403,'Somente o autor altera este registro.','forbidden');
    return $r;
}
function templateFields(array $c,?int $versionId): ?array {
    if (!$versionId) return null; $v=row('SELECT fields_json FROM sp_anamnesis_template_versions WHERE tenant_id=? AND id=?',[$c['tenant_id'],$versionId]); return $v?json_decode($v['fields_json'],true):null;
}
function shown(mixed $v): string { if (is_array($v)) return ($v['state']??'')==='not_assessed'?'Não avaliado':(($v['state']??'')==='not_applicable'?'Não se aplica':(string)($v['value']??'')); return $v===true?'Sim':($v===false?'Não':(string)$v); }

/** Seções do prontuário em HTML para PDF e exportação. Somente registros finalizados. */
function recordHtml(array $c,array $p,string $from,string $to,array $sections): string {
    $t=$c['tenant_id']; $pid=(int)$p['id']; $h='';
    if (in_array('records',$sections,true)) foreach (rows("SELECT r.*,u.name author,mm.professional_registration reg FROM sp_records r JOIN users u ON u.id=r.professional_id JOIN sp_memberships mm ON mm.tenant_id=r.tenant_id AND mm.user_id=r.professional_id WHERE r.tenant_id=? AND r.patient_id=? AND r.status='final' AND r.recorded_on BETWEEN ? AND ? ORDER BY r.recorded_on,r.id",[$t,$pid,$from,$to]) as $r) {
        $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $h.='<h2>'.($r['kind']==='anamnesis'?'Anamnese':'Anotação').' · '.esc(brDate($r['recorded_on'])).'</h2><p class="muted">'.esc($r['author']).($r['reg']?' · '.esc($r['reg']):'').'</p><table>';
        $def=$r['kind']==='anamnesis'?ANAMNESIS_FIELDS:['notes'=>['Anotação']];
        foreach ($def as $k=>[$l]) { $v=shown($x[$k]??''); if ($v!=='') $h.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($v)).'</td></tr>'; }
        if (!empty($x['alert_tags'])) $h.='<tr><th>Marcadores</th><td>'.esc(implode(', ',array_map(fn($k)=>ALERT_TAGS[$k]??$k,$x['alert_tags']))).'</td></tr>';
        foreach (templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null)??[] as $f) { $v=shown($x['answers'][$f['key']]??''); if ($v!=='') $h.='<tr><th>'.esc($f['label']).'</th><td>'.esc($v).'</td></tr>'; }
        foreach (addendaList($c,'record',(int)$r['id']) as $a) $h.='<tr><th>Adendo · '.esc(utcToLocal($c,$a['created_at'])->format('d/m/Y H:i')).'</th><td>'.esc($a['author_name']).': '.nl2br(esc($a['text'])).' <em>('.esc($a['reason']).')</em></td></tr>';
        $h.='</table>';
    }
    if (in_array('assessments',$sections,true)) $h.=assessmentsHtml($c,$pid,$from,$to);
    if (in_array('sessions',$sections,true)) $h.=sessionsHtml($c,$pid,$from,$to);
    if (in_array('plans',$sections,true)) $h.=plansHtml($c,$pid);
    return $h;
}
const EXPORT_SECTIONS=['records'=>'Anamneses e anotações','assessments'=>'Avaliações','plans'=>'Planos terapêuticos','sessions'=>'Sessões'];

function clinicalRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Modelos de anamnese (versionados, por área e faixa etária) ----------
    if ($route==='anamnesis/templates' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT t.id,t.name,t.area,t.age_band,t.active,t.current_version,v.id version_id,v.fields_json FROM sp_anamnesis_templates t JOIN sp_anamnesis_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.area,t.name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items,'standard_fields'=>array_map(fn($x)=>$x[0],ANAMNESIS_FIELDS),'alert_tags'=>ALERT_TAGS,'areas'=>AREAS,'age_bands'=>AGE_BANDS];
    }
    if (($route==='anamnesis/templates' || preg_match('#^anamnesis/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'settings.manage') && !can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $name=text($d,'name',2,160); $fields=fieldsValue($d['fields']??[]); $active=!array_key_exists('active',$d)||flag($d,'active');
        $area=choice($d['area']??'geral',array_keys(AREAS)); $age=choice($d['age_band']??'todas',array_keys(AGE_BANDS));
        return write($c,function() use($c,$t,$m,$name,$fields,$active,$area,$age) {
            if (empty($m[1])) { $id=insert('sp_anamnesis_templates',['tenant_id'=>$t,'name'=>$name,'area'=>$area,'age_band'=>$age,'active'=>$active?1:0]); insert('sp_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'fields_json'=>json($fields),'created_by'=>$c['id']]); trail($c,'anamnesis.template_created','sp_anamnesis_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'sp_anamnesis_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if (json_decode((string)scalar('SELECT fields_json FROM sp_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v]),true)!==$fields) { $v++; insert('sp_anamnesis_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'fields_json'=>json($fields),'created_by'=>$c['id']]); }
            query('UPDATE sp_anamnesis_templates SET name=?,area=?,age_band=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$area,$age,$active?1:0,$v,$t,$o['id']]);
            trail($c,'anamnesis.template_updated','sp_anamnesis_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Anamneses e anotações ----------
    if ($route==='records' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows("SELECT r.id,r.kind,r.recorded_on,r.status,r.version,r.appointment_id,u.name professional_name,t.name template_name,(SELECT COUNT(*) FROM sp_addenda a WHERE a.tenant_id=r.tenant_id AND a.entity='record' AND a.entity_id=r.id) addenda FROM sp_records r JOIN users u ON u.id=r.professional_id LEFT JOIN sp_anamnesis_template_versions v ON v.tenant_id=r.tenant_id AND v.id=r.template_version_id LEFT JOIN sp_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE r.tenant_id=? AND r.patient_id=? ORDER BY r.recorded_on DESC,r.id DESC",[$t,$p])];
    }
    if ($route==='records' && $method==='POST') {
        $d=body(); $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $kind=choice($d['kind']??'',['anamnesis','note']); $on=dateValue($d['recorded_on']??today($c)); if ($on>today($c)) fail(422,'A data do registro não pode estar no futuro.');
        $tv=null; $fields=null;
        if ($kind==='anamnesis' && idOrNull($d['template_id']??null)) { $tp=owned($c,'sp_anamnesis_templates',$d['template_id'],'Modelo'); if (!$tp['active']) fail(422,'Modelo inativo.'); $tv=(int)scalar('SELECT id FROM sp_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); $fields=templateFields($c,$tv); }
        $final=flag($d,'finalize'); $content=recordContent($kind,$d,$fields,$final);
        return write($c,function() use($c,$t,$p,$kind,$tv,$on,$content,$final) {
            $id=insert('sp_records',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'kind'=>$kind,'template_version_id'=>$tv,'recorded_on'=>$on,'encrypted_payload'=>'pending']);
            $cipher=encrypt(json($content),recordPurpose($t,$id,1)); query('UPDATE sp_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[$cipher,$t,$id]);
            if ($final) { revisionSave($c,'record',$id,1,$cipher,'Finalização'); query("UPDATE sp_records SET status='final',finalized_at=? WHERE tenant_id=? AND id=?",[now(),$t,$id]); }
            trail($c,'record.created','sp_record',$id,['kind'=>$kind,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^records/(\d+)$#',$route,$m) && $method==='GET') {
        $r=recordOwned($c,$m[1]); $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        $tpl=$r['template_version_id']?row('SELECT v.version,v.fields_json,t.name FROM sp_anamnesis_template_versions v JOIN sp_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$r['template_version_id']]):null;
        write($c,fn()=>trail($c,'record.viewed','sp_record',(int)$r['id']));
        return ['id'=>(int)$r['id'],'patient_id'=>(int)$r['patient_id'],'kind'=>$r['kind'],'recorded_on'=>$r['recorded_on'],'status'=>$r['status'],'version'=>(int)$r['version'],'finalized_at'=>$r['finalized_at'],'content'=>$x,
            'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true)]:null,'labels'=>array_map(fn($f)=>$f[0],$r['kind']==='anamnesis'?ANAMNESIS_FIELDS:['notes'=>['Anotação']]),'alert_tags'=>ALERT_TAGS,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$r['professional_id']]),'can_edit'=>$r['status']==='draft' && (int)$r['professional_id']===$c['id'] && can($c,'clinical.write'),'can_addendum'=>$r['status']==='final' && can($c,'clinical.write'),'addenda'=>addendaList($c,'record',(int)$r['id'])];
    }
    if (preg_match('#^records/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $r=recordOwned($c,$m[1]); clinicalAccess($c,(int)$r['patient_id'],'clinical.write'); if ($r['status']!=='final') fail(422,'Rascunhos são editados diretamente. Adendos valem para registros finalizados.');
        return write($c,fn()=>['id'=>addendumAdd($c,'record',(int)$r['id'],$d)]);
    }
    if (preg_match('#^records/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $r=recordOwned($c,$m[1],true); $r=lockOwned($c,'sp_records',(int)$r['id'],'Registro'); $id=(int)$r['id']; $fields=templateFields($c,$r['template_version_id']?(int)$r['template_version_id']:null);
            if ((int)$r['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($r['status']==='final') { if ($action==='/finalize') return ['status'=>'final','already'=>true]; fail(422,'Registro finalizado: o original é preservado. Use um adendo identificado.'); }
            if ($action==='/finalize') {
                $x=json_decode(decrypt($r['encrypted_payload'],recordPurpose($t,$id,(int)$r['version'])),true);
                recordContent($r['kind'],['content'=>$x,'alert_tags'=>$x['alert_tags']??[],'answers'=>$x['answers']??[]],$fields,true);
                revisionSave($c,'record',$id,(int)$r['version'],$r['encrypted_payload'],'Finalização');
                query("UPDATE sp_records SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'record.finalized','sp_record',$id); return ['status'=>'final'];
            }
            $content=recordContent($r['kind'],$d,$fields,false);
            query('UPDATE sp_records SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),recordPurpose($t,$id,(int)$r['version'])),now(),$t,$id]);
            trail($c,'record.draft_saved','sp_record',$id); return ['saved'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/alerts$#',$route,$m) && $method==='GET') { $p=(int)owned($c,'sp_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p); return patientAlerts($c,$p)+['all_labels'=>ALERT_TAGS]; }
    // ---------- Linha do tempo ----------
    if ($route==='record/timeline' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $items=array_merge(
            rows("SELECT 'record' type,x.id,x.recorded_on date,x.kind sub,x.status,u.name author,'' title FROM sp_records x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'assessment' type,x.id,x.assessed_on date,x.domain sub,x.status,u.name author,'' title FROM sp_assessments x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'session' type,x.id,x.held_on date,x.attendance sub,x.status,u.name author,'' title FROM sp_sessions x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'plan' type,x.id,DATE(x.created_at) date,'' sub,x.status,u.name author,'' title FROM sp_care_plans x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            rows("SELECT 'episode' type,x.id,x.started_on date,x.area sub,x.status,u.name author,'' title FROM sp_episodes x JOIN users u ON u.id=x.professional_id WHERE x.tenant_id=? AND x.patient_id=?",[$t,$p]),
            can($c,'documents')?rows("SELECT 'document' type,x.id,DATE(x.created_at) date,x.kind sub,x.status,u.name author,x.title FROM sp_documents x JOIN users u ON u.id=x.author_id WHERE x.tenant_id=? AND x.patient_id=? AND x.voided_at IS NULL",[$t,$p]):[],
            can($c,'attachments')?rows("SELECT 'attachment' type,x.id,x.taken_on date,x.category sub,'' status,u.name author,x.title FROM sp_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL",[$t,$p]):[]
        );
        usort($items,fn($a,$b)=>[$b['date'],$b['type'],$b['id']]<=>[$a['date'],$a['type'],$a['id']]);
        return ['items'=>$items];
    }
    // ---------- PDF do prontuário e exportação clínica autorizada ----------
    if (($route==='record/pdf' && $method==='GET') || ($route==='record/export' && $method==='POST')) {
        $export=$route==='record/export'; $d=$export?body():$_GET;
        $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],$export?'documents':'clinical.read'); $pid=(int)$p['id'];
        $from=dateValue($d['from']??'2000-01-01'); $to=dateValue($d['to']??today($c)); if ($to<$from) fail(422,'Período inválido.');
        $sections=$export?array_values(array_unique(array_map(fn($x)=>choice($x,array_keys(EXPORT_SECTIONS)),is_array($d['sections']??null)?$d['sections']:[]))):array_keys(EXPORT_SECTIONS);
        if (!$sections) fail(422,'Escolha ao menos uma seção.');
        $recipient=$export?text($d,'recipient',3,200):''; $purpose=$export?text($d,'purpose',5,300):'';
        $html='<h1>Prontuário fonoaudiológico</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).($p['birth_date']?' · Nasc. '.esc(brDate($p['birth_date'])):'').' · Período: '.esc(brDate($from)).' a '.esc(brDate($to)).' · Gerado em '.esc(utcToLocal($c,now())->format('d/m/Y H:i')).' por '.esc($c['name']).'</p>';
        if ($export) $html.='<p><strong>Destinatário:</strong> '.esc($recipient).' · <strong>Finalidade:</strong> '.esc($purpose).'</p>';
        $html.=recordHtml($c,$p,$from,$to,$sections).'<p class="muted" style="margin-top:20px">Somente registros finalizados. Documento sem assinatura digital qualificada. O conteúdo clínico é de responsabilidade do profissional que o registrou.</p>';
        write($c,function() use($c,$t,$pid,$export,$recipient,$purpose,$sections,$from,$to) {
            if ($export) { $id=insert('sp_exports',['tenant_id'=>$t,'patient_id'=>$pid,'recipient'=>$recipient,'purpose'=>$purpose,'sections'=>implode(',',$sections),'period_from'=>$from,'period_to'=>$to,'actor_id'=>$c['id']]); trail($c,'record.exported','sp_patient',$pid,['export_id'=>$id,'sections'=>$sections]); }
            else trail($c,'record.pdf_exported','sp_patient',$pid);
        });
        sendFile(pdfBytes($html),'application/pdf',($export?'exportacao-':'prontuario-').$pid.'.pdf');
    }
    if ($route==='record/exports' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'documents');
        return ['items'=>rows('SELECT e.id,e.recipient,e.purpose,e.sections,e.period_from,e.period_to,e.created_at,u.name actor_name FROM sp_exports e JOIN users u ON u.id=e.actor_id WHERE e.tenant_id=? AND e.patient_id=? ORDER BY e.id DESC',[$t,$p]),'sections'=>EXPORT_SECTIONS];
    }
    fail(404,'Operação não encontrada.');
}
