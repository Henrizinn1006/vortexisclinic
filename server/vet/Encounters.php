<?php
declare(strict_types=1);
// Atendimentos (SOAP) e dados clínicos estruturados: alergias, medicamentos em uso e sinais vitais com unidade explícita.
// Rascunho -> finalizado (conteúdo original, autor, data e versão preservados, com hash de integridade). Depois de finalizado: só adendo.
// Códigos diagnósticos vêm de catálogo importado pela clínica (licença e versão declaradas) e são escolhidos pelo veterinário. Sem inferência,
// sem sugestão de diagnóstico, cálculo de dose ou tratamento. Toda leitura e escrita valida a permissão clínica.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

/** Campos do atendimento, agrupados em S (subjetivo), O (objetivo), A (avaliação) e P (plano). */
const ENCOUNTER_FIELDS=['chief_complaint'=>['Queixa principal (relato do tutor)',2000,'S'],'anamnesis'=>['Anamnese / histórico atual',8000,'S'],'diet_env'=>['Alimentação e ambiente atuais',3000,'S'],
    'physical_exam'=>['Exame físico (mucosas, hidratação, linfonodos, palpação etc.)',8000,'O'],'assessment'=>['Avaliação clínica',6000,'A'],
    'procedures'=>['Procedimentos realizados',4000,'P'],'conduct'=>['Conduta',6000,'P'],'guidance'=>['Orientações ao tutor',4000,'P'],'plan'=>['Plano de retorno',2000,'P']];
const SOAP=['S'=>'Subjetivo','O'=>'Objetivo','A'=>'Avaliação','P'=>'Plano'];
const HYPOTHESIS_KINDS=['hypothesis'=>'Hipótese diagnóstica','confirmed'=>'Diagnóstico registrado pelo veterinário'];
const SEVERITIES=['leve'=>'Leve','moderada'=>'Moderada','grave'=>'Grave','desconhecida'=>'Não informada'];

function encounterPurpose(int $t,int $id,int $v): string { return "$t:vt_encounter:$id:$v"; }
function allergyPurpose(int $t,int $id,int $v): string { return "$t:vt_allergy:$id:$v"; }
function medicationPurpose(int $t,int $id,int $v): string { return "$t:vt_medication:$id:$v"; }
function vitalPurpose(int $t,int $id): string { return "$t:vt_vital:$id"; }

/** Hipóteses: código opcional de catálogo ativo (conferido no servidor) + descrição livre do veterinário. */
function hypothesesValue(array $c,mixed $list): array {
    if ($list===null || $list==='') return []; if (!is_array($list) || count($list)>20) fail(422,'Até 20 hipóteses por atendimento.'); $out=[];
    foreach ($list as $h) {
        if (!is_array($h)) fail(422,'Hipótese inválida.'); $code=strtoupper(trim((string)($h['code']??''))); $cat=idOrNull($h['catalog_id']??null); $desc=text($h,'description',0,300);
        $item=['kind'=>choice($h['kind']??'hypothesis',array_keys(HYPOTHESIS_KINDS)),'code'=>'','catalog_id'=>null,'catalog'=>'','description'=>$desc];
        if ($code!=='') {
            if (!$cat) fail(422,'Escolha o catálogo do código.'); $k=owned($c,'vt_code_catalogs',$cat,'Catálogo'); if (!$k['active']) fail(422,'Catálogo inativo.');
            $found=scalar('SELECT description FROM vt_codes WHERE tenant_id=? AND catalog_id=? AND code=?',[$c['tenant_id'],$cat,$code]); if ($found===false || $found===null) fail(422,"Código $code não existe no catálogo {$k['name']} {$k['version']}.");
            $item=['code'=>$code,'catalog_id'=>(int)$cat,'catalog'=>$k['name'].' '.$k['version'],'description'=>$desc!==''?$desc:(string)$found]+$item;
        } elseif ($desc==='') fail(422,'Informe a descrição ou o código da hipótese.');
        $out[]=$item;
    }
    return $out;
}
function encounterContent(array $c,array $d,?array $fields,bool $strict): array {
    $src=is_array($d['content']??null)?$d['content']:$d; $out=[];
    foreach (ENCOUNTER_FIELDS as $k=>[,$max]) $out[$k]=text($src,$k,0,$max);
    $out['hypotheses']=hypothesesValue($c,$src['hypotheses']??[]);
    $out['answers']=$fields?answersValue($fields,$src['answers']??[],$strict):[];
    if ($strict) { if ($out['chief_complaint']==='') fail(422,'Registre a queixa principal antes de finalizar.','validation',['chief_complaint'=>'Obrigatório.']);
        if ($out['assessment']==='' && $out['conduct']==='') fail(422,'Registre a avaliação ou a conduta antes de finalizar.'); }
    return $out;
}
function encounterOwned(array $c,mixed $id,bool $write=false): array {
    $e=owned($c,'vt_encounters',$id,'Atendimento'); clinicalAccess($c,(int)$e['animal_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$e['professional_id']!==$c['id']) fail(403,'Somente o(a) veterinário(a) autor(a) altera este atendimento.','forbidden');
    return $e;
}
function encounterData(array $c,array $e): array { return json_decode(decrypt($e['encrypted_payload'],encounterPurpose($c['tenant_id'],(int)$e['id'],(int)$e['version'])),true); }
function contentHash(array $c,string $entity,int $id,int $version,array $content,int $author,string $at): string { return hash('sha256',json(['tenant'=>$c['tenant_id'],'entity'=>$entity,'id'=>$id,'version'=>$version,'author'=>$author,'at'=>$at,'content'=>$content])); }

function summaryHtml(array $c,int $pid): string {
    $t=$c['tenant_id']; $h='<h2>Resumo clínico</h2><table>';
    $al=patientAlerts($c,$pid)['allergies']; $h.='<tr><th style="width:30%">Alergias ativas</th><td>'.($al?implode('<br>',array_map(fn($a)=>esc($a['substance']).($a['reaction']?' — '.esc($a['reaction']):'').' ('.esc(SEVERITIES[$a['severity']]??'').'; registrado por '.esc($a['recorded_by']).' em '.esc(brDate($a['recorded_at'])).')',$al)):'Nenhuma registrada').'</td></tr>';
    $meds=medicationRows($c,$pid,'active'); $h.='<tr><th>Medicamentos em uso (informados)</th><td>'.($meds?implode('<br>',array_map(fn($m)=>esc($m['name']).' '.esc(trim($m['dose'].' '.$m['unit'])).' '.esc($m['route']).' '.esc($m['frequency']),$meds)):'Nenhum registrado').'</td></tr>';
    $v=vitalRows($c,$pid,1)[0]??null; $h.='<tr><th>Últimos sinais vitais</th><td>'.($v?esc(utcToLocal($c,$v['measured_at'])->format('d/m/Y H:i')).': '.esc(implode(' · ',array_map(fn($k,$x)=>VITALS[$k][0].' '.str_replace('.',',',$x).' '.VITALS[$k][1],array_keys($v['values']),$v['values']))):'Sem registro').'</td></tr></table>';
    return $h;
}
function encountersHtml(array $c,int $pid,string $from,string $to): string {
    $t=$c['tenant_id']; [$a,$b]=dayBounds($c,$from,$to); $h='';
    foreach (rows("SELECT e.*,u.name author,mm.crmv,mm.crmv_uf FROM vt_encounters e JOIN users u ON u.id=e.professional_id JOIN vt_memberships mm ON mm.tenant_id=e.tenant_id AND mm.user_id=e.professional_id WHERE e.tenant_id=? AND e.animal_id=? AND e.status='final' AND e.started_at>=? AND e.started_at<? ORDER BY e.started_at",[$t,$pid,$a,$b]) as $e) {
        $x=encounterData($c,$e); $h.='<h2>Atendimento · '.esc(utcToLocal($c,$e['started_at'])->format('d/m/Y H:i')).'</h2><p class="muted">'.esc($e['author']).($e['crmv']?' · CRMV '.esc($e['crmv'].'/'.$e['crmv_uf']):'').' · versão '.(int)$e['version'].' · integridade '.esc(substr((string)$e['content_hash'],0,16)).'</p><table>';
        foreach (ENCOUNTER_FIELDS as $k=>[$l,,$g]) if (($x[$k]??'')!=='') $h.='<tr><th style="width:30%">'.esc($g.' · '.$l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
        if ($x['hypotheses']??[]) $h.='<tr><th>Hipóteses / diagnósticos</th><td>'.implode('<br>',array_map(fn($y)=>esc(HYPOTHESIS_KINDS[$y['kind']]).': '.($y['code']?esc($y['code'].' ('.$y['catalog'].') — '):'').esc($y['description']),$x['hypotheses'])).'</td></tr>';
        foreach (addendaList($c,'encounter',(int)$e['id']) as $ad) $h.='<tr><th>Adendo · '.esc(utcToLocal($c,$ad['created_at'])->format('d/m/Y H:i')).'</th><td>'.esc($ad['author_name']).': '.nl2br(esc($ad['text'])).' <em>('.esc($ad['reason']).')</em></td></tr>';
        $h.='</table>';
    }
    return $h;
}
function medicationRows(array $c,int $pid,?string $status=null): array {
    $t=$c['tenant_id']; $out=[];
    foreach (rows('SELECT m.*,u.name author FROM vt_medications m JOIN users u ON u.id=m.recorded_by WHERE m.tenant_id=? AND m.animal_id=?'.($status?' AND m.status=?':'').' ORDER BY m.status,m.id DESC',$status?[$t,$pid,$status]:[$t,$pid]) as $r)
        $out[]=['id'=>(int)$r['id'],'status'=>$r['status'],'version'=>(int)$r['version'],'recorded_by'=>$r['author'],'updated_at'=>$r['updated_at']]+json_decode(decrypt($r['encrypted_payload'],medicationPurpose($t,(int)$r['id'],(int)$r['version'])),true);
    return $out;
}
function vitalRows(array $c,int $pid,int $limit=50): array {
    $t=$c['tenant_id']; $out=[];
    foreach (rows("SELECT v.*,u.name author FROM vt_vitals v JOIN users u ON u.id=v.recorded_by WHERE v.tenant_id=? AND v.animal_id=? AND v.error_at IS NULL ORDER BY v.measured_at DESC LIMIT $limit",[$t,$pid]) as $r)
        $out[]=['id'=>(int)$r['id'],'measured_at'=>$r['measured_at'],'encounter_id'=>$r['encounter_id']?(int)$r['encounter_id']:null,'recorded_by'=>$r['author'],'values'=>json_decode(decrypt($r['encrypted_payload'],vitalPurpose($t,(int)$r['id'])),true)['values']];
    return $out;
}

function encountersRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Atendimentos ----------
    if ($route==='encounters' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p);
        return ['items'=>rows('SELECT e.id,e.appointment_id,e.started_at,e.status,e.version,e.finalized_at,u.name professional_name,(SELECT COUNT(*) FROM vt_addenda a WHERE a.tenant_id=e.tenant_id AND a.entity=\'encounter\' AND a.entity_id=e.id) addenda FROM vt_encounters e JOIN users u ON u.id=e.professional_id WHERE e.tenant_id=? AND e.animal_id=? ORDER BY e.started_at DESC',[$t,$p])];
    }
    // Abertura pelo veterinário: a partir do agendamento (aguardando/confirmado) ou avulsa. O agendamento passa a "em atendimento".
    if ($route==='encounters' && $method==='POST') {
        $d=body(); $p=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $tv=null; if (idOrNull($d['template_id']??null)) { $tp=owned($c,'vt_anamnesis_templates',$d['template_id'],'Modelo'); if (!$tp['active'] || $tp['kind']!=='encounter') fail(422,'Modelo de atendimento inválido ou inativo.'); $tv=(int)scalar('SELECT id FROM vt_anamnesis_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tp['id'],$tp['current_version']]); }
        return write($c,function() use($c,$t,$p,$d,$tv) {
            $appt=null; $start=now();
            if ($aid=idOrNull($d['appointment_id']??null)) {
                $a=lockOwned($c,'vt_appointments',$aid,'Agendamento'); if ((int)$a['animal_id']!==(int)$p['id'] || $a['kind']!=='appointment') fail(422,'O agendamento é de outro animal.');
                if ((int)$a['professional_id']!==$c['id']) fail(403,'Somente o(a) veterinário(a) do agendamento abre este atendimento.','forbidden');
                if ($x=scalar('SELECT id FROM vt_encounters WHERE tenant_id=? AND appointment_id=?',[$t,$aid])) return ['id'=>(int)$x,'existing'=>true];
                if (!in_array($a['status'],['scheduled','confirmed','waiting','in_progress'],true)) fail(422,'Este agendamento não está aberto para atendimento.');
                if ($a['status']!=='in_progress') { query("UPDATE vt_appointments SET status='in_progress',attendance='present',version=version+1 WHERE tenant_id=? AND id=?",[$t,$aid]);
                    insert('vt_appointment_events',['tenant_id'=>$t,'appointment_id'=>$aid,'actor_id'=>$c['id'],'action'=>'status','details'=>json(['from'=>$a['status'],'to'=>'in_progress','reason'=>'Atendimento aberto'])]); }
                $appt=$aid;
            }
            $id=insert('vt_encounters',['tenant_id'=>$t,'animal_id'=>$p['id'],'professional_id'=>$c['id'],'appointment_id'=>$appt,'template_version_id'=>$tv,'started_at'=>$start,'encrypted_payload'=>'pending']);
            $empty=encounterContent($c,[],null,false);
            query('UPDATE vt_encounters SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($empty),encounterPurpose($t,$id,1)),$t,$id]);
            trail($c,'encounter.opened','vt_encounter',$id,['appointment_id'=>$appt]); return ['id'=>$id,'existing'=>false];
        });
    }
    if (preg_match('#^encounters/(\d+)$#',$route,$m) && $method==='GET') {
        $e=encounterOwned($c,$m[1]); $x=encounterData($c,$e);
        $tpl=$e['template_version_id']?row('SELECT v.version,v.fields_json,t.name FROM vt_anamnesis_template_versions v JOIN vt_anamnesis_templates t ON t.tenant_id=v.tenant_id AND t.id=v.template_id WHERE v.tenant_id=? AND v.id=?',[$t,$e['template_version_id']]):null;
        write($c,fn()=>trail($c,'encounter.viewed','vt_encounter',(int)$e['id']));
        return ['id'=>(int)$e['id'],'animal_id'=>(int)$e['animal_id'],'appointment_id'=>$e['appointment_id']?(int)$e['appointment_id']:null,'started_at'=>$e['started_at'],'status'=>$e['status'],'version'=>(int)$e['version'],'finalized_at'=>$e['finalized_at'],'content_hash'=>$e['content_hash'],
            'content'=>$x,'fields'=>array_map(fn($f)=>['label'=>$f[0],'max'=>$f[1],'group'=>$f[2]],ENCOUNTER_FIELDS),'soap'=>SOAP,'hypothesis_kinds'=>HYPOTHESIS_KINDS,'template'=>$tpl?['name'=>$tpl['name'],'version'=>(int)$tpl['version'],'fields'=>json_decode($tpl['fields_json'],true)]:null,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$e['professional_id']]),'can_edit'=>$e['status']==='draft' && (int)$e['professional_id']===$c['id'] && can($c,'clinical.write'),'can_addendum'=>$e['status']==='final' && can($c,'clinical.write'),
            'addenda'=>addendaList($c,'encounter',(int)$e['id']),'versions'=>revisionList($c,'encounter',(int)$e['id']),'vitals'=>array_values(array_filter(vitalRows($c,(int)$e['animal_id'],100),fn($v)=>$v['encounter_id']===(int)$e['id'])),'alerts'=>patientAlerts($c,(int)$e['animal_id'])];
    }
    if (preg_match('#^encounters/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $e=encounterOwned($c,$m[1]); clinicalAccess($c,(int)$e['animal_id'],'clinical.write'); if ($e['status']!=='final') fail(422,'Rascunhos são editados diretamente. Adendos valem para atendimentos finalizadas.');
        return write($c,fn()=>['id'=>addendumAdd($c,'encounter',(int)$e['id'],$d)]);
    }
    if (preg_match('#^encounters/(\d+)/versions/(\d+)$#',$route,$m) && $method==='GET') { $e=encounterOwned($c,$m[1]); write($c,fn()=>trail($c,'encounter.version_viewed','vt_encounter',(int)$e['id'],['version'=>(int)$m[2]])); return revisionGet($c,'encounter',(int)$e['id'],(int)$m[2],encounterPurpose($t,(int)$e['id'],(int)$m[2])); }
    if (preg_match('#^encounters/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $fin=($m[2]??'')==='/finalize';
        return write($c,function() use($c,$t,$m,$d,$fin) {
            $e=encounterOwned($c,$m[1],true); $e=lockOwned($c,'vt_encounters',(int)$e['id'],'Atendimento'); $id=(int)$e['id'];
            if ((int)$e['version']!==integer($d['version']??0)) fail(409,'O atendimento foi alterada em outra janela. Recarregue antes de salvar.','version_conflict');
            if ($e['status']==='final') { if ($fin) return ['status'=>'final','already'=>true]; fail(422,'Atendimento finalizado: o original é preservado. Use um adendo identificado.'); }
            $fields=templateFields($c,$e['template_version_id']?(int)$e['template_version_id']:null);
            // Salvar pode vir junto com finalizar (mesmo conteúdo). Sem conteúdo novo, finaliza o rascunho salvo.
            $content=array_key_exists('content',$d)?encounterContent($c,$d,$fields,$fin):encounterData($c,$e);
            if ($fin) encounterContent($c,['content'=>$content],$fields,true);
            $cipher=encrypt(json($content),encounterPurpose($t,$id,(int)$e['version']));
            query('UPDATE vt_encounters SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,now(),$t,$id]);
            if (!$fin) { trail($c,'encounter.draft_saved','vt_encounter',$id); return ['saved'=>true]; }
            $at=now(); $hash=contentHash($c,'encounter',$id,(int)$e['version'],$content,$c['id'],$at);
            revisionSave($c,'encounter',$id,(int)$e['version'],$cipher,'Finalização');
            query("UPDATE vt_encounters SET status='final',finalized_at=?,content_hash=?,updated_at=? WHERE tenant_id=? AND id=?",[$at,$hash,$at,$t,$id]);
            trail($c,'encounter.finalized','vt_encounter',$id,['hash'=>$hash]); return ['status'=>'final','content_hash'=>$hash];
        });
    }
    // ---------- Catálogos de códigos (importados pela clínica) ----------
    if ($route==='codes' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden'); $q=text($_GET,'q',0,80); $cat=idOrNull($_GET['catalog_id']??null);
        $w='c.tenant_id=? AND k.active=1'; $a=[$t]; if ($cat) { $w.=' AND c.catalog_id=?'; $a[]=$cat; } if ($q!=='') { $w.=' AND (c.code LIKE ? OR c.description LIKE ?)'; array_push($a,strtoupper($q).'%','%'.$q.'%'); }
        return ['items'=>rows("SELECT c.catalog_id,k.name catalog_name,k.version,c.code,c.description FROM vt_codes c JOIN vt_code_catalogs k ON k.tenant_id=c.tenant_id AND k.id=c.catalog_id WHERE $w ORDER BY c.code LIMIT 30",$a)];
    }
    if ($route==='catalogs' && $method==='GET') { if (!can($c,'settings.manage') && !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT k.id,k.name,k.version,k.license_note,k.active,k.created_at,u.name imported_by_name,(SELECT COUNT(*) FROM vt_codes c WHERE c.tenant_id=k.tenant_id AND c.catalog_id=k.id) codes FROM vt_code_catalogs k JOIN users u ON u.id=k.imported_by WHERE k.tenant_id=? ORDER BY k.active DESC,k.name,k.version',[$t]),
            'note'=>'Importe somente catálogos que a clínica tem direito de usar, com a versão vigente. O Vortexis não fornece catálogos nem sugere códigos.']; }
    if ($route==='catalogs' && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,120); $ver=text($d,'version',1,40); $lic=text($d,'license_note',10,500);
        if (!flag($d,'license_confirmed')) fail(422,'Confirme que a clínica tem direito de uso deste catálogo.');
        $lines=preg_split('/\r?\n/',(string)($d['content']??'')); if (count($lines)>30000) fail(422,'Até 30.000 linhas por importação.'); $codes=[];
        foreach ($lines as $i=>$l) { if (trim($l)==='') continue; $parts=str_getcsv($l,';'); $code=strtoupper(trim($parts[0]??'')); $desc=trim($parts[1]??'');
            if (!preg_match('/^[A-Z0-9.\-]{1,20}$/',$code) || $desc==='' || mb_strlen($desc)>300) fail(422,'Linha '.($i+1).' inválida. Use: CÓDIGO;descrição'); $codes[$code]=$desc; }
        if (!$codes) fail(422,'Nenhum código encontrado.');
        return write($c,function() use($c,$t,$name,$ver,$lic,$codes) {
            if (scalar('SELECT 1 FROM vt_code_catalogs WHERE tenant_id=? AND name=? AND version=?',[$t,$name,$ver])) fail(409,'Esta versão do catálogo já foi importada. Catálogos não são alterados: importe outra versão.');
            $id=insert('vt_code_catalogs',['tenant_id'=>$t,'name'=>$name,'version'=>$ver,'license_note'=>$lic,'imported_by'=>$c['id']]);
            foreach (array_chunk($codes,500,true) as $chunk) { $sql=[]; $args=[]; foreach ($chunk as $k=>$v) { $sql[]='(?,?,?,?)'; array_push($args,$t,$id,$k,$v); } query('INSERT INTO vt_codes(tenant_id,catalog_id,code,description) VALUES '.implode(',',$sql),$args); }
            trail($c,'catalog.imported','vt_code_catalog',$id,['name'=>$name,'version'=>$ver,'codes'=>count($codes)]); return ['id'=>$id,'codes'=>count($codes)];
        });
    }
    if (preg_match('#^catalogs/(\d+)/(activate|deactivate)$#',$route,$m) && $method==='POST') { $c=permit('settings.manage');
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'vt_code_catalogs',(int)$m[1],'Catálogo'); query('UPDATE vt_code_catalogs SET active=? WHERE tenant_id=? AND id=?',[$m[2]==='activate'?1:0,$t,$k['id']]); trail($c,'catalog.'.$m[2].'d','vt_code_catalog',(int)$k['id']); return ['active'=>$m[2]==='activate']; }); }
    // ---------- Alergias ----------
    if ($route==='allergies' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p); $out=[];
        foreach (rows('SELECT a.*,u.name author FROM vt_allergies a JOIN users u ON u.id=a.recorded_by WHERE a.tenant_id=? AND a.animal_id=? ORDER BY a.status,a.id DESC',[$t,$p]) as $r)
            $out[]=['id'=>(int)$r['id'],'status'=>$r['status'],'version'=>(int)$r['version'],'recorded_by'=>$r['author'],'updated_at'=>$r['updated_at']]+json_decode(decrypt($r['encrypted_payload'],allergyPurpose($t,(int)$r['id'],(int)$r['version'])),true);
        return ['items'=>$out,'severities'=>SEVERITIES,'sources'=>INFORMANTS];
    }
    if ($route==='allergies' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.write');
        $x=['substance'=>text($d,'substance',2,160),'reaction'=>text($d,'reaction',0,500),'severity'=>choice($d['severity']??'desconhecida',array_keys(SEVERITIES)),'source'=>choice($d['source']??'patient_report',array_keys(INFORMANTS)),'onset'=>text($d,'onset',0,80),'notes'=>text($d,'notes',0,500)];
        return write($c,function() use($c,$t,$p,$x) { $id=insert('vt_allergies',['tenant_id'=>$t,'animal_id'=>$p,'encrypted_payload'=>'pending','recorded_by'=>$c['id']]);
            query('UPDATE vt_allergies SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),allergyPurpose($t,$id,1)),$t,$id]); trail($c,'allergy.recorded','vt_allergy',$id,['animal_id'=>$p]); return ['id'=>$id]; });
    }
    // Inativar alergia ou suspender medicamento: nova versão com motivo; a anterior fica no histórico.
    if (preg_match('#^(allergies|medications)/(\d+)/(inactivate|stop)$#',$route,$m) && $method==='POST') {
        $d=body(); $reason=text($d,'reason',3,300); $tb='vt_'.$m[1]; $ent=$m[1]==='allergies'?'allergy':'medication'; $pf=$ent==='allergy'?'VC\VT\allergyPurpose':'VC\VT\medicationPurpose';
        if (($ent==='allergy')!==($m[3]==='inactivate')) fail(404,'Operação não encontrada.');
        return write($c,function() use($c,$t,$m,$d,$reason,$tb,$ent,$pf) {
            $r=lockOwned($c,$tb,(int)$m[2],'Registro'); clinicalAccess($c,(int)$r['animal_id'],'clinical.write'); if ($r['status']!=='active') return ['already'=>true];
            $v=(int)$r['version']; $x=json_decode(decrypt($r['encrypted_payload'],$pf($t,(int)$r['id'],$v)),true);
            revisionSave($c,$ent,(int)$r['id'],$v,$r['encrypted_payload'],$reason);
            $x['status_reason']=$reason; if ($ent==='medication') $x['stopped_on']=dateValue($d['stopped_on']??today($c));
            query("UPDATE $tb SET status=?,version=?,encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?",[$ent==='allergy'?'inactive':'stopped',$v+1,encrypt(json($x),$pf($t,(int)$r['id'],$v+1)),now(),$t,$r['id']]);
            trail($c,$ent.'.'.($ent==='allergy'?'inactivated':'stopped'),$tb,(int)$r['id'],['reason'=>$reason]); return ['status'=>$ent==='allergy'?'inactive':'stopped'];
        });
    }
    // ---------- Medicamentos em uso (informados; não é prescrição) ----------
    if ($route==='medications' && $method==='GET') { $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p); return ['items'=>medicationRows($c,$p),'sources'=>INFORMANTS]; }
    if ($route==='medications' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.write');
        $x=['name'=>text($d,'name',2,160),'dose'=>text($d,'dose',0,40),'unit'=>text($d,'unit',0,20),'route'=>text($d,'route',0,60),'frequency'=>text($d,'frequency',0,120),'started_on'=>dateValue($d['started_on']??null,true),'source'=>choice($d['source']??'patient_report',array_keys(INFORMANTS)),'notes'=>text($d,'notes',0,500)];
        if ($x['dose']!=='' && $x['unit']==='') fail(422,'Informe a unidade da dose (ex.: mg, mL, gotas).','validation',['unit'=>'Obrigatória com a dose.']);
        return write($c,function() use($c,$t,$p,$x) { $id=insert('vt_medications',['tenant_id'=>$t,'animal_id'=>$p,'encrypted_payload'=>'pending','recorded_by'=>$c['id']]);
            query('UPDATE vt_medications SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),medicationPurpose($t,$id,1)),$t,$id]); trail($c,'medication.recorded','vt_medication',$id,['animal_id'=>$p]); return ['id'=>$id]; });
    }
    // ---------- Sinais vitais (sempre com unidade) ----------
    if ($route==='vitals' && $method==='GET') { $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,can($c,'clinical.read')?'clinical.read':'clinical.assist'); $sv=json_decode((string)scalar('SELECT s.vitals_json FROM vt_animals a JOIN vt_species s ON s.tenant_id=a.tenant_id AND s.id=a.species_id WHERE a.tenant_id=? AND a.id=?',[$t,$p]),true)?:[]; $keep=$sv?array_flip($sv):VITALS; return ['items'=>vitalRows($c,$p,200),'definitions'=>array_intersect_key(array_map(fn($v)=>['label'=>$v[0],'unit'=>$v[1],'min'=>$v[2],'max'=>$v[3]],VITALS),$keep)]; }
    if ($route==='vitals' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.assist');
        $at=($d['measured_local']??'')!==''?localToUtc($c,$d['measured_local'],'momento da medida'):now(); if ($at>gmdate('Y-m-d H:i:s',time()+300)) fail(422,'A medida não pode estar no futuro.');
        $vals=[]; foreach (is_array($d['values']??null)?$d['values']:[] as $k=>$v) { if (!isset(VITALS[$k])) fail(422,'Sinal vital desconhecido: '.$k); $n=numberValue($v,VITALS[$k][0],VITALS[$k][2],VITALS[$k][3],1); if ($n!==null) $vals[$k]=$n; }
        if (!$vals) fail(422,'Informe ao menos um sinal vital.');
        if (isset($vals['systolic'])!==isset($vals['diastolic'])) fail(422,'Informe pressão sistólica e diastólica juntas.');
        $enc=idOrNull($d['encounter_id']??null); if ($enc) { $e=owned($c,'vt_encounters',$enc,'Atendimento'); if ((int)$e['animal_id']!==$p) fail(422,'O atendimento é de outro animal.'); }
        return write($c,function() use($c,$t,$p,$at,$vals,$enc) { $id=insert('vt_vitals',['tenant_id'=>$t,'animal_id'=>$p,'encounter_id'=>$enc,'measured_at'=>$at,'encrypted_payload'=>'pending','recorded_by'=>$c['id']]);
            query('UPDATE vt_vitals SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['values'=>$vals,'units'=>array_map(fn($k)=>VITALS[$k][1],array_combine(array_keys($vals),array_keys($vals)))]),vitalPurpose($t,$id)),$t,$id]);
            trail($c,'vital.recorded','vt_vital',$id,['animal_id'=>$p]); return ['id'=>$id]; });
    }
    if (preg_match('#^vitals/(\d+)/error$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $v=lockOwned($c,'vt_vitals',(int)$m[1],'Medida'); clinicalAccess($c,(int)$v['animal_id'],'clinical.assist'); if ($v['error_at']) return ['already'=>true];
            query('UPDATE vt_vitals SET error_at=?,error_reason=? WHERE tenant_id=? AND id=?',[now(),$reason,$t,$v['id']]); trail($c,'vital.marked_error','vt_vital',(int)$v['id'],['reason'=>$reason]); return ['error'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
