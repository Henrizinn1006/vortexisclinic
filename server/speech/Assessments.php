<?php
declare(strict_types=1);
// Avaliações fonoaudiológicas por domínio e instrumentos cadastrados pelo profissional (versão, referência, licença).
// Medidas e escores são registrados manualmente. Sem valores normativos embutidos e sem classificação automática.
namespace VC\SP;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const EARS=['right'=>'Orelha direita','left'=>'Orelha esquerda','both'=>'Bilateral','na'=>'Não se aplica'];
function assessmentPurpose(int $t,int $id,int $v): string { return "$t:sp_assessment:$id:$v"; }
/** Medida registrada: rótulo, valor numérico ou "não avaliado", unidade e método. Audição aceita orelha e frequência. */
function measureList(mixed $src,string $domain): array {
    $out=[]; foreach (array_slice(is_array($src)?$src:[],0,120) as $i=>$m) {
        if (!is_array($m)) continue; $label=text($m,'label',0,120); if ($label==='') continue;
        $state=choice($m['state']??'value',['value','not_assessed','not_applicable']);
        $row=['label'=>$label,'state'=>$state,'value'=>$state==='value'?numberValue($m['value']??null,$label,-9999,99999,2):null,'unit'=>text($m,'unit',0,30),'method'=>text($m,'method',0,120),'note'=>text($m,'note',0,300)];
        if ($state==='value' && $row['value']===null) fail(422,"$label: informe o valor ou marque não avaliado.");
        if ($domain==='audicao') { $row['ear']=choice($m['ear']??'na',array_keys(EARS)); $row['frequency_hz']=($m['frequency_hz']??'')===''?null:integer($m['frequency_hz'],20,20000); }
        $out[]=$row;
    }
    return $out;
}
function assessmentContent(array $c,array $d,?array $instrument,bool $strict): array {
    $domain=choice($d['domain']??'',array_keys(DOMAINS));
    $x=['method'=>text($d,'method',0,300),'conditions'=>text($d,'conditions',0,1000),'observations'=>text($d,'observations',0,8000),'interpretation'=>text($d,'interpretation',0,8000),
        'measures'=>measureList($d['measures']??[],$domain),'scores'=>$instrument?answersValue(json_decode($instrument['fields_json'],true),$d['scores']??[],$strict):[]];
    if ($strict && $x['observations']==='' && !$x['measures'] && !$x['scores']) fail(422,'Registre observações, medidas ou escores antes de finalizar.');
    return $x;
}
function assessmentOwned(array $c,mixed $id,bool $write=false): array {
    $a=owned($c,'sp_assessments',$id,'Avaliação'); clinicalAccess($c,(int)$a['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$a['professional_id']!==$c['id']) fail(403,'Somente o fonoaudiólogo que registrou altera esta avaliação.','forbidden');
    return $a;
}
function assessmentsHtml(array $c,int $pid,string $from,string $to): string {
    $t=$c['tenant_id']; $h='';
    foreach (rows("SELECT a.*,u.name author,i.name instrument,i.version_label FROM sp_assessments a JOIN users u ON u.id=a.professional_id LEFT JOIN sp_instruments i ON i.tenant_id=a.tenant_id AND i.id=a.instrument_id WHERE a.tenant_id=? AND a.patient_id=? AND a.status='final' AND a.assessed_on BETWEEN ? AND ? ORDER BY a.assessed_on,a.id",[$t,$pid,$from,$to]) as $a) {
        $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        $h.='<h2>Avaliação · '.esc(DOMAINS[$a['domain']]).' · '.esc(brDate($a['assessed_on'])).'</h2><p class="muted">'.esc($a['author']).($a['instrument']?' · Instrumento: '.esc($a['instrument'].' '.$a['version_label']):'').'</p><table>';
        foreach (['method'=>'Método','conditions'=>'Condições de coleta','observations'=>'Observações','interpretation'=>'Interpretação registrada pelo profissional'] as $k=>$l) if (($x[$k]??'')!=='') $h.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
        foreach ($x['measures'] as $mm) $h.='<tr><th>'.esc($mm['label'].(isset($mm['ear'])&&$mm['ear']!=='na'?' · '.EARS[$mm['ear']]:'').(!empty($mm['frequency_hz'])?' · '.$mm['frequency_hz'].' Hz':'')).'</th><td>'.esc($mm['state']==='value'?str_replace('.',',',$mm['value']).' '.$mm['unit']:($mm['state']==='not_assessed'?'Não avaliado':'Não se aplica')).($mm['method']?' · '.esc($mm['method']):'').'</td></tr>';
        foreach (addendaList($c,'assessment',(int)$a['id']) as $ad) $h.='<tr><th>Adendo</th><td>'.esc($ad['author_name']).': '.nl2br(esc($ad['text'])).' <em>('.esc($ad['reason']).')</em></td></tr>';
        $h.='</table>';
    }
    return $h;
}
function assessmentsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Instrumentos e protocolos cadastrados ----------
    if ($route==='instruments' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'activities.manage')) fail(403,'Sem permissão.','forbidden');
        $items=rows('SELECT id,name,domain,version_label,reference,license_note,fields_json,active,version FROM sp_instruments WHERE tenant_id=? ORDER BY active DESC,domain,name',[$t]);
        foreach ($items as &$i) { $i['fields']=json_decode($i['fields_json'],true); unset($i['fields_json']); }
        return ['items'=>$items,'domains'=>DOMAINS,'note'=>'Cadastre apenas instrumentos que a clínica tem direito de usar. O sistema não inclui testes protegidos nem valores normativos.'];
    }
    if (($route==='instruments' || preg_match('#^instruments/(\d+)$#',$route,$m)) && $method==='POST') {
        if (!can($c,'activities.manage') && !can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $v=['name'=>text($d,'name',2,160),'domain'=>choice($d['domain']??'',array_keys(DOMAINS)),'version_label'=>text($d,'version_label',0,40),'reference'=>text($d,'reference',0,500),'license_note'=>text($d,'license_note',0,500),'fields_json'=>json(fieldsValue($d['fields']??[],60)),'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        if (!flag($d,'rights_confirmed') && empty($m[1])) fail(422,'Confirme que a clínica tem direito de uso do instrumento (licença ou protocolo próprio).','rights_required');
        return write($c,function() use($c,$t,$m,$v,$d) {
            if (empty($m[1])) { $id=insert('sp_instruments',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'instrument.created','sp_instrument',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'sp_instruments',(int)$m[1],'Instrumento');
            // Avaliações antigas guardam os escores da época; mudar campos de um instrumento já usado exige nova versão.
            if ($o['fields_json']!==$v['fields_json'] && scalar('SELECT 1 FROM sp_assessments WHERE tenant_id=? AND instrument_id=? LIMIT 1',[$t,$o['id']])) fail(409,'Instrumento já usado em avaliações: cadastre uma nova versão em vez de alterar os campos.','instrument_in_use');
            query('UPDATE sp_instruments SET name=?,domain=?,version_label=?,reference=?,license_note=?,fields_json=?,active=?,version=version+1 WHERE tenant_id=? AND id=?',[...array_values($v),$t,$o['id']]);
            trail($c,'instrument.updated','sp_instrument',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Avaliações ----------
    if ($route==='assessments' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows("SELECT a.id,a.domain,a.assessed_on,a.status,a.version,a.episode_id,u.name professional_name,i.name instrument_name FROM sp_assessments a JOIN users u ON u.id=a.professional_id LEFT JOIN sp_instruments i ON i.tenant_id=a.tenant_id AND i.id=a.instrument_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.assessed_on DESC,a.id DESC",[$t,$p]),'domains'=>DOMAINS,'ears'=>EARS];
    }
    if ($route==='assessments' && $method==='POST') {
        $d=body(); $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $on=dateValue($d['assessed_on']??today($c)); if ($on>today($c)) fail(422,'A data da avaliação não pode estar no futuro.');
        $inst=idOrNull($d['instrument_id']??null)?owned($c,'sp_instruments',$d['instrument_id'],'Instrumento'):null; if ($inst && !$inst['active']) fail(422,'Instrumento inativo.');
        $domain=choice($d['domain']??'',array_keys(DOMAINS)); if ($inst && $inst['domain']!==$domain) fail(422,'O instrumento é de outro domínio.');
        $episode=episodeValue($c,$d['episode_id']??null,(int)$p['id']); $final=flag($d,'finalize'); $x=assessmentContent($c,$d,$inst,$final);
        return write($c,function() use($c,$t,$p,$on,$inst,$domain,$episode,$final,$x) {
            $id=insert('sp_assessments',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'episode_id'=>$episode,'domain'=>$domain,'instrument_id'=>$inst?$inst['id']:null,'assessed_on'=>$on,'encrypted_payload'=>'pending']);
            query('UPDATE sp_assessments SET encrypted_payload=?,status=?,finalized_at=? WHERE tenant_id=? AND id=?',[encrypt(json($x),assessmentPurpose($t,$id,1)),$final?'final':'draft',$final?now():null,$t,$id]);
            trail($c,'assessment.created','sp_assessment',$id,['domain'=>$domain,'final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^assessments/(\d+)$#',$route,$m) && $method==='GET') {
        $a=assessmentOwned($c,$m[1]); $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        $inst=$a['instrument_id']?row('SELECT id,name,version_label,reference,license_note,fields_json FROM sp_instruments WHERE tenant_id=? AND id=?',[$t,$a['instrument_id']]):null; if ($inst) { $inst['fields']=json_decode($inst['fields_json'],true); unset($inst['fields_json']); }
        write($c,fn()=>trail($c,'assessment.viewed','sp_assessment',(int)$a['id']));
        return ['id'=>(int)$a['id'],'patient_id'=>(int)$a['patient_id'],'domain'=>$a['domain'],'domain_label'=>DOMAINS[$a['domain']],'assessed_on'=>$a['assessed_on'],'status'=>$a['status'],'version'=>(int)$a['version'],'episode_id'=>$a['episode_id'],'content'=>$x,'instrument'=>$inst,'ears'=>EARS,
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$a['professional_id']]),'can_edit'=>$a['status']==='draft' && (int)$a['professional_id']===$c['id'] && can($c,'clinical.write'),'can_addendum'=>$a['status']==='final' && can($c,'clinical.write'),'addenda'=>addendaList($c,'assessment',(int)$a['id'])];
    }
    if (preg_match('#^assessments/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $a=assessmentOwned($c,$m[1]); clinicalAccess($c,(int)$a['patient_id'],'clinical.write'); if ($a['status']!=='final') fail(422,'Rascunhos são editados diretamente.');
        return write($c,fn()=>['id'=>addendumAdd($c,'assessment',(int)$a['id'],$d)]);
    }
    if (preg_match('#^assessments/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $a=assessmentOwned($c,$m[1],true); $a=lockOwned($c,'sp_assessments',(int)$a['id'],'Avaliação'); $id=(int)$a['id'];
            if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A avaliação foi alterada. Recarregue.','version_conflict');
            if ($a['status']==='final') { if ($action) return ['status'=>'final','already'=>true]; fail(422,'Avaliação finalizada: o original é preservado. Use um adendo.'); }
            $inst=$a['instrument_id']?row('SELECT * FROM sp_instruments WHERE tenant_id=? AND id=?',[$t,$a['instrument_id']]):null;
            if ($action) {
                $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,$id,(int)$a['version'])),true);
                assessmentContent($c,['domain'=>$a['domain'],'scores'=>$x['scores']]+$x,$inst,true);
                query("UPDATE sp_assessments SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'assessment.finalized','sp_assessment',$id); return ['status'=>'final'];
            }
            $x=assessmentContent($c,['domain'=>$a['domain']]+$d,$inst,false);
            query('UPDATE sp_assessments SET encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($x),assessmentPurpose($t,$id,(int)$a['version'])),now(),$t,$id]);
            trail($c,'assessment.draft_saved','sp_assessment',$id); return ['saved'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
