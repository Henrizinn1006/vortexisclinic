<?php
declare(strict_types=1);
// Biblioteca de exercícios, programas domiciliares (PDF somente após aprovação), anexos clínicos privados,
// documentos e relatórios de evolução (rascunho revisado pelo profissional antes de virar PDF).
namespace VC\PH;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Clinical.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

function sanitizeImage(string $path,int $size): array {
    if ($size<1 || $size>12*1024*1024) fail(422,'Envie uma imagem JPEG, PNG ou WEBP de até 12 MB.');
    $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($path); if (!in_array($mime,['image/jpeg','image/png','image/webp'],true)) fail(422,'Tipo de arquivo não permitido. Use JPEG, PNG ou WEBP.');
    $info=@getimagesize($path); if (!$info || $info[0]<16 || $info[1]<16 || $info[0]>10000 || $info[1]>10000 || $info[0]*$info[1]>60000000) fail(422,'Imagem inválida ou com dimensões não suportadas.');
    $img=match($mime){'image/jpeg'=>@imagecreatefromjpeg($path),'image/png'=>@imagecreatefrompng($path),'image/webp'=>function_exists('imagecreatefromwebp')?@imagecreatefromwebp($path):false};
    if (!$img) fail(422,'Não foi possível ler a imagem.');
    if ($mime==='image/jpeg' && function_exists('exif_read_data')) { $exif=@exif_read_data($path); $o=(int)($exif['Orientation']??1); if ($o===3) $img=imagerotate($img,180,0); elseif ($o===6) $img=imagerotate($img,-90,0); elseif ($o===8) $img=imagerotate($img,90,0); }
    $w=imagesx($img); $h=imagesy($img); $max=2560; $scale=min(1,$max/max($w,$h));
    if ($scale<1) { $nw=(int)round($w*$scale); $nh=(int)round($h*$scale); $r=imagecreatetruecolor($nw,$nh); imagecopyresampled($r,$img,0,0,0,0,$nw,$nh,$w,$h); $img=$r; $w=$nw; $h=$nh; }
    $canvas=imagecreatetruecolor($w,$h); imagefill($canvas,0,0,imagecolorallocate($canvas,255,255,255)); imagecopy($canvas,$img,0,0,0,0,$w,$h);
    ob_start(); imagejpeg($canvas,null,88); $bytes=(string)ob_get_clean();
    return ['bytes'=>$bytes,'width'=>$w,'height'=>$h];
}
function fileStore(): string { $dir=config()['storage'].'/ph-files'; if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new \RuntimeException('storage'); return $dir; }
/** PDF: valida assinatura, tamanho e rejeita conteúdo ativo (JavaScript, ações automáticas, arquivos embutidos). */
function sanitizePdf(string $path,int $size): string {
    if ($size<100 || $size>15*1024*1024) fail(422,'Envie um PDF de até 15 MB.');
    $bytes=(string)file_get_contents($path);
    if (!str_starts_with($bytes,'%PDF-') || !str_contains(substr($bytes,-2048),'%%EOF')) fail(422,'Arquivo PDF inválido.');
    if (preg_match('#/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|RichMedia|XFA)\b#',$bytes)) fail(422,'O PDF contém conteúdo ativo ou arquivos embutidos e não pode ser aceito. Exporte novamente como PDF simples.');
    return $bytes;
}
function programPurpose(int $t,int $id,int $v): string { return "$t:ph_program:$id:$v"; }
function programOwned(array $c,mixed $id,bool $write=false): array {
    $p=owned($c,'ph_home_programs',$id,'Programa domiciliar'); clinicalAccess($c,(int)$p['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && !isManager($c) && (int)$p['professional_id']!==$c['id']) fail(403,'Somente o fisioterapeuta responsável altera o programa.','forbidden');
    return $p;
}
function programInput(array $c,array $d): array {
    $items=$d['items']??[]; if (!is_array($items) || !$items || count($items)>40) fail(422,'Inclua de 1 a 40 exercícios no programa.'); $out=[];
    foreach ($items as $i) {
        if (!is_array($i)) fail(422,'Item inválido.'); $ex=owned($c,'ph_exercises',$i['exercise_id']??0,'Exercício'); if (!$ex['active']) fail(422,'O exercício '.$ex['name'].' está inativo.');
        $out[]=['exercise_id'=>(int)$ex['id'],'name'=>$ex['name'],'instructions'=>$ex['instructions'],'precautions'=>$ex['precautions'],'media_url'=>$ex['media_url'],'sets'=>text($i,'sets',0,20),'reps'=>text($i,'reps',0,20),'load'=>text($i,'load',0,40),'time'=>text($i,'time',0,40),'frequency'=>text($i,'frequency',0,80),'notes'=>text($i,'notes',0,500)];
    }
    return ['items'=>$out,'general_instructions'=>text($d,'general_instructions',0,3000)];
}
function fillTemplate(array $c,string $body,array $patient,array $professional): string {
    return strtr($body,['{{paciente.nome}}'=>$patient['name'],'{{paciente.cpf}}'=>$patient['cpf']?:'não informado','{{paciente.nascimento}}'=>brDate($patient['birth_date']),'{{paciente.responsavel}}'=>$patient['guardian_name']?:'não se aplica',
        '{{profissional.nome}}'=>$professional['name'],'{{profissional.registro}}'=>$professional['professional_registration']?:'','{{ambiente.nome}}'=>$c['tenant']['tenant_name'],'{{data}}'=>utcToLocal($c,now())->format('d/m/Y')]);
}
/** Rascunho factual do relatório de evolução: datas, medidas e contagens. Texto clínico fica a cargo do profissional. */
function evolutionDraft(array $c,array $patient,?array $plan): string {
    $t=$c['tenant_id']; $lines=["RELATÓRIO DE EVOLUÇÃO FISIOTERAPÊUTICA (RASCUNHO PARA REVISÃO)","","Paciente: ".$patient['name'],"Data: ".utcToLocal($c,now())->format('d/m/Y')];
    if ($plan) {
        $x=planContent($c,(int)$plan['id']); $done=(int)scalar("SELECT COUNT(*) FROM ph_sessions WHERE tenant_id=? AND plan_id=? AND status='final'",[$t,$plan['id']]);
        array_push($lines,"Plano: ".$plan['title'],"Sessões realizadas: $done de ".(int)$plan['planned_sessions']." previstas","","Objetivos:");
        foreach ($x['objectives'] as $o) $lines[]="- ".$o['text'].($o['target']?" (meta: ".$o['target'].")":"");
    }
    $series=measureSeries($c,(int)$patient['id']);
    if ($series) { array_push($lines,"","Medidas registradas (primeira e última avaliação finalizada):"); foreach ($series as $s) $lines[]="- ".$s['label']." [".$s['unit'].($s['instrument']?", ".$s['instrument']:"").($s['side']?", ".$s['side']:"")."]: ".$s['first'].(count($s['points'])>1?" → ".$s['last']." (".count($s['points'])." registros)":""); }
    array_push($lines,"","Evolução e conduta (preencher pelo fisioterapeuta):","","","Este relatório foi revisado e aprovado pelo profissional responsável antes do compartilhamento.");
    return implode("\n",$lines);
}
function libraryRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Exercícios ----------
    if ($route==='exercises' && $method==='GET') {
        if (!can($c,'clinical.read') && !can($c,'exercises.manage')) fail(403,'Sem permissão.','forbidden');
        $q=text($_GET,'q',0,100); $where='tenant_id=?'; $args=[$t]; if ($q!=='') { $where.=' AND (name LIKE ? OR category LIKE ? OR region LIKE ?)'; array_push($args,"%$q%","%$q%","%$q%"); }
        if (($_GET['active']??'')==='1') $where.=' AND active=1';
        return ['items'=>rows("SELECT id,name,category,region,instructions,precautions,media_url,active,version FROM ph_exercises WHERE $where ORDER BY active DESC,category,name LIMIT 500",$args)];
    }
    if (($route==='exercises' || preg_match('#^exercises/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('exercises.manage'); $d=body(); $url=text($d,'media_url',0,500);
        if ($url!=='' && (!filter_var($url,FILTER_VALIDATE_URL) || !str_starts_with($url,'https://'))) fail(422,'Use um endereço https:// para a mídia, com uso autorizado.');
        $v=['name'=>text($d,'name',2,160),'category'=>text($d,'category',0,80),'region'=>text($d,'region',0,80),'instructions'=>text($d,'instructions',0,4000),'precautions'=>text($d,'precautions',0,2000),'media_url'=>$url,'active'=>(!array_key_exists('active',$d)||flag($d,'active'))?1:0];
        return write($c,function() use($c,$t,$m,$d,$v) {
            if (empty($m[1])) { $id=insert('ph_exercises',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'exercise.created','ph_exercise',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'ph_exercises',(int)$m[1],'Exercício'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'O exercício foi alterado. Recarregue.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE ph_exercises SET $sets,version=version+1 WHERE tenant_id=? AND id=?",array_merge(array_values($v),[$t,$o['id']]));
            trail($c,'exercise.updated','ph_exercise',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Programas domiciliares ----------
    if ($route==='programs' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows('SELECT h.id,h.title,h.status,h.review_on,h.approved_at,h.version,h.plan_id,h.created_at,u.name professional_name,(SELECT a.level FROM ph_home_program_adherence a WHERE a.tenant_id=h.tenant_id AND a.program_id=h.id ORDER BY a.reported_on DESC,a.id DESC LIMIT 1) last_adherence FROM ph_home_programs h JOIN users u ON u.id=h.professional_id WHERE h.tenant_id=? AND h.patient_id=? ORDER BY h.id DESC',[$t,$p])];
    }
    if ($route==='programs' && $method==='POST') {
        $d=body(); $p=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write'); if (!$c['is_professional']) fail(403,'Somente fisioterapeutas prescrevem programas.','forbidden');
        $plan=idOrNull($d['plan_id']??null); if ($plan) { $pl=owned($c,'ph_treatment_plans',$plan,'Plano'); if ((int)$pl['patient_id']!==(int)$p['id']) fail(422,'O plano é de outro paciente.'); }
        $content=programInput($c,$d); $title=text($d,'title',3,160); $review=dateValue($d['review_on']??null,true);
        return write($c,function() use($c,$t,$p,$plan,$content,$title,$review) {
            $id=insert('ph_home_programs',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'plan_id'=>$plan,'title'=>$title,'encrypted_payload'=>'pending','review_on'=>$review]);
            query('UPDATE ph_home_programs SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),programPurpose($t,$id,1)),$t,$id]); trail($c,'program.created','ph_home_program',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^programs/(\d+)$#',$route,$m) && $method==='GET') {
        $h=programOwned($c,$m[1]);
        return $h+['content'=>json_decode(decrypt($h['encrypted_payload'],programPurpose($t,(int)$h['id'],(int)$h['version'])),true),'encrypted_payload'=>null,
            'adherence'=>array_map(fn($a)=>['reported_on'=>$a['reported_on'],'level'=>$a['level'],'note'=>decrypt($a['encrypted_note'],"$t:ph_adherence:".$a['id']),'actor_name'=>$a['actor_name']],rows('SELECT a.*,u.name actor_name FROM ph_home_program_adherence a JOIN users u ON u.id=a.actor_id WHERE a.tenant_id=? AND a.program_id=? ORDER BY a.reported_on DESC,a.id DESC',[$t,$h['id']])),
            'can_edit'=>can($c,'clinical.write') && (isManager($c) || (int)$h['professional_id']===$c['id'])];
    }
    if (preg_match('#^programs/(\d+)(/approve|/archive|/adherence)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $h=programOwned($c,$m[1],$action!=='/adherence'); $h=lockOwned($c,'ph_home_programs',(int)$h['id'],'Programa');
            if ($action==='/adherence') {
                if (!can($c,'clinical.write')) fail(403,'Sem permissão.','forbidden');
                $on=dateValue($d['reported_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.'); $level=choice($d['level']??'',['full','partial','none']);
                $id=insert('ph_home_program_adherence',['tenant_id'=>$t,'program_id'=>$h['id'],'reported_on'=>$on,'level'=>$level,'encrypted_note'=>'pending','actor_id'=>$c['id']]);
                query('UPDATE ph_home_program_adherence SET encrypted_note=? WHERE tenant_id=? AND id=?',[encrypt(text($d,'note',0,1000),"$t:ph_adherence:$id"),$t,$id]);
                trail($c,'program.adherence_recorded','ph_home_program',(int)$h['id'],['level'=>$level]); return ['id'=>$id];
            }
            if ((int)$h['version']!==integer($d['version']??0)) fail(409,'O programa foi alterado. Recarregue.','version_conflict');
            if ($action==='/approve') { if ($h['status']!=='draft') fail(422,'Somente rascunhos podem ser aprovados.'); query("UPDATE ph_home_programs SET status='approved',approved_at=?,version=version WHERE tenant_id=? AND id=?",[now(),$t,$h['id']]); trail($c,'program.approved','ph_home_program',(int)$h['id']); return ['status'=>'approved']; }
            if ($action==='/archive') { query("UPDATE ph_home_programs SET status='archived' WHERE tenant_id=? AND id=?",[$t,$h['id']]); trail($c,'program.archived','ph_home_program',(int)$h['id']); return ['status'=>'archived']; }
            if ($h['status']==='archived') fail(422,'Programa arquivado.');
            // Revisão: nova versão volta a rascunho e exige nova aprovação antes de exportar.
            $content=programInput($c,$d); $v=(int)$h['version']+($h['status']==='approved'?1:0);
            if ($h['status']==='approved' && mb_strlen(text($d,'reason',0,300))<5) fail(422,'Informe o motivo da revisão do programa.');
            query("UPDATE ph_home_programs SET title=?,encrypted_payload=?,review_on=?,status='draft',approved_at=NULL,version=?,updated_at=? WHERE tenant_id=? AND id=?",[text($d,'title',3,160),encrypt(json($content),programPurpose($t,(int)$h['id'],$v)),dateValue($d['review_on']??null,true),$v,now(),$t,$h['id']]);
            trail($c,'program.updated','ph_home_program',(int)$h['id'],['version'=>$v,'reason'=>text($d,'reason',0,300)]); return ['version'=>$v];
        });
    }
    if (preg_match('#^programs/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        $h=programOwned($c,$m[1]); if ($h['status']!=='approved') fail(422,'Aprove o programa antes de exportar.','not_approved');
        $x=json_decode(decrypt($h['encrypted_payload'],programPurpose($t,(int)$h['id'],(int)$h['version'])),true);
        $p=row('SELECT name FROM ph_patients WHERE tenant_id=? AND id=?',[$t,$h['patient_id']]); $pro=row('SELECT u.name,m.professional_registration reg FROM users u JOIN ph_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$t,$h['professional_id']]);
        $html='<h1>'.esc($h['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($p['name']).' · Aprovado em '.esc(utcToLocal($c,$h['approved_at'])->format('d/m/Y')).' · versão '.(int)$h['version'].'</p><p>Fisioterapeuta: <strong>'.esc($pro['name']).'</strong>'.($pro['reg']?' · '.esc($pro['reg']):'').'</p>';
        if ($x['general_instructions']!=='') $html.='<div class="box">'.nl2br(esc($x['general_instructions'])).'</div>';
        foreach ($x['items'] as $i=>$e) $html.='<h2>'.($i+1).'. '.esc($e['name']).'</h2><p>'.esc(implode(' · ',array_filter([$e['sets']?$e['sets'].' séries':'',$e['reps']?$e['reps'].' repetições':'',$e['load']?'carga '.$e['load']:'',$e['time']?'tempo '.$e['time']:'',$e['frequency']]))).'</p>'.($e['instructions']?'<p>'.nl2br(esc($e['instructions'])).'</p>':'').($e['precautions']?'<p><strong>Atenção:</strong> '.nl2br(esc($e['precautions'])).'</p>':'').($e['notes']?'<p><em>'.nl2br(esc($e['notes'])).'</em></p>':'');
        $html.='<p class="muted" style="margin-top:20px">Programa prescrito e aprovado pelo fisioterapeuta. Em caso de dor ou desconforto, interrompa e entre em contato com a clínica.</p>';
        write($c,fn()=>trail($c,'program.pdf_exported','ph_home_program',(int)$h['id']));
        sendFile(pdfBytes($html),'application/pdf','programa-domiciliar-'.$h['id'].'.pdf');
    }
    // ---------- Anexos clínicos ----------
    if ($route==='attachments' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'attachments');
        return ['items'=>rows('SELECT x.id,x.category,x.title,x.taken_on,x.mime,x.byte_size,x.assessment_id,x.session_id,x.created_at,u.name uploaded_by_name FROM ph_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL ORDER BY x.taken_on DESC,x.id DESC',[$t,$p])];
    }
    if ($route==='attachments' && $method==='POST') {
        $p=(int)owned($c,'ph_patients',$_POST['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'attachments');
        $cat=choice($_POST['category']??'',['exam','image','referral','other']); $title=text($_POST,'title',2,160); $on=dateValue($_POST['taken_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.');
        $as=idOrNull($_POST['assessment_id']??null); if ($as) { $x=owned($c,'ph_assessments',$as,'Avaliação'); if ((int)$x['patient_id']!==$p) fail(422,'Avaliação de outro paciente.'); }
        $se=idOrNull($_POST['session_id']??null); if ($se) { $x=owned($c,'ph_sessions',$se,'Sessão'); if ((int)$x['patient_id']!==$p) fail(422,'Sessão de outro paciente.'); }
        $file=$_FILES['file']??null; if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) fail(422,'Selecione um arquivo válido.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime==='application/pdf') { $bytes=sanitizePdf($file['tmp_name'],(int)$file['size']); $type='application/pdf'; }
        elseif (in_array($mime,['image/jpeg','image/png','image/webp'],true)) { $bytes=sanitizeImage($file['tmp_name'],(int)$file['size'])['bytes']; $type='image/jpeg'; }
        else fail(422,'Tipo de arquivo não permitido. Use PDF, JPEG, PNG ou WEBP.');
        $dir=fileStore(); $path=null;
        try {
            return write($c,function() use($c,$t,$p,$cat,$title,$on,$as,$se,$bytes,$type,$dir,&$path) {
                $name=bin2hex(random_bytes(32));
                $id=insert('ph_attachments',['tenant_id'=>$t,'patient_id'=>$p,'assessment_id'=>$as,'session_id'=>$se,'category'=>$cat,'title'=>$title,'taken_on'=>$on,'mime'=>$type,'byte_size'=>strlen($bytes),'storage_name'=>$name,'ciphertext_hash'=>'','uploaded_by'=>$c['id']]);
                $cipher=encrypt($bytes,"$t:ph_attachment:$id"); $path=$dir.'/'.$name.'.vault';
                if (file_put_contents($path,$cipher,LOCK_EX)!==strlen($cipher)) throw new \RuntimeException('storage-write');
                query('UPDATE ph_attachments SET ciphertext_hash=? WHERE tenant_id=? AND id=?',[hash('sha256',$cipher),$t,$id]);
                trail($c,'attachment.uploaded','ph_attachment',$id,['category'=>$cat,'mime'=>$type]); return ['id'=>$id];
            });
        } catch (\Throwable $e) { if ($path && is_file($path)) unlink($path); throw $e; }
    }
    if (preg_match('#^attachments/(\d+)/file$#',$route,$m) && $method==='GET') {
        $x=owned($c,'ph_attachments',$m[1],'Anexo'); if ($x['deleted_at']) fail(404,'Anexo não encontrado.','not_found'); clinicalAccess($c,(int)$x['patient_id'],'attachments');
        $cipher=file_get_contents(fileStore().'/'.$x['storage_name'].'.vault'); if ($cipher===false || !hash_equals($x['ciphertext_hash'],hash('sha256',$cipher))) throw new \RuntimeException('file-integrity');
        $bytes=decrypt($cipher,"$t:ph_attachment:".$x['id']); write($c,fn()=>trail($c,'attachment.viewed','ph_attachment',(int)$x['id']));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        sendFile($bytes,$x['mime'],'anexo-'.$x['id'].($x['mime']==='application/pdf'?'.pdf':'.jpg'),$x['mime']==='image/jpeg');
    }
    if (preg_match('#^attachments/(\d+)/delete$#',$route,$m) && $method==='POST') {
        if (!isManager($c)) fail(403,'Somente gestores removem anexos.','forbidden'); $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $x=lockOwned($c,'ph_attachments',(int)$m[1],'Anexo'); if (!$x['deleted_at']) query('UPDATE ph_attachments SET deleted_at=?,deleted_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$x['id']]); trail($c,'attachment.removed','ph_attachment',(int)$x['id'],['reason'=>$reason]); return ['deleted'=>true]; });
    }
    // ---------- Documentos e relatórios de evolução ----------
    if ($route==='documents/templates' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT t.id,t.name,t.kind,t.requires_acceptance,t.active,t.current_version,v.body FROM ph_document_templates t JOIN ph_document_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.name',[$t]),
            'placeholders'=>['{{paciente.nome}}','{{paciente.cpf}}','{{paciente.nascimento}}','{{paciente.responsavel}}','{{profissional.nome}}','{{profissional.registro}}','{{ambiente.nome}}','{{data}}']];
    }
    if (($route==='documents/templates' || preg_match('#^documents/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,160); $kind=choice($d['kind']??'',['consent','guidance','declaration','referral']); $bodyText=text($d,'body',10,30000); $acc=flag($d,'requires_acceptance'); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$kind,$bodyText,$acc,$active) {
            if (empty($m[1])) { $id=insert('ph_document_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'requires_acceptance'=>$acc?1:0,'active'=>$active?1:0]); insert('ph_document_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'body'=>$bodyText,'created_by'=>$c['id']]); trail($c,'document.template_created','ph_document_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'ph_document_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if ((string)scalar('SELECT body FROM ph_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v])!==$bodyText) { $v++; insert('ph_document_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'body'=>$bodyText,'created_by'=>$c['id']]); }
            query('UPDATE ph_document_templates SET name=?,kind=?,requires_acceptance=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$kind,$acc?1:0,$active?1:0,$v,$t,$o['id']]);
            trail($c,'document.template_updated','ph_document_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    if ($route==='documents' && $method==='GET') {
        $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'documents');
        return ['items'=>rows('SELECT d.id,d.title,d.kind,d.status,d.requires_acceptance,d.accepted_at,d.reviewed_at,d.voided_at,d.created_at,v.version template_version,u.name author_name FROM ph_documents d LEFT JOIN ph_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id JOIN users u ON u.id=d.author_id WHERE d.tenant_id=? AND d.patient_id=? ORDER BY d.id DESC',[$t,$p])];
    }
    if (($route==='documents' || $route==='documents/report') && $method==='POST') {
        $d=body(); $p=owned($c,'ph_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'documents');
        $pro=row('SELECT u.name,m.professional_registration FROM users u JOIN ph_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$t,$c['id']]);
        if ($route==='documents/report') {
            if (!$c['is_professional']) fail(403,'Somente fisioterapeutas elaboram relatórios de evolução.','forbidden');
            $plan=idOrNull($d['plan_id']??null); $pl=$plan?owned($c,'ph_treatment_plans',$plan,'Plano'):null; if ($pl && (int)$pl['patient_id']!==(int)$p['id']) fail(422,'O plano é de outro paciente.');
            $bodyText=evolutionDraft($c,$p,$pl); $title='Relatório de evolução'.($pl?' — '.$pl['title']:''); $kind='report'; $status='draft'; $tv=null; $acc=0;
        } else {
            $tpl=owned($c,'ph_document_templates',$d['template_id']??0,'Modelo'); if (!$tpl['active']) fail(422,'Modelo inativo.');
            $ver=row('SELECT id,body FROM ph_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tpl['id'],$tpl['current_version']]);
            $bodyText=fillTemplate($c,$ver['body'],$p,$pro); $title=$tpl['name']; $kind=$tpl['kind']; $status='issued'; $tv=$ver['id']; $acc=(int)$tpl['requires_acceptance'];
        }
        return write($c,function() use($c,$t,$p,$tv,$title,$kind,$status,$acc,$bodyText) {
            $id=insert('ph_documents',['tenant_id'=>$t,'patient_id'=>$p['id'],'template_version_id'=>$tv,'title'=>$title,'kind'=>$kind,'status'=>$status,'encrypted_body'=>'pending','requires_acceptance'=>$acc,'author_id'=>$c['id']]);
            query('UPDATE ph_documents SET encrypted_body=? WHERE tenant_id=? AND id=?',[encrypt($bodyText,"$t:ph_document:$id:1"),$t,$id]);
            trail($c,'document.'.($kind==='report'?'report_drafted':'issued'),'ph_document',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^documents/(\d+)(/pdf)?$#',$route,$m) && $method==='GET') {
        $doc=owned($c,'ph_documents',$m[1],'Documento'); clinicalAccess($c,(int)$doc['patient_id'],'documents');
        $text=decrypt($doc['encrypted_body'],"$t:ph_document:".$doc['id'].':'.$doc['version']);
        $meta=row('SELECT pt.name patient_name,u.name author_name,mm.professional_registration reg,v.version template_version,r.name accepted_by_name FROM ph_documents d JOIN ph_patients pt ON pt.tenant_id=d.tenant_id AND pt.id=d.patient_id JOIN users u ON u.id=d.author_id LEFT JOIN ph_memberships mm ON mm.tenant_id=d.tenant_id AND mm.user_id=d.author_id LEFT JOIN ph_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id LEFT JOIN users r ON r.id=d.accepted_recorded_by WHERE d.tenant_id=? AND d.id=?',[$t,$doc['id']]);
        if (empty($m[2])) { write($c,fn()=>trail($c,'document.viewed','ph_document',(int)$doc['id'])); return ['id'=>(int)$doc['id'],'title'=>$doc['title'],'kind'=>$doc['kind'],'status'=>$doc['status'],'version'=>(int)$doc['version'],'body'=>$text,'requires_acceptance'=>(bool)$doc['requires_acceptance'],'accepted_at'=>$doc['accepted_at'],'acceptance_method'=>$doc['acceptance_method'],'acceptance_note'=>$doc['acceptance_note'],'reviewed_at'=>$doc['reviewed_at'],'voided_at'=>$doc['voided_at'],'created_at'=>$doc['created_at'],'can_edit'=>(int)$doc['author_id']===$c['id']]+$meta; }
        if ($doc['status']==='draft') fail(422,'O relatório ainda é um rascunho. O profissional precisa revisar e aprovar antes do PDF.','not_reviewed');
        write($c,fn()=>trail($c,'document.pdf_exported','ph_document',(int)$doc['id']));
        $html='<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($meta['patient_name']).' · Emitido em '.esc(utcToLocal($c,$doc['reviewed_at']??$doc['created_at'])->format('d/m/Y H:i')).' · versão '.(int)$doc['version'].($meta['template_version']?' · modelo v'.(int)$meta['template_version']:'').'</p>'.($doc['voided_at']?'<p><strong>DOCUMENTO ANULADO</strong></p>':'').'<div class="box">'.nl2br(esc($text)).'</div>';
        $html.='<p style="margin-top:20px">'.esc($meta['author_name']).($meta['reg']?' · '.esc($meta['reg']):'').'</p>';
        if ($doc['requires_acceptance']) $html.=$doc['accepted_at']?'<p>Aceite registrado em '.esc(utcToLocal($c,$doc['accepted_at'])->format('d/m/Y H:i')).' ('.esc($doc['acceptance_method']).') por '.esc($meta['accepted_by_name']).'.</p>':'<p>Assinatura do paciente ou responsável: ______________________________ Data: ___/___/______</p>';
        $html.='<p class="muted">Documento gerado pelo Vortexis Physio, sem assinatura digital certificada (ICP-Brasil).</p>';
        sendFile(pdfBytes($html),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    if (preg_match('#^documents/(\d+)(/review|/accept|/void)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $doc=lockOwned($c,'ph_documents',(int)$m[1],'Documento'); clinicalAccess($c,(int)$doc['patient_id'],'documents'); if ($doc['voided_at']) fail(422,'Documento anulado.');
            if ($action==='/void') { if (!isManager($c) && (int)$doc['author_id']!==$c['id']) fail(403,'Sem permissão.','forbidden'); query('UPDATE ph_documents SET voided_at=? WHERE tenant_id=? AND id=?',[now(),$t,$doc['id']]); trail($c,'document.voided','ph_document',(int)$doc['id'],['reason'=>text($d,'reason',5,300)]); return ['voided'=>true]; }
            if ($action==='/accept') {
                if (!$doc['requires_acceptance']) fail(422,'Este documento não exige aceite.'); if ($doc['accepted_at']) fail(409,'O aceite já foi registrado.');
                $how=choice($d['method']??'',['presencial','assinatura_fisica','outro']); query('UPDATE ph_documents SET accepted_at=?,acceptance_method=?,acceptance_note=?,accepted_recorded_by=? WHERE tenant_id=? AND id=?',[now(),$how,text($d,'note',0,500),$c['id'],$t,$doc['id']]);
                trail($c,'document.accepted','ph_document',(int)$doc['id'],['method'=>$how]); return ['accepted'=>true];
            }
            if ((int)$doc['author_id']!==$c['id']) fail(403,'Somente o autor edita e aprova o relatório.','forbidden');
            if ($doc['status']!=='draft') fail(422,'Documento já emitido. Anule e emita outro se precisar corrigir.');
            if ((int)$doc['version']!==integer($d['version']??0)) fail(409,'O relatório foi alterado. Recarregue.','version_conflict');
            if ($action==='/review') { if (!flag($d,'confirm')) fail(422,'Confirme que revisou o conteúdo do relatório.'); query("UPDATE ph_documents SET status='issued',reviewed_at=? WHERE tenant_id=? AND id=?",[now(),$t,$doc['id']]); trail($c,'document.report_reviewed','ph_document',(int)$doc['id']); return ['status'=>'issued']; }
            $v=(int)$doc['version']+1; query('UPDATE ph_documents SET encrypted_body=?,version=? WHERE tenant_id=? AND id=?',[encrypt(text($d,'body',10,30000),"$t:ph_document:".$doc['id'].":$v"),$v,$t,$doc['id']]);
            trail($c,'document.report_edited','ph_document',(int)$doc['id'],['version'=>$v]); return ['version'=>$v];
        });
    }
    fail(404,'Operação não encontrada.');
}
