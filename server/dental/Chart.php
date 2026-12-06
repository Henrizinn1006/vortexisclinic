<?php
declare(strict_types=1);
// Odontograma: dentição permanente e decídua com numeração FDI, superfícies validadas no servidor,
// estados registrados pelo dentista (nenhum diagnóstico é derivado), versões datadas por atendimento,
// adendos auditáveis após a finalização, comparação entre versões e PDF legível com legenda.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

/** Superfícies: M mesial, D distal, V vestibular, L lingual/palatina, O oclusal (posteriores), I incisal (anteriores). */
const SURFACES=['M'=>'Mesial','D'=>'Distal','V'=>'Vestibular','L'=>'Lingual/palatina','O'=>'Oclusal','I'=>'Incisal'];
/** Estados do odontograma. scope: tooth (dente inteiro) ou surface (exige superfícies). Somente o que o dentista registra. */
const CHART_STATES=[
    'sound'=>['Hígido','tooth'],'caries'=>['Cárie registrada pelo profissional','surface'],'restoration'=>['Restauração','surface'],'sealant'=>['Selante','surface'],
    'fracture'=>['Fratura','surface'],'missing'=>['Ausente','tooth'],'extraction'=>['Extração indicada','tooth'],'implant'=>['Implante','tooth'],
    'crown'=>['Coroa/prótese','tooth'],'bridge'=>['Prótese fixa (elemento)','tooth'],'denture'=>['Prótese removível','tooth'],'endo'=>['Tratamento endodôntico','tooth'],
    'unerupted'=>['Não erupcionado','tooth'],'other'=>['Outro (descrever)','tooth'],
];
/** Natureza do registro: condição existente, procedimento planejado ou procedimento executado. Diferenciados por cor, símbolo e texto na interface. */
const ENTRY_KINDS=['existing'=>'Condição existente','planned'=>'Planejado','done'=>'Executado'];
const DENTITIONS=['permanent'=>'Permanente','deciduous'=>'Decídua','mixed'=>'Mista'];

function isPermanentTooth(int $t): bool { $q=intdiv($t,10); $p=$t%10; return $q>=1 && $q<=4 && $p>=1 && $p<=8; }
function isDeciduousTooth(int $t): bool { $q=intdiv($t,10); $p=$t%10; return $q>=5 && $q<=8 && $p>=1 && $p<=5; }
function isAnterior(int $t): bool { return $t%10<=3; }
/** Valida dente (FDI) conforme a dentição do registro. */
function toothValue(mixed $v,string $dentition='mixed'): int {
    $t=integer($v,11,85);
    $ok=match($dentition) { 'permanent'=>isPermanentTooth($t), 'deciduous'=>isDeciduousTooth($t), default=>isPermanentTooth($t)||isDeciduousTooth($t) };
    if (!$ok) fail(422,"Dente $t inválido para a dentição ".mb_strtolower(DENTITIONS[$dentition]??'mista').' (numeração FDI).','invalid_tooth');
    return $t;
}
/** Superfícies aplicáveis: incisal só em anteriores, oclusal só em posteriores. Retorna em ordem canônica. */
function surfacesValue(mixed $v,int $tooth): string {
    $list=is_array($v)?$v:str_split(strtoupper(preg_replace('/[^A-Za-z]/','',(string)$v)));
    $list=array_values(array_unique(array_map(fn($x)=>strtoupper((string)$x),$list)));
    $allowed=isAnterior($tooth)?['M','D','V','L','I']:['M','D','V','L','O'];
    foreach ($list as $s) if (!in_array($s,$allowed,true)) fail(422,"Superfície $s não se aplica ao dente $tooth.",'invalid_surface');
    return implode('',array_values(array_intersect(array_keys(SURFACES),$list)));
}
function chartPurpose(int $t,int $id,int $rev): string { return "$t:dt_chart:$id:$rev"; }
function addendumPurpose(int $t,int $id): string { return "$t:dt_chart_addendum:$id"; }
function entryValue(array $c,array $e,string $dentition): array {
    $tooth=toothValue($e['tooth']??0,$dentition); $state=choice($e['state']??'',array_keys(CHART_STATES)); $kind=choice($e['kind']??'existing',array_keys(ENTRY_KINDS));
    $surfaces=CHART_STATES[$state][1]==='surface'?surfacesValue($e['surfaces']??[],$tooth):'';
    if (CHART_STATES[$state][1]==='surface' && $surfaces==='') fail(422,CHART_STATES[$state][0].": informe as superfícies do dente $tooth.",'invalid_surface');
    $proc=idOrNull($e['procedure_id']??null); if ($proc) owned($c,'dt_procedures',$proc,'Procedimento');
    $label=$state==='other'?text($e,'label',2,80):'';
    return ['tooth'=>$tooth,'surfaces'=>$surfaces,'state'=>$state,'kind'=>$kind,'procedure_id'=>$proc,'label'=>$label,'note'=>text($e,'note',0,300)];
}
function entriesValue(array $c,mixed $list,string $dentition): array {
    if (!is_array($list) || count($list)>400) fail(422,'Registros do odontograma inválidos.');
    $out=[]; $seen=[];
    foreach ($list as $e) { if (!is_array($e)) fail(422,'Registro inválido.'); $v=entryValue($c,$e,$dentition); $k=$v['tooth'].'|'.$v['surfaces'].'|'.$v['state'].'|'.$v['kind']; if (isset($seen[$k])) continue; $seen[$k]=true; $out[]=$v; }
    usort($out,fn($a,$b)=>[$a['tooth'],$a['surfaces'],$a['state']]<=>[$b['tooth'],$b['surfaces'],$b['state']]);
    return $out;
}
function chartOwned(array $c,mixed $id,string $perm='clinical.read'): array { $ch=owned($c,'dt_chart_versions',$id,'Odontograma'); clinicalAccess($c,(int)$ch['patient_id'],$perm); return $ch; }
/** Conteúdo efetivo: registro original mais as alterações dos adendos, em ordem. O original nunca é reescrito. */
function chartContent(array $c,array $ch): array {
    $t=$c['tenant_id']; $x=json_decode(decrypt($ch['encrypted_payload'],chartPurpose($t,(int)$ch['id'],(int)$ch['revision'])),true);
    $entries=$x['entries']; $addenda=[];
    foreach (rows('SELECT a.id,a.encrypted_payload,a.created_at,u.name author FROM dt_chart_addenda a JOIN users u ON u.id=a.author_id WHERE a.tenant_id=? AND a.chart_id=? ORDER BY a.id',[$t,$ch['id']]) as $a) {
        $p=json_decode(decrypt($a['encrypted_payload'],addendumPurpose($t,(int)$a['id'])),true);
        $key=fn($e)=>$e['tooth'].'|'.$e['surfaces'].'|'.$e['state'].'|'.$e['kind'];
        $remove=array_map($key,$p['remove']); $entries=array_values(array_filter($entries,fn($e)=>!in_array($key($e),$remove,true)));
        foreach ($p['add'] as $e) $entries[]=$e;
        $addenda[]=['id'=>(int)$a['id'],'created_at'=>$a['created_at'],'author'=>$a['author'],'reason'=>$p['reason'],'text'=>$p['text'],'add'=>$p['add'],'remove'=>$p['remove']];
    }
    usort($entries,fn($a,$b)=>[$a['tooth'],$a['surfaces'],$a['state']]<=>[$b['tooth'],$b['surfaces'],$b['state']]);
    return ['entries'=>$entries,'original'=>$x['entries'],'notes'=>$x['notes']??'','addenda'=>$addenda];
}
/** Diferenças entre duas versões (efetivas): incluído, removido. */
function chartDiff(array $a,array $b): array {
    $key=fn($e)=>$e['tooth'].'|'.$e['surfaces'].'|'.$e['state'].'|'.$e['kind'];
    $ka=array_combine(array_map($key,$a),$a)?:[]; $kb=array_combine(array_map($key,$b),$b)?:[];
    $out=[];
    foreach ($kb as $k=>$e) if (!isset($ka[$k])) $out[]=['change'=>'added']+$e;
    foreach ($ka as $k=>$e) if (!isset($kb[$k])) $out[]=['change'=>'removed']+$e;
    usort($out,fn($x,$y)=>[$x['tooth'],$x['change']]<=>[$y['tooth'],$y['change']]);
    return $out;
}
function entryLabel(array $e): string {
    return (CHART_STATES[$e['state']][0]??$e['state']).($e['label']?' ('.$e['label'].')':'').($e['surfaces']!==''?' · '.implode('/',str_split($e['surfaces'])):'').' · '.ENTRY_KINDS[$e['kind']];
}
function chartRow(array $c,array $ch): array {
    return ['id'=>(int)$ch['id'],'patient_id'=>(int)$ch['patient_id'],'dentition'=>$ch['dentition'],'charted_on'=>$ch['charted_on'],'status'=>$ch['status'],'revision'=>(int)$ch['revision'],
        'appointment_id'=>$ch['appointment_id']?(int)$ch['appointment_id']:null,'based_on_id'=>$ch['based_on_id']?(int)$ch['based_on_id']:null,'finalized_at'=>$ch['finalized_at'],
        'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$ch['professional_id']]),'can_edit'=>$ch['status']==='draft' && (int)$ch['professional_id']===$c['id'] && can($c,'clinical.write'),
        'can_finalize'=>$ch['status']==='draft' && $c['is_professional'] && can($c,'clinical.validate')];
}
function chartPdf(array $c,array $ch,array $patient): string {
    $x=chartContent($c,$ch); $by=[];
    foreach ($x['entries'] as $e) $by[$e['tooth']][]=$e;
    $rowsFor=function(array $teeth) use($by) { $h='<tr>'; foreach ($teeth as $t) { $txt=isset($by[$t])?implode('<br>',array_map(fn($e)=>esc(['existing'=>'●','planned'=>'○','done'=>'✓'][$e['kind']].' '.(CHART_STATES[$e['state']][0]).($e['surfaces']!==''?' '.$e['surfaces']:'')),$by[$t])):'—'; $h.='<td style="vertical-align:top;font-size:7px;width:6%"><strong>'.$t.'</strong><br>'.$txt.'</td>'; } return $h.'</tr>'; };
    $perm=[[18,17,16,15,14,13,12,11,21,22,23,24,25,26,27,28],[48,47,46,45,44,43,42,41,31,32,33,34,35,36,37,38]];
    $dec=[[55,54,53,52,51,61,62,63,64,65],[85,84,83,82,81,71,72,73,74,75]];
    $html='<h1>Odontograma</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($patient['name']).' · '.esc(brDate($ch['charted_on'])).' · Dentição '.esc(mb_strtolower(DENTITIONS[$ch['dentition']])).' · '.($ch['status']==='final'?'Finalizado':'Rascunho').'</p><p>Responsável: <strong>'.esc(scalar('SELECT name FROM users WHERE id=?',[$ch['professional_id']])).'</strong></p>';
    if ($ch['dentition']!=='deciduous') $html.='<h2>Dentição permanente</h2><table>'.$rowsFor($perm[0]).$rowsFor($perm[1]).'</table>';
    if ($ch['dentition']!=='permanent') $html.='<h2>Dentição decídua</h2><table>'.$rowsFor($dec[0]).$rowsFor($dec[1]).'</table>';
    $html.='<h2>Registros por dente</h2><table><tr><th>Dente</th><th>Registro</th><th>Observação</th></tr>';
    foreach ($x['entries'] as $e) $html.='<tr><td>'.$e['tooth'].'</td><td>'.esc(entryLabel($e)).'</td><td>'.esc($e['note']).'</td></tr>';
    $html.='</table>';
    if ($x['notes']!=='') $html.='<h2>Observações</h2><div class="box">'.nl2br(esc($x['notes'])).'</div>';
    if ($x['addenda']) { $html.='<h2>Adendos</h2>'; foreach ($x['addenda'] as $a) $html.='<p><strong>'.esc(utcToLocal($c,$a['created_at'])->format('d/m/Y H:i')).' · '.esc($a['author']).'</strong> — '.esc($a['reason']).'<br>'.nl2br(esc($a['text'])).'</p>'; }
    $html.='<p class="muted">Legenda: ● condição existente · ○ procedimento planejado · ✓ procedimento executado. Superfícies: M mesial, D distal, V vestibular, L lingual/palatina, O oclusal, I incisal. Registro feito pelo profissional; o sistema não deriva diagnósticos. Documento sem assinatura digital certificada.</p>';
    return $html;
}
function chartRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='charts/catalog' && $method==='GET') return ['surfaces'=>SURFACES,'states'=>array_map(fn($s)=>['label'=>$s[0],'scope'=>$s[1]],CHART_STATES),'kinds'=>ENTRY_KINDS,'dentitions'=>DENTITIONS];
    if ($route==='charts' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($ch)=>chartRow($c,$ch),rows('SELECT * FROM dt_chart_versions WHERE tenant_id=? AND patient_id=? ORDER BY charted_on DESC,id DESC',[$t,$p]))];
    }
    if ($route==='charts' && $method==='POST') {
        $d=body(); $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $dentition=choice($d['dentition']??'permanent',array_keys(DENTITIONS)); $on=dateValue($d['charted_on']??today($c)); if ($on>today($c)) fail(422,'A data do odontograma não pode estar no futuro.');
        $appointment=idOrNull($d['appointment_id']??null);
        if ($appointment) { $a=owned($c,'dt_appointments',$appointment,'Atendimento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O atendimento é de outro paciente.'); $on=utcToLocal($c,$a['start_at'])->format('Y-m-d'); }
        $base=idOrNull($d['based_on_id']??null); $entries=null;
        if ($base) { $b=chartOwned($c,$base); if ((int)$b['patient_id']!==(int)$p['id']) fail(422,'O odontograma de referência é de outro paciente.'); if ($b['status']!=='final') fail(422,'Parta de um odontograma finalizado.'); $entries=chartContent($c,$b)['entries']; }
        if (array_key_exists('entries',$d)) $entries=entriesValue($c,$d['entries'],$dentition);
        else foreach ($entries??[] as $e) toothValue($e['tooth'],$dentition);
        $content=['entries'=>$entries??[],'notes'=>text($d,'notes',0,4000)];
        return write($c,function() use($c,$t,$p,$dentition,$on,$appointment,$base,$content) {
            $id=insert('dt_chart_versions',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment,'based_on_id'=>$base,'dentition'=>$dentition,'charted_on'=>$on,'encrypted_payload'=>'pending']);
            query('UPDATE dt_chart_versions SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),chartPurpose($t,$id,1)),$t,$id]);
            trail($c,'chart.created','dt_chart',$id,['based_on'=>$base,'entries'=>count($content['entries'])]); return ['id'=>$id];
        });
    }
    if ($route==='charts/compare' && $method==='GET') {
        $a=chartOwned($c,$_GET['a']??0); $b=chartOwned($c,$_GET['b']??0); if ((int)$a['patient_id']!==(int)$b['patient_id']) fail(422,'Compare versões do mesmo paciente.');
        if ($a['charted_on']>$b['charted_on'] || ($a['charted_on']===$b['charted_on'] && (int)$a['id']>(int)$b['id'])) [$a,$b]=[$b,$a];
        return ['from'=>chartRow($c,$a),'to'=>chartRow($c,$b),'changes'=>array_map(fn($e)=>$e+['label'=>entryLabel($e)],chartDiff(chartContent($c,$a)['entries'],chartContent($c,$b)['entries']))];
    }
    if (preg_match('#^charts/(\d+)$#',$route,$m) && $method==='GET') {
        $ch=chartOwned($c,$m[1]); write($c,fn()=>trail($c,'chart.viewed','dt_chart',(int)$ch['id']));
        return chartRow($c,$ch)+chartContent($c,$ch)+['alerts'=>patientAlerts($c,(int)$ch['patient_id'])];
    }
    if (preg_match('#^charts/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        $ch=chartOwned($c,$m[1]); $p=row('SELECT name FROM dt_patients WHERE tenant_id=? AND id=?',[$t,$ch['patient_id']]);
        write($c,fn()=>trail($c,'chart.pdf_exported','dt_chart',(int)$ch['id'])); sendFile(pdfBytes(chartPdf($c,$ch,$p),true),'application/pdf','odontograma-'.$ch['id'].'.pdf');
    }
    if (preg_match('#^charts/(\d+)(/finalize|/addendum)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $ch=lockOwned($c,'dt_chart_versions',(int)$m[1],'Odontograma'); $id=(int)$ch['id'];
            if ($action==='/finalize') {
                validateAccess($c,(int)$ch['patient_id']);
                if ($ch['status']==='final') return ['status'=>'final','already'=>true];
                if ((int)$ch['revision']!==integer($d['revision']??0)) fail(409,'O odontograma foi alterado. Recarregue antes de finalizar.','version_conflict');
                query("UPDATE dt_chart_versions SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'chart.finalized','dt_chart',$id); return ['status'=>'final'];
            }
            if ($action==='/addendum') {
                // Correção após finalização: o original fica intacto e o adendo registra autor, data, motivo e alterações.
                validateAccess($c,(int)$ch['patient_id']); if ($ch['status']!=='final') fail(422,'Rascunhos são editados diretamente. Adendos valem para odontogramas finalizados.');
                $reason=text($d,'reason',5,500); $add=entriesValue($c,$d['add']??[],$ch['dentition']); $remove=entriesValue($c,$d['remove']??[],$ch['dentition']);
                $current=chartContent($c,$ch)['entries']; $key=fn($e)=>$e['tooth'].'|'.$e['surfaces'].'|'.$e['state'].'|'.$e['kind']; $keys=array_map($key,$current);
                foreach ($remove as $e) if (!in_array($key($e),$keys,true)) fail(422,'Registro a remover não existe no odontograma: dente '.$e['tooth'].'.');
                if (!$add && !$remove && text($d,'text',0,4000)==='') fail(422,'Descreva a correção ou informe os registros alterados.');
                $aid=insert('dt_chart_addenda',['tenant_id'=>$t,'chart_id'=>$id,'encrypted_payload'=>'pending','author_id'=>$c['id']]);
                query('UPDATE dt_chart_addenda SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['reason'=>$reason,'text'=>text($d,'text',0,4000),'add'=>$add,'remove'=>$remove]),addendumPurpose($t,$aid)),$t,$aid]);
                trail($c,'chart.addendum','dt_chart',$id,['addendum_id'=>$aid,'added'=>count($add),'removed'=>count($remove)]); return ['addendum_id'=>$aid];
            }
            clinicalAccess($c,(int)$ch['patient_id'],'clinical.write');
            if ($ch['status']==='final') fail(422,'Odontograma finalizado: registre um adendo, que preserva o original.');
            if ((int)$ch['professional_id']!==$c['id']) fail(403,'Somente quem iniciou o rascunho altera o odontograma.','forbidden');
            if ((int)$ch['revision']!==integer($d['revision']??0)) fail(409,'O odontograma foi alterado. Recarregue antes de salvar.','version_conflict');
            $content=['entries'=>entriesValue($c,$d['entries']??[],$ch['dentition']),'notes'=>text($d,'notes',0,4000)]; $rev=(int)$ch['revision']+1;
            query('UPDATE dt_chart_versions SET encrypted_payload=?,revision=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),chartPurpose($t,$id,$rev)),$rev,now(),$t,$id]);
            trail($c,'chart.draft_saved','dt_chart',$id,['revision'=>$rev]); return ['revision'=>$rev];
        });
    }
    fail(404,'Operação não encontrada.');
}
