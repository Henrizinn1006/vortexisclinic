<?php
declare(strict_types=1);
// Anexos clínicos privados (radiografias, fotos intraorais, exames), documentos e termos, relatório de tratamento (rascunho revisado pelo dentista antes do PDF)
// e liberação de documentos para o portal do paciente.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Chart.php';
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
function fileStore(): string { $dir=config()['storage'].'/dt-files'; if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new \RuntimeException('storage'); return $dir; }
/** PDF: valida assinatura, tamanho e rejeita conteúdo ativo (JavaScript, ações automáticas, arquivos embutidos). */
function sanitizePdf(string $path,int $size): string {
    if ($size<100 || $size>15*1024*1024) fail(422,'Envie um PDF de até 15 MB.');
    $bytes=(string)file_get_contents($path);
    if (!str_starts_with($bytes,'%PDF-') || !str_contains(substr($bytes,-2048),'%%EOF')) fail(422,'Arquivo PDF inválido.');
    if (preg_match('#/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|RichMedia|XFA)\b#',$bytes)) fail(422,'O PDF contém conteúdo ativo ou arquivos embutidos e não pode ser aceito. Exporte novamente como PDF simples.');
    return $bytes;
}
function fillTemplate(array $c,string $body,array $patient,array $professional): string {
    return strtr($body,['{{paciente.nome}}'=>$patient['name'],'{{paciente.cpf}}'=>$patient['cpf']?:'não informado','{{paciente.nascimento}}'=>brDate($patient['birth_date']),'{{paciente.responsavel}}'=>$patient['guardian_name']?:'não se aplica',
        '{{profissional.nome}}'=>$professional['name'],'{{profissional.registro}}'=>$professional['professional_registration']?:'','{{ambiente.nome}}'=>$c['tenant']['tenant_name'],'{{data}}'=>utcToLocal($c,now())->format('d/m/Y')]);
}
/** Rascunho factual do relatório de tratamento: atendimentos do período e itens executados de cada plano. A avaliação clínica fica a cargo do dentista. */
function treatmentDraft(array $c,array $patient,string $from,string $to): string {
    $t=$c['tenant_id']; [$a,$b]=dayBounds($c,$from,$to);
    $lines=['RELATÓRIO DE TRATAMENTO ODONTOLÓGICO (RASCUNHO PARA REVISÃO)','','Paciente: '.$patient['name'],'Período: '.brDate($from).' a '.brDate($to),'Data: '.utcToLocal($c,now())->format('d/m/Y')];
    $n=(int)scalar("SELECT COUNT(*) FROM dt_appointments WHERE tenant_id=? AND patient_id=? AND status='completed' AND start_at>=? AND start_at<?",[$t,$patient['id'],$a,$b]);
    $lines[]="Atendimentos realizados no período: $n";
    foreach (rows("SELECT id,title,status FROM dt_treatment_plans WHERE tenant_id=? AND patient_id=? AND status<>'canceled' ORDER BY id",[$t,$patient['id']]) as $p) {
        array_push($lines,'','Plano: '.$p['title']);
        foreach (rows("SELECT i.tooth,i.surfaces,i.status,i.done_at,pr.name FROM dt_plan_items i JOIN dt_procedures pr ON pr.tenant_id=i.tenant_id AND pr.id=i.procedure_id WHERE i.tenant_id=? AND i.plan_id=? AND i.status<>'canceled' ORDER BY i.stage,i.sort_order",[$t,$p['id']]) as $i)
            $lines[]='- '.$i['name'].($i['tooth']?' · dente '.$i['tooth'].($i['surfaces']!==''?' ('.$i['surfaces'].')':''):'').' · '.($i['status']==='done'?'executado em '.utcToLocal($c,$i['done_at'])->format('d/m/Y'):($i['status']==='accepted'?'aceito, a executar':'planejado'));
    }
    array_push($lines,'','Observações do dentista (preencher):','','','Este relatório foi revisado e aprovado pelo dentista responsável antes do compartilhamento.');
    return implode("\n",$lines);
}
function documentsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Anexos clínicos ----------
    if ($route==='attachments' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'attachments');
        return ['items'=>rows('SELECT x.id,x.category,x.tooth,x.title,x.taken_on,x.mime,x.byte_size,x.created_at,u.name uploaded_by_name FROM dt_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.patient_id=? AND x.deleted_at IS NULL ORDER BY x.taken_on DESC,x.id DESC',[$t,$p])];
    }
    if ($route==='attachments' && $method==='POST') {
        $p=(int)owned($c,'dt_patients',$_POST['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'attachments');
        $cat=choice($_POST['category']??'',['radiograph','intraoral','exam','referral','other']); $tooth=($_POST['tooth']??'')!==''?toothValue($_POST['tooth'],'mixed'):null;
        if ($cat==='intraoral' && !scalar("SELECT granted FROM dt_consents WHERE tenant_id=? AND patient_id=? AND kind='image_use' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$p])) fail(422,'Registre a autorização do paciente para uso de imagem antes de enviar fotos intraorais.','consent_required'); $title=text($_POST,'title',2,160); $on=dateValue($_POST['taken_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.');
        $file=$_FILES['file']??null; if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) fail(422,'Selecione um arquivo válido.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime==='application/pdf') { $bytes=sanitizePdf($file['tmp_name'],(int)$file['size']); $type='application/pdf'; }
        elseif (in_array($mime,['image/jpeg','image/png','image/webp'],true)) { $bytes=sanitizeImage($file['tmp_name'],(int)$file['size'])['bytes']; $type='image/jpeg'; }
        else fail(422,'Tipo de arquivo não permitido. Use PDF, JPEG, PNG ou WEBP.');
        $dir=fileStore(); $path=null;
        try {
            return write($c,function() use($c,$t,$p,$cat,$tooth,$title,$on,$bytes,$type,$dir,&$path) {
                $name=bin2hex(random_bytes(32));
                $id=insert('dt_attachments',['tenant_id'=>$t,'patient_id'=>$p,'category'=>$cat,'tooth'=>$tooth,'title'=>$title,'taken_on'=>$on,'mime'=>$type,'byte_size'=>strlen($bytes),'storage_name'=>$name,'ciphertext_hash'=>'','uploaded_by'=>$c['id']]);
                $cipher=encrypt($bytes,"$t:dt_attachment:$id"); $path=$dir.'/'.$name.'.vault';
                if (file_put_contents($path,$cipher,LOCK_EX)!==strlen($cipher)) throw new \RuntimeException('storage-write');
                query('UPDATE dt_attachments SET ciphertext_hash=? WHERE tenant_id=? AND id=?',[hash('sha256',$cipher),$t,$id]);
                trail($c,'attachment.uploaded','dt_attachment',$id,['category'=>$cat,'mime'=>$type]); return ['id'=>$id];
            });
        } catch (\Throwable $e) { if ($path && is_file($path)) unlink($path); throw $e; }
    }
    if (preg_match('#^attachments/(\d+)/file$#',$route,$m) && $method==='GET') {
        $x=owned($c,'dt_attachments',$m[1],'Anexo'); if ($x['deleted_at']) fail(404,'Anexo não encontrado.','not_found'); clinicalAccess($c,(int)$x['patient_id'],'attachments');
        $cipher=file_get_contents(fileStore().'/'.$x['storage_name'].'.vault'); if ($cipher===false || !hash_equals($x['ciphertext_hash'],hash('sha256',$cipher))) throw new \RuntimeException('file-integrity');
        $bytes=decrypt($cipher,"$t:dt_attachment:".$x['id']); write($c,fn()=>trail($c,'attachment.viewed','dt_attachment',(int)$x['id']));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        sendFile($bytes,$x['mime'],'anexo-'.$x['id'].($x['mime']==='application/pdf'?'.pdf':'.jpg'),$x['mime']==='image/jpeg');
    }
    if (preg_match('#^attachments/(\d+)/delete$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $x=lockOwned($c,'dt_attachments',(int)$m[1],'Anexo'); clinicalAccess($c,(int)$x['patient_id'],'attachments'); if ((int)$x['uploaded_by']!==$c['id']) fail(403,'Somente quem enviou o anexo pode removê-lo.','forbidden'); if (!$x['deleted_at']) query('UPDATE dt_attachments SET deleted_at=?,deleted_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$x['id']]); trail($c,'attachment.removed','dt_attachment',(int)$x['id'],['reason'=>$reason]); return ['deleted'=>true]; });
    }
    // ---------- Documentos e relatórios de evolução ----------
    if ($route==='documents/templates' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT t.id,t.name,t.kind,t.requires_acceptance,t.active,t.current_version,v.body FROM dt_document_templates t JOIN dt_document_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.name',[$t]),
            'placeholders'=>['{{paciente.nome}}','{{paciente.cpf}}','{{paciente.nascimento}}','{{paciente.responsavel}}','{{profissional.nome}}','{{profissional.registro}}','{{ambiente.nome}}','{{data}}']];
    }
    if (($route==='documents/templates' || preg_match('#^documents/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,160); $kind=choice($d['kind']??'',['consent','guidance','declaration','referral']); $bodyText=text($d,'body',10,30000); $acc=flag($d,'requires_acceptance'); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$kind,$bodyText,$acc,$active) {
            if (empty($m[1])) { $id=insert('dt_document_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'requires_acceptance'=>$acc?1:0,'active'=>$active?1:0]); insert('dt_document_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'body'=>$bodyText,'created_by'=>$c['id']]); trail($c,'document.template_created','dt_document_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'dt_document_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if ((string)scalar('SELECT body FROM dt_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v])!==$bodyText) { $v++; insert('dt_document_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'body'=>$bodyText,'created_by'=>$c['id']]); }
            query('UPDATE dt_document_templates SET name=?,kind=?,requires_acceptance=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$kind,$acc?1:0,$active?1:0,$v,$t,$o['id']]);
            trail($c,'document.template_updated','dt_document_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    if ($route==='documents' && $method==='GET') {
        $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p,'documents');
        return ['items'=>rows('SELECT d.id,d.title,d.kind,d.status,d.requires_acceptance,d.accepted_at,d.reviewed_at,d.voided_at,d.portal_released_at,d.created_at,v.version template_version,u.name author_name FROM dt_documents d LEFT JOIN dt_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id JOIN users u ON u.id=d.author_id WHERE d.tenant_id=? AND d.patient_id=? ORDER BY d.id DESC',[$t,$p])];
    }
    if (($route==='documents' || $route==='documents/report') && $method==='POST') {
        $d=body(); $p=owned($c,'dt_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'documents');
        $pro=row('SELECT u.name,m.professional_registration FROM users u JOIN dt_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$t,$c['id']]);
        if ($route==='documents/report') {
            [$from,$to]=period($c,$d,1100);
            $bodyText=treatmentDraft($c,$p,$from,$to); $title='Relatório de tratamento · '.brDate($from).' a '.brDate($to); $kind='report'; $status='draft'; $tv=null; $acc=0;
        } else {
            $tpl=owned($c,'dt_document_templates',$d['template_id']??0,'Modelo'); if (!$tpl['active']) fail(422,'Modelo inativo.');
            $ver=row('SELECT id,body FROM dt_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tpl['id'],$tpl['current_version']]);
            $bodyText=fillTemplate($c,$ver['body'],$p,$pro); $title=$tpl['name']; $kind=$tpl['kind']; $status='issued'; $tv=$ver['id']; $acc=(int)$tpl['requires_acceptance'];
        }
        return write($c,function() use($c,$t,$p,$tv,$title,$kind,$status,$acc,$bodyText) {
            $id=insert('dt_documents',['tenant_id'=>$t,'patient_id'=>$p['id'],'template_version_id'=>$tv,'title'=>$title,'kind'=>$kind,'status'=>$status,'encrypted_body'=>'pending','requires_acceptance'=>$acc,'author_id'=>$c['id']]);
            query('UPDATE dt_documents SET encrypted_body=? WHERE tenant_id=? AND id=?',[encrypt($bodyText,"$t:dt_document:$id:1"),$t,$id]);
            trail($c,'document.'.($kind==='report'?'report_drafted':'issued'),'dt_document',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^documents/(\d+)(/pdf)?$#',$route,$m) && $method==='GET') {
        $doc=owned($c,'dt_documents',$m[1],'Documento'); clinicalAccess($c,(int)$doc['patient_id'],'documents');
        $text=decrypt($doc['encrypted_body'],"$t:dt_document:".$doc['id'].':'.$doc['version']);
        $meta=row('SELECT pt.name patient_name,u.name author_name,mm.professional_registration reg,v.version template_version,r.name accepted_by_name FROM dt_documents d JOIN dt_patients pt ON pt.tenant_id=d.tenant_id AND pt.id=d.patient_id JOIN users u ON u.id=d.author_id LEFT JOIN dt_memberships mm ON mm.tenant_id=d.tenant_id AND mm.user_id=d.author_id LEFT JOIN dt_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id LEFT JOIN users r ON r.id=d.accepted_recorded_by WHERE d.tenant_id=? AND d.id=?',[$t,$doc['id']]);
        if (empty($m[2])) { write($c,fn()=>trail($c,'document.viewed','dt_document',(int)$doc['id'])); return ['id'=>(int)$doc['id'],'title'=>$doc['title'],'kind'=>$doc['kind'],'status'=>$doc['status'],'version'=>(int)$doc['version'],'body'=>$text,'requires_acceptance'=>(bool)$doc['requires_acceptance'],'accepted_at'=>$doc['accepted_at'],'acceptance_method'=>$doc['acceptance_method'],'acceptance_note'=>$doc['acceptance_note'],'reviewed_at'=>$doc['reviewed_at'],'voided_at'=>$doc['voided_at'],'created_at'=>$doc['created_at'],'can_edit'=>(int)$doc['author_id']===$c['id']]+$meta; }
        if ($doc['status']==='draft') fail(422,'O relatório ainda é um rascunho. O profissional precisa revisar e aprovar antes do PDF.','not_reviewed');
        write($c,fn()=>trail($c,'document.pdf_exported','dt_document',(int)$doc['id']));
        $html='<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Paciente: '.esc($meta['patient_name']).' · Emitido em '.esc(utcToLocal($c,$doc['reviewed_at']??$doc['created_at'])->format('d/m/Y H:i')).' · versão '.(int)$doc['version'].($meta['template_version']?' · modelo v'.(int)$meta['template_version']:'').'</p>'.($doc['voided_at']?'<p><strong>DOCUMENTO ANULADO</strong></p>':'').'<div class="box">'.nl2br(esc($text)).'</div>';
        $html.='<p style="margin-top:20px">'.esc($meta['author_name']).($meta['reg']?' · '.esc($meta['reg']):'').'</p>';
        if ($doc['requires_acceptance']) $html.=$doc['accepted_at']?'<p>Aceite registrado em '.esc(utcToLocal($c,$doc['accepted_at'])->format('d/m/Y H:i')).' ('.esc($doc['acceptance_method']).') por '.esc($meta['accepted_by_name']).'.</p>':'<p>Assinatura do paciente ou responsável: ______________________________ Data: ___/___/______</p>';
        $html.='<p class="muted">Documento gerado pelo Vortexis Dental, sem assinatura digital certificada (ICP-Brasil).</p>';
        sendFile(pdfBytes($html),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    if (preg_match('#^documents/(\d+)(/review|/accept|/void|/release)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $doc=lockOwned($c,'dt_documents',(int)$m[1],'Documento'); clinicalAccess($c,(int)$doc['patient_id'],'documents'); if ($doc['voided_at']) fail(422,'Documento anulado.');
            if ($action==='/release') {
                // Liberação para o portal: somente documento emitido e revisado; registra quem liberou. Revogável.
                if ($doc['status']!=='issued') fail(422,'Somente documentos emitidos são liberados no portal.');
                $on=!array_key_exists('released',$d)||flag($d,'released'); query('UPDATE dt_documents SET portal_released_at=? WHERE tenant_id=? AND id=?',[$on?now():null,$t,$doc['id']]);
                trail($c,$on?'document.portal_released':'document.portal_unreleased','dt_document',(int)$doc['id']); return ['released'=>$on];
            }
            if ($action==='/void') { if (!isManager($c) && (int)$doc['author_id']!==$c['id']) fail(403,'Sem permissão.','forbidden'); query('UPDATE dt_documents SET voided_at=? WHERE tenant_id=? AND id=?',[now(),$t,$doc['id']]); trail($c,'document.voided','dt_document',(int)$doc['id'],['reason'=>text($d,'reason',5,300)]); return ['voided'=>true]; }
            if ($action==='/accept') {
                if (!$doc['requires_acceptance']) fail(422,'Este documento não exige aceite.'); if ($doc['accepted_at']) fail(409,'O aceite já foi registrado.');
                $how=choice($d['method']??'',['presencial','assinatura_fisica','outro']); query('UPDATE dt_documents SET accepted_at=?,acceptance_method=?,acceptance_note=?,accepted_recorded_by=? WHERE tenant_id=? AND id=?',[now(),$how,text($d,'note',0,500),$c['id'],$t,$doc['id']]);
                trail($c,'document.accepted','dt_document',(int)$doc['id'],['method'=>$how]); return ['accepted'=>true];
            }
            if ((int)$doc['author_id']!==$c['id']) fail(403,'Somente o autor edita e aprova o relatório.','forbidden');
            if ($doc['status']!=='draft') fail(422,'Documento já emitido. Anule e emita outro se precisar corrigir.');
            if ((int)$doc['version']!==integer($d['version']??0)) fail(409,'O relatório foi alterado. Recarregue.','version_conflict');
            if ($action==='/review') { if (!flag($d,'confirm')) fail(422,'Confirme que revisou o conteúdo do relatório.'); query("UPDATE dt_documents SET status='issued',reviewed_at=? WHERE tenant_id=? AND id=?",[now(),$t,$doc['id']]); trail($c,'document.report_reviewed','dt_document',(int)$doc['id']); return ['status'=>'issued']; }
            $v=(int)$doc['version']+1; query('UPDATE dt_documents SET encrypted_body=?,version=? WHERE tenant_id=? AND id=?',[encrypt(text($d,'body',10,30000),"$t:dt_document:".$doc['id'].":$v"),$v,$t,$doc['id']]);
            trail($c,'document.report_edited','dt_document',(int)$doc['id'],['version'=>$v]); return ['version'=>$v];
        });
    }
    fail(404,'Operação não encontrada.');
}
