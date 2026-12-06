<?php
declare(strict_types=1);
// Laudos, fotos e anexos privados (PDF ou imagem) e documentos veterinários: declaração de comparecimento, encaminhamento, relatório clínico,
// receita (impressa), termos de consentimento e orientações. Todo documento nasce RASCUNHO preenchido pelo veterinário; a emissão exige revisão, identificação profissional
// (CRMV/UF) e finalização explícita, gera versão e hash de integridade verificável. Não há assinatura digital certificada (ICP-Brasil):
// nenhuma imagem de assinatura ou carimbo é apresentada como assinatura. Receita eletrônica e medicamentos de controle especial: desabilitados.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Patients.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

// Atestados sanitários e de saúde para trânsito/viagem e receitas de controle especial são documentos regulados: não são emitidos por este sistema.
const DOC_KINDS=['attendance'=>'Declaração de comparecimento','referral'=>'Encaminhamento','report'=>'Relatório clínico','prescription'=>'Receita (impressa)','consent'=>'Termo de consentimento','guidance'=>'Orientações ao tutor'];
const ATTACHMENT_CATEGORIES=['exam'=>'Laudo de exame','report'=>'Relatório externo','image'=>'Foto clínica','photo'=>'Foto de identificação do animal','referral'=>'Encaminhamento recebido','document'=>'Documento','other'=>'Outro'];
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
function fileStore(): string { $dir=config()['storage'].'/vt-files'; if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new \RuntimeException('storage'); return $dir; }
/** PDF: valida assinatura, tamanho e rejeita conteúdo ativo (JavaScript, ações automáticas, arquivos embutidos). */
function sanitizePdf(string $path,int $size): string {
    if ($size<100 || $size>15*1024*1024) fail(422,'Envie um PDF de até 15 MB.');
    $bytes=(string)file_get_contents($path);
    if (!str_starts_with($bytes,'%PDF-') || !str_contains(substr($bytes,-2048),'%%EOF')) fail(422,'Arquivo PDF inválido.');
    if (preg_match('#/(JavaScript|JS|Launch|EmbeddedFile|OpenAction|AA|RichMedia|XFA)\b#',$bytes)) fail(422,'O PDF contém conteúdo ativo ou arquivos embutidos e não pode ser aceito. Exporte novamente como PDF simples.');
    return $bytes;
}
function professionalSnapshot(array $c,int $user): array {
    $p=row('SELECT u.name,m.crmv,m.crmv_uf,m.specialty FROM users u JOIN vt_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$c['tenant_id'],$user]);
    return ['name'=>$p['name'],'crmv'=>$p['crmv'],'crmv_uf'=>$p['crmv_uf'],'specialty'=>$p['specialty']];
}
function fillTemplate(array $c,string $body,array $patient,array $pro): string {
    $t=$c['tenant_id']; $tutor=row('SELECT g.name,g.cpf FROM vt_animal_tutors pg JOIN vt_tutors g ON g.tenant_id=pg.tenant_id AND g.id=pg.tutor_id WHERE pg.tenant_id=? AND pg.animal_id=? AND pg.is_primary=1 AND pg.revoked_at IS NULL ORDER BY pg.id DESC LIMIT 1',[$t,$patient['id']])?:['name'=>'','cpf'=>''];
    $sp=(string)scalar('SELECT name FROM vt_species WHERE tenant_id=? AND id=?',[$t,$patient['species_id']]); $w=scalar('SELECT weight_kg FROM vt_weights WHERE tenant_id=? AND animal_id=? AND error_at IS NULL ORDER BY measured_at DESC LIMIT 1',[$t,$patient['id']]);
    return strtr($body,['{{animal.nome}}'=>$patient['name'],'{{animal.especie}}'=>$sp,'{{animal.raca}}'=>$patient['breed']?:'SRD/não informada','{{animal.sexo}}'=>SEXES[$patient['sex']]??'',
        '{{animal.nascimento}}'=>$patient['birth_date']?brDate($patient['birth_date']).($patient['birth_estimated']?' (estimada)':''):'não informado','{{animal.microchip}}'=>$patient['microchip']?:'não informado',
        '{{animal.peso}}'=>$w?str_replace('.',',',rtrim(rtrim((string)$w,'0'),'.')).' kg':'não registrado','{{tutor.nome}}'=>$tutor['name'],'{{tutor.cpf}}'=>$tutor['cpf']?:'não informado',
        '{{veterinario.nome}}'=>$pro['name'],'{{veterinario.crmv}}'=>$pro['crmv']?'CRMV '.$pro['crmv'].'/'.$pro['crmv_uf']:'','{{ambiente.nome}}'=>$c['tenant']['tenant_name'],'{{data}}'=>utcToLocal($c,now())->format('d/m/Y')]);
}
function docPurpose(int $t,int $id,int $v): string { return "$t:vt_document:$id:$v"; }
function docHash(array $c,array $doc,string $body,array $pro,string $at): string { return hash('sha256',json(['tenant'=>$c['tenant_id'],'document'=>(int)$doc['id'],'version'=>(int)$doc['version'],'kind'=>$doc['kind'],'patient'=>(int)$doc['animal_id'],'body'=>$body,'professional'=>$pro,'finalized_at'=>$at])); }

function documentsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Laudos e anexos ----------
    if ($route==='attachments' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'attachments');
        return ['items'=>rows('SELECT x.id,x.category,x.title,x.purpose,x.origin,x.encounter_id,x.exam_order_id,x.taken_on,x.mime,x.byte_size,x.created_at,u.name uploaded_by_name FROM vt_attachments x JOIN users u ON u.id=x.uploaded_by WHERE x.tenant_id=? AND x.animal_id=? AND x.deleted_at IS NULL ORDER BY x.taken_on DESC,x.id DESC',[$t,$p]),'categories'=>ATTACHMENT_CATEGORIES];
    }
    if ($route==='attachments' && $method==='POST') {
        $p=(int)owned($c,'vt_animals',$_POST['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'attachments');
        $cat=choice($_POST['category']??'',array_keys(ATTACHMENT_CATEGORIES));
        $enc=idOrNull($_POST['encounter_id']??null); if ($enc && (int)owned($c,'vt_encounters',$enc,'Atendimento')['animal_id']!==$p) fail(422,'O atendimento é de outro animal.');
        $ord=idOrNull($_POST['exam_order_id']??null); if ($ord && (int)owned($c,'vt_exam_orders',$ord,'Pedido')['animal_id']!==$p) fail(422,'O pedido é de outro animal.');
        // Fotos clínicas e de identificação do animal não dependem de autorização de uso de imagem (que vale para divulgação). Imagens com pessoas não devem ser enviadas.
        $profile=$cat==='photo' && flag($_POST,'set_profile');
        $title=text($_POST,'title',2,160); $purpose=text($_POST,'purpose',3,300); $origin=text($_POST,'origin',0,160);
        $on=dateValue($_POST['taken_on']??today($c)); if ($on>today($c)) fail(422,'A data não pode estar no futuro.');
        $file=$_FILES['file']??null; if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) fail(422,'Selecione um arquivo válido.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime==='application/pdf') { $bytes=sanitizePdf($file['tmp_name'],(int)$file['size']); $type='application/pdf'; }
        elseif (in_array($mime,['image/jpeg','image/png','image/webp'],true)) { $bytes=sanitizeImage($file['tmp_name'],(int)$file['size'])['bytes']; $type='image/jpeg'; }   // reprocessada: remove metadados e conteúdo oculto
        else fail(422,'Tipo de arquivo não permitido. Use PDF ou imagem (JPEG, PNG, WEBP).');
        $dir=fileStore(); $path=null;
        try {
            return write($c,function() use($c,$t,$p,$cat,$title,$on,$bytes,$type,$dir,$enc,$ord,$purpose,$origin,$profile,&$path) {
                $name=bin2hex(random_bytes(32));
                $id=insert('vt_attachments',['tenant_id'=>$t,'animal_id'=>$p,'encounter_id'=>$enc,'exam_order_id'=>$ord,'purpose'=>$purpose,'origin'=>$origin,'category'=>$cat,'title'=>$title,'taken_on'=>$on,'mime'=>$type,'byte_size'=>strlen($bytes),'storage_name'=>$name,'ciphertext_hash'=>'','uploaded_by'=>$c['id']]);
                $cipher=encrypt($bytes,"$t:vt_attachment:$id"); $path=$dir.'/'.$name.'.vault';
                if (file_put_contents($path,$cipher,LOCK_EX)!==strlen($cipher)) throw new \RuntimeException('storage-write');
                query('UPDATE vt_attachments SET ciphertext_hash=? WHERE tenant_id=? AND id=?',[hash('sha256',$cipher),$t,$id]);
                if ($profile && $type==='image/jpeg') query('UPDATE vt_animals SET photo_attachment_id=? WHERE tenant_id=? AND id=?',[$id,$t,$p]);
                trail($c,'attachment.uploaded','vt_attachment',$id,['category'=>$cat,'mime'=>$type]); return ['id'=>$id];
            });
        } catch (\Throwable $e) { if ($path && is_file($path)) unlink($path); throw $e; }
    }
    if (preg_match('#^attachments/(\d+)/file$#',$route,$m) && $method==='GET') {
        $x=owned($c,'vt_attachments',$m[1],'Anexo'); if ($x['deleted_at']) fail(404,'Anexo não encontrado.','not_found'); clinicalAccess($c,(int)$x['animal_id'],'attachments');
        $cipher=file_get_contents(fileStore().'/'.$x['storage_name'].'.vault'); if ($cipher===false || !hash_equals($x['ciphertext_hash'],hash('sha256',$cipher))) throw new \RuntimeException('file-integrity');
        $bytes=decrypt($cipher,"$t:vt_attachment:".$x['id']); write($c,fn()=>trail($c,'attachment.viewed','vt_attachment',(int)$x['id']));
        header("Content-Security-Policy: default-src 'none'; sandbox");
        sendFile($bytes,$x['mime'],'anexo-'.$x['id'].'.'.($x['mime']==='application/pdf'?'pdf':'jpg'),$x['mime']!=='application/pdf');
    }
    if (preg_match('#^attachments/(\d+)/delete$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $x=lockOwned($c,'vt_attachments',(int)$m[1],'Anexo'); clinicalAccess($c,(int)$x['animal_id'],'attachments'); if ((int)$x['uploaded_by']!==$c['id']) fail(403,'Somente quem enviou o anexo pode removê-lo.','forbidden');
            if (!$x['deleted_at']) query('UPDATE vt_attachments SET deleted_at=?,deleted_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$x['id']]); trail($c,'attachment.removed','vt_attachment',(int)$x['id'],['reason'=>$reason]); return ['removed'=>true]; });
    }
    // ---------- Modelos ----------
    if ($route==='documents/templates' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT t.id,t.name,t.kind,t.requires_acceptance,t.active,t.current_version,v.body FROM vt_document_templates t JOIN vt_document_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.kind,t.name',[$t]),'kinds'=>DOC_KINDS,
            'placeholders'=>['{{animal.nome}}','{{animal.especie}}','{{animal.raca}}','{{animal.sexo}}','{{animal.nascimento}}','{{animal.microchip}}','{{animal.peso}}','{{tutor.nome}}','{{tutor.cpf}}','{{veterinario.nome}}','{{veterinario.crmv}}','{{ambiente.nome}}','{{data}}']];
    }
    if (($route==='documents/templates' || preg_match('#^documents/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,160); $kind=choice($d['kind']??'',array_keys(DOC_KINDS)); $bodyText=text($d,'body',10,30000); $acc=flag($d,'requires_acceptance'); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$kind,$bodyText,$acc,$active) {
            if (empty($m[1])) { $id=insert('vt_document_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'requires_acceptance'=>$acc?1:0,'active'=>$active?1:0]); insert('vt_document_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'body'=>$bodyText,'created_by'=>$c['id']]); trail($c,'document.template_created','vt_document_template',$id); return ['id'=>$id,'version'=>1]; }
            $o=lockOwned($c,'vt_document_templates',(int)$m[1],'Modelo'); $v=(int)$o['current_version'];
            if ((string)scalar('SELECT body FROM vt_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$o['id'],$v])!==$bodyText) { $v++; insert('vt_document_template_versions',['tenant_id'=>$t,'template_id'=>$o['id'],'version'=>$v,'body'=>$bodyText,'created_by'=>$c['id']]); }
            query('UPDATE vt_document_templates SET name=?,kind=?,requires_acceptance=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$kind,$acc?1:0,$active?1:0,$v,$t,$o['id']]);
            trail($c,'document.template_updated','vt_document_template',(int)$o['id'],['version'=>$v]); return ['id'=>(int)$o['id'],'version'=>$v];
        });
    }
    // ---------- Documentos ----------
    if ($route==='documents' && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'documents');
        return ['items'=>rows('SELECT d.id,d.title,d.kind,d.status,d.portal_released_at,d.requires_acceptance,d.accepted_at,d.finalized_at,d.content_hash,d.voided_at,d.void_reason,d.version,d.created_at,v.version template_version,u.name author_name FROM vt_documents d LEFT JOIN vt_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id JOIN users u ON u.id=d.author_id WHERE d.tenant_id=? AND d.animal_id=? ORDER BY d.id DESC',[$t,$p]),'kinds'=>DOC_KINDS];
    }
    // Rascunho: a partir de um modelo (preenchido com dados do cadastro e do veterinário) ou em branco por tipo. Nunca nasce emitido.
    if ($route==='documents' && $method==='POST') {
        $d=body(); $p=owned($c,'vt_animals',$d['animal_id']??0,'Animal'); clinicalAccess($c,(int)$p['id'],'documents'); $pro=professionalSnapshot($c,$c['id']);
        if (idOrNull($d['template_id']??null)) { $tpl=owned($c,'vt_document_templates',$d['template_id'],'Modelo'); if (!$tpl['active']) fail(422,'Modelo inativo.');
            $ver=row('SELECT id,body FROM vt_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tpl['id'],$tpl['current_version']]);
            $bodyText=fillTemplate($c,$ver['body'],$p,$pro); $title=$tpl['name']; $kind=$tpl['kind']; $tv=(int)$ver['id']; $acc=(int)$tpl['requires_acceptance']; }
        else { $kind=choice($d['kind']??'',array_keys(DOC_KINDS)); $title=text($d,'title',2,160); $bodyText=text($d,'body',0,30000); $tv=null; $acc=flag($d,'requires_acceptance')?1:0; }
        return write($c,function() use($c,$t,$p,$tv,$title,$kind,$acc,$bodyText) {
            $id=insert('vt_documents',['tenant_id'=>$t,'animal_id'=>$p['id'],'template_version_id'=>$tv,'title'=>$title,'kind'=>$kind,'status'=>'draft','encrypted_body'=>'pending','requires_acceptance'=>$acc,'author_id'=>$c['id']]);
            query('UPDATE vt_documents SET encrypted_body=? WHERE tenant_id=? AND id=?',[encrypt($bodyText,docPurpose($t,$id,1)),$t,$id]);
            trail($c,'document.drafted','vt_document',$id,['kind'=>$kind]); return ['id'=>$id];
        });
    }
    // Verificação de integridade: confere o código impresso no PDF com o registro (sem expor o conteúdo).
    if ($route==='documents/verify' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $code=strtolower(trim((string)($_GET['code']??'')));
        if (!preg_match('/^[a-f0-9]{16,64}$/',$code)) fail(422,'Informe o código de verificação impresso no documento.');
        $doc=row("SELECT d.id,d.kind,d.title,d.status,d.finalized_at,d.voided_at,d.content_hash,d.version,d.professional_json FROM vt_documents d WHERE d.tenant_id=? AND d.content_hash LIKE ? AND d.status='issued' LIMIT 2",[$t,$code.'%']);
        write($c,fn()=>trail($c,'document.verified','vt_document',$doc?(int)$doc['id']:null,['found'=>(bool)$doc]));
        if (!$doc) return ['valid'=>false,'message'=>'Nenhum documento emitido por este ambiente corresponde ao código.'];
        return ['valid'=>!$doc['voided_at'],'voided'=>(bool)$doc['voided_at'],'id'=>(int)$doc['id'],'kind'=>DOC_KINDS[$doc['kind']],'title'=>$doc['title'],'version'=>(int)$doc['version'],'finalized_at'=>$doc['finalized_at'],'professional'=>json_decode($doc['professional_json'],true),'content_hash'=>$doc['content_hash']];
    }
    if (preg_match('#^documents/(\d+)(/pdf)?$#',$route,$m) && $method==='GET') {
        $doc=owned($c,'vt_documents',$m[1],'Documento'); clinicalAccess($c,(int)$doc['animal_id'],'documents');
        $text=decrypt($doc['encrypted_body'],docPurpose($t,(int)$doc['id'],(int)$doc['version'])); $pro=$doc['professional_json']?json_decode($doc['professional_json'],true):professionalSnapshot($c,(int)$doc['author_id']);
        $meta=row('SELECT pt.name animal_name,pt.birth_date,pt.microchip,sp.name species,(SELECT g.name FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=d.tenant_id AND l.animal_id=d.animal_id AND l.is_primary=1 AND l.revoked_at IS NULL ORDER BY l.id DESC LIMIT 1) tutor_name,u.name author_name,r.name accepted_by_name FROM vt_documents d JOIN vt_animals pt ON pt.tenant_id=d.tenant_id AND pt.id=d.animal_id JOIN vt_species sp ON sp.tenant_id=pt.tenant_id AND sp.id=pt.species_id JOIN users u ON u.id=d.author_id LEFT JOIN users r ON r.id=d.accepted_recorded_by WHERE d.tenant_id=? AND d.id=?',[$t,$doc['id']]);
        if (empty($m[2])) { write($c,fn()=>trail($c,'document.viewed','vt_document',(int)$doc['id']));
            return ['id'=>(int)$doc['id'],'animal_id'=>(int)$doc['animal_id'],'title'=>$doc['title'],'kind'=>$doc['kind'],'kind_label'=>DOC_KINDS[$doc['kind']],'status'=>$doc['status'],'portal_released_at'=>$doc['portal_released_at'],'version'=>(int)$doc['version'],'body'=>$text,'requires_acceptance'=>(bool)$doc['requires_acceptance'],
                'accepted_at'=>$doc['accepted_at'],'finalized_at'=>$doc['finalized_at'],'content_hash'=>$doc['content_hash'],'professional'=>$pro,'author_name'=>$meta['author_name'],'voided_at'=>$doc['voided_at'],'void_reason'=>$doc['void_reason'],
                'can_edit'=>$doc['status']==='draft' && (int)$doc['author_id']===$c['id'],'prescription_notice'=>$doc['kind']==='prescription'?'Receita impressa para assinatura manuscrita. Não é receita eletrônica nem receita de controle especial (medicamentos controlados não são suportados).':null]; }
        if ($doc['status']!=='issued') fail(422,'O documento ainda é um rascunho. O veterinário precisa revisar e finalizar antes do PDF.','not_reviewed');
        write($c,fn()=>trail($c,'document.pdf_exported','vt_document',(int)$doc['id']));
        $html='<h1>'.esc(DOC_KINDS[$doc['kind']]).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Animal: '.esc($meta['animal_name']).' ('.esc($meta['species']).')'.($meta['microchip']?' · Microchip '.esc($meta['microchip']):'').($meta['birth_date']?' · Nasc. '.esc(brDate($meta['birth_date'])):'').($meta['tutor_name']?' · Tutor: '.esc($meta['tutor_name']):'').' · Emitido em '.esc(utcToLocal($c,$doc['finalized_at'])->format('d/m/Y H:i')).' · versão '.(int)$doc['version'].'</p>'.($doc['voided_at']?'<p><strong>DOCUMENTO ANULADO</strong> — '.esc($doc['void_reason']).'</p>':'');
        $html.='<div style="white-space:pre-wrap;font-size:11px;line-height:1.7">'.esc($text).'</div>';
        $html.='<p style="margin-top:36px">______________________________________<br>'.esc($pro['name']).($pro['crmv']?' · CRMV '.esc($pro['crmv'].'/'.$pro['crmv_uf']):'').'</p>';
        if ($doc['requires_acceptance']) $html.=$doc['accepted_at']?'<p>Aceite registrado em '.esc(utcToLocal($c,$doc['accepted_at'])->format('d/m/Y H:i')).' por '.esc($meta['accepted_by_name']).'.</p>':'<p>Assinatura do animal ou responsável: ______________________________ Data: ___/___/______</p>';
        if ($doc['kind']==='prescription') $html.='<p class="muted">Receita impressa: depende da assinatura manuscrita do veterinário. Não é receita eletrônica. Medicamentos sujeitos a controle especial não são emitidos por este sistema.</p>';
        $html.='<p class="muted">Código de verificação: '.esc(substr((string)$doc['content_hash'],0,32)).' · Documento gerado pelo Vortexis Vet, sem assinatura digital certificada (ICP-Brasil). A linha acima destina-se à assinatura manuscrita. O sistema não garante validade jurídica: requisitos legais devem ser conferidos pelo responsável técnico.</p>';
        sendFile(pdfBytes($html),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    if (preg_match('#^documents/(\d+)(/finalize|/accept|/void|/release)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $doc=lockOwned($c,'vt_documents',(int)$m[1],'Documento'); clinicalAccess($c,(int)$doc['animal_id'],'documents'); if ($doc['voided_at']) fail(422,'Documento anulado.');
            if ($action==='/release') {
                // Liberação no portal é explícita, documento a documento. Rascunhos nunca são liberados.
                if ($doc['status']!=='issued') fail(422,'Somente documentos finalizados podem ser liberados no portal.');
                $on=!array_key_exists('released',$d)||flag($d,'released'); query('UPDATE vt_documents SET portal_released_at=? WHERE tenant_id=? AND id=?',[$on?now():null,$t,$doc['id']]);
                trail($c,'document.'.($on?'released':'unreleased'),'vt_document',(int)$doc['id']); return ['released'=>$on];
            }
            if ($action==='/void') { if ((int)$doc['author_id']!==$c['id']) fail(403,'Somente o veterinário autor anula o documento.','forbidden'); $reason=text($d,'reason',5,300);
                query('UPDATE vt_documents SET voided_at=?,void_reason=?,portal_released_at=NULL WHERE tenant_id=? AND id=?',[now(),$reason,$t,$doc['id']]); trail($c,'document.voided','vt_document',(int)$doc['id'],['reason'=>$reason]); return ['voided'=>true]; }
            if ($action==='/accept') {
                if (!$doc['requires_acceptance']) fail(422,'Este documento não exige aceite.'); if ($doc['status']!=='issued') fail(422,'Finalize o documento antes do aceite.'); if ($doc['accepted_at']) fail(409,'O aceite já foi registrado.');
                $how=choice($d['method']??'',['presencial','assinatura_fisica','outro']); query('UPDATE vt_documents SET accepted_at=?,acceptance_method=?,acceptance_note=?,accepted_recorded_by=? WHERE tenant_id=? AND id=?',[now(),$how,text($d,'note',0,500),$c['id'],$t,$doc['id']]);
                trail($c,'document.accepted','vt_document',(int)$doc['id'],['method'=>$how]); return ['accepted'=>true];
            }
            if ((int)$doc['author_id']!==$c['id']) fail(403,'Somente o veterinário autor edita e finaliza o documento.','forbidden');
            if ($doc['status']!=='draft') fail(422,'Documento já emitido. Anule e emita outro se precisar corrigir.');
            if ((int)$doc['version']!==integer($d['version']??0)) fail(409,'O documento foi alterado. Recarregue.','version_conflict');
            if ($action==='/finalize') {
                if (!flag($d,'confirm')) fail(422,'Confirme que revisou o conteúdo do documento.');
                $pro=professionalSnapshot($c,$c['id']); if ($pro['crmv']==='' || $pro['crmv_uf']==='') fail(422,'Cadastre seu CRMV e UF na equipe antes de emitir documentos.','professional_id_required');
                if ($doc['kind']==='prescription' && !flag($d,'no_controlled')) fail(422,'Confirme que a receita não contém medicamentos sujeitos a controle especial: este sistema não emite esse tipo de receita.','controlled_not_supported');
                $body=decrypt($doc['encrypted_body'],docPurpose($t,(int)$doc['id'],(int)$doc['version'])); if (mb_strlen(trim($body))<10) fail(422,'O documento está vazio.');
                $at=now(); $hash=docHash($c,$doc,$body,$pro,$at);
                query("UPDATE vt_documents SET status='issued',reviewed_at=?,finalized_at=?,content_hash=?,professional_json=? WHERE tenant_id=? AND id=?",[$at,$at,$hash,json($pro),$t,$doc['id']]);
                trail($c,'document.finalized','vt_document',(int)$doc['id'],['kind'=>$doc['kind'],'hash'=>$hash]); return ['status'=>'issued','content_hash'=>$hash];
            }
            $v=(int)$doc['version']+1; query('UPDATE vt_documents SET encrypted_body=?,version=?,title=? WHERE tenant_id=? AND id=?',[encrypt(text($d,'body',10,30000),docPurpose($t,(int)$doc['id'],$v)),$v,array_key_exists('title',$d)?text($d,'title',2,160):$doc['title'],$t,$doc['id']]);
            trail($c,'document.edited','vt_document',(int)$doc['id'],['version'=>$v]); return ['version'=>$v];
        });
    }
    fail(404,'Operação não encontrada.');
}
