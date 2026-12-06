<?php
declare(strict_types=1);
// Registros de atendimento (cifrados, com retificações), fotos privadas, consentimentos e documentos.
namespace VC\AE;

require_once __DIR__.'/Domain.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ENCOUNTER_FIELDS=['evaluation'=>6000,'parameters'=>4000,'notes'=>6000,'evolution'=>6000,'complications'=>4000,'guidance'=>4000];
function encounterContent(array $d): array { $src=$d['content']??[]; if (!is_array($src)) fail(422,'Conteúdo inválido.'); $out=[]; foreach (ENCOUNTER_FIELDS as $k=>$max) $out[$k]=text($src,$k,0,$max); return $out; }
function encounterPurpose(int $t,int $id,int $v): string { return "$t:ae_encounter:$id:$v"; }
function productsInput(array $c,mixed $items): array {
    if ($items===null) return []; if (!is_array($items) || count($items)>40) fail(422,'Produtos utilizados inválidos.'); $out=[];
    foreach ($items as $p) {
        if (!is_array($p)) fail(422,'Produto inválido.'); $item=owned($c,'ae_inventory_items',$p['item_id']??0,'Produto');
        $lot=idOrNull($p['lot_id']??null); if ($lot) { $l=owned($c,'ae_inventory_lots',$lot,'Lote'); if ((int)$l['item_id']!==(int)$item['id']) fail(422,'O lote não pertence ao produto.'); }
        $q=qty((string)($p['quantity']??''),'quantidade utilizada'); if ($q<0) fail(422,'Quantidade inválida.');
        $out[]=['item_id'=>(int)$item['id'],'lot_id'=>$lot,'quantity'=>decQty($q)];
    }
    return $out;
}
function encounterOwned(array $c,mixed $id,bool $write=false): array {
    $e=owned($c,'ae_encounters',$id,'Atendimento'); clinicalAccess($c,(int)$e['client_id'],$write?'clinical.write':'clinical.read');
    if (!isManager($c) && (int)$e['professional_id']!==$c['id']) fail(403,'Somente o profissional responsável acessa este registro.','forbidden');
    return $e;
}
function storeProducts(array $c,int $encounter,array $products): void {
    query('DELETE FROM ae_encounter_products WHERE tenant_id=? AND encounter_id=? AND stock_movement_id IS NULL',[$c['tenant_id'],$encounter]);
    foreach ($products as $p) insert('ae_encounter_products',$p+['tenant_id'=>$c['tenant_id'],'encounter_id'=>$encounter]);
}
/** Baixa de estoque idempotente: cada produto do atendimento gera no máximo um movimento. */
function consumeEncounterProducts(array $c,array $e): int {
    $count=0;
    foreach (rows('SELECT * FROM ae_encounter_products WHERE tenant_id=? AND encounter_id=? AND stock_movement_id IS NULL FOR UPDATE',[$c['tenant_id'],$e['id']]) as $p) {
        $mov=stockMove($c,(int)$p['item_id'],$p['lot_id']?(int)$p['lot_id']:null,'consumption',-dbQty($p['quantity']),'Atendimento #'.$e['id'],(int)$e['id']);
        query('UPDATE ae_encounter_products SET stock_movement_id=? WHERE tenant_id=? AND id=?',[$mov,$c['tenant_id'],$p['id']]); $count++;
    }
    return $count;
}
function photoStore(): string { $dir=config()['storage'].'/ae-photos'; if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new \RuntimeException('storage'); return $dir; }
/** Reprocessa a imagem com GD: remove EXIF/GPS e qualquer conteúdo além dos pixels. */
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
function consentActive(array $c,int $client,string $kind): bool {
    return (bool)scalar('SELECT granted FROM ae_consents WHERE tenant_id=? AND client_id=? AND kind=? AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',[$c['tenant_id'],$client,$kind]);
}
function fillTemplate(array $c,string $body,array $client,?array $procedure,array $professional): string {
    $map=['{{cliente.nome}}'=>$client['name'],'{{cliente.cpf}}'=>$client['cpf']?:'não informado','{{cliente.nascimento}}'=>brDate($client['birth_date']),'{{cliente.responsavel}}'=>$client['guardian_name']?:'não se aplica',
        '{{procedimento.nome}}'=>$procedure['name']??'','{{procedimento.orientacoes_pre}}'=>$procedure['pre_guidance']??'','{{procedimento.orientacoes_pos}}'=>$procedure['post_guidance']??'',
        '{{profissional.nome}}'=>$professional['name'],'{{profissional.registro}}'=>$professional['professional_registration']?:'','{{ambiente.nome}}'=>$c['tenant']['tenant_name'],'{{data}}'=>utcToLocal($c,now())->format('d/m/Y')];
    return strtr($body,$map);
}
function recordsRoute(string $route,string $method): mixed {
    $m=[];
    $c=ctx(); $t=$c['tenant_id'];
    // ---------- Atendimentos ----------
    if ($route==='encounters' && $method==='GET') {
        $client=(int)owned($c,'ae_clients',$_GET['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client);
        $where='e.tenant_id=? AND e.client_id=?'; $args=[$t,$client]; if (!isManager($c)) { $where.=' AND e.professional_id=?'; $args[]=$c['id']; }
        return ['items'=>rows("SELECT e.id,e.status,e.version,e.return_date,e.created_at,e.finalized_at,e.appointment_id,p.name procedure_name,u.name professional_name,a.start_at FROM ae_encounters e LEFT JOIN ae_procedures p ON p.tenant_id=e.tenant_id AND p.id=e.procedure_id JOIN users u ON u.id=e.professional_id LEFT JOIN ae_appointments a ON a.tenant_id=e.tenant_id AND a.id=e.appointment_id WHERE $where ORDER BY e.id DESC",$args)];
    }
    if ($route==='encounters' && $method==='POST') {
        $d=body(); $client=owned($c,'ae_clients',$d['client_id']??0,'Cliente'); clinicalAccess($c,(int)$client['id'],'clinical.write');
        if (!$c['is_professional']) fail(403,'Somente profissionais registram atendimentos.','forbidden');
        $appointment=idOrNull($d['appointment_id']??null); $procedure=idOrNull($d['procedure_id']??null);
        if ($appointment) { $a=owned($c,'ae_appointments',$appointment,'Agendamento'); if ((int)$a['client_id']!==(int)$client['id']) fail(422,'O agendamento é de outro cliente.'); if (in_array($a['status'],['canceled','no_show','rescheduled'],true)) fail(422,'Agendamento cancelado ou não realizado.'); if (!isManager($c) && (int)$a['professional_id']!==$c['id']) fail(403,'O agendamento pertence a outro profissional.','forbidden'); $procedure=$procedure??($a['procedure_id']?(int)$a['procedure_id']:null); }
        if ($procedure) owned($c,'ae_procedures',$procedure,'Procedimento');
        $content=encounterContent($d); $return=dateValue($d['return_date']??null,true); $products=productsInput($c,$d['products']??[]); $final=flag($d,'finalize');
        return write($c,function() use($c,$t,$client,$appointment,$procedure,$content,$return,$products,$final) {
            if ($appointment && scalar('SELECT id FROM ae_encounters WHERE tenant_id=? AND appointment_id=?',[$t,$appointment])) fail(409,'Este agendamento já possui registro de atendimento.');
            $id=insert('ae_encounters',['tenant_id'=>$t,'client_id'=>$client['id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment,'procedure_id'=>$procedure,'encrypted_payload'=>'pending','return_date'=>$return,'created_by'=>$c['id']]);
            query('UPDATE ae_encounters SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),encounterPurpose($t,$id,1)),$t,$id]);
            storeProducts($c,$id,$products); trail($c,'encounter.created','ae_encounter',$id);
            $result=['id'=>$id];
            if ($final) $result+=finalizeEncounter($c,row('SELECT * FROM ae_encounters WHERE tenant_id=? AND id=? FOR UPDATE',[$t,$id]));
            return $result;
        });
    }
    if (preg_match('#^encounters/(\d+)$#',$route,$m) && $method==='GET') {
        $e=encounterOwned($c,$m[1]);
        $content=json_decode(decrypt($e['encrypted_payload'],encounterPurpose($t,(int)$e['id'],(int)$e['version'])),true);
        $revisions=rows('SELECT r.version,r.status,r.reason,r.created_at,u.name actor_name FROM ae_encounter_revisions r JOIN users u ON u.id=r.actor_id WHERE r.tenant_id=? AND r.encounter_id=? ORDER BY r.version',[$t,$e['id']]);
        $products=rows('SELECT ep.item_id,ep.lot_id,ep.quantity,ep.stock_movement_id,i.name,i.unit,l.lot_code,l.expires_on FROM ae_encounter_products ep JOIN ae_inventory_items i ON i.tenant_id=ep.tenant_id AND i.id=ep.item_id LEFT JOIN ae_inventory_lots l ON l.tenant_id=ep.tenant_id AND l.id=ep.lot_id WHERE ep.tenant_id=? AND ep.encounter_id=?',[$t,$e['id']]);
        write($c,fn()=>trail($c,'encounter.viewed','ae_encounter',(int)$e['id']));
        $meta=row('SELECT p.name procedure_name,u.name professional_name,cl.name client_name FROM ae_encounters e LEFT JOIN ae_procedures p ON p.tenant_id=e.tenant_id AND p.id=e.procedure_id JOIN users u ON u.id=e.professional_id JOIN ae_clients cl ON cl.tenant_id=e.tenant_id AND cl.id=e.client_id WHERE e.tenant_id=? AND e.id=?',[$t,$e['id']]);
        return ['id'=>(int)$e['id'],'client_id'=>(int)$e['client_id'],'appointment_id'=>$e['appointment_id'],'procedure_id'=>$e['procedure_id'],'status'=>$e['status'],'version'=>(int)$e['version'],'return_date'=>$e['return_date'],'created_at'=>$e['created_at'],'finalized_at'=>$e['finalized_at'],'content'=>$content,'revisions'=>$revisions,'products'=>$products,'can_edit'=>(int)$e['professional_id']===$c['id'] && can($c,'clinical.write')]+$meta;
    }
    if (preg_match('#^encounters/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') {
        $e=encounterOwned($c,$m[1]); $r=row('SELECT * FROM ae_encounter_revisions WHERE tenant_id=? AND encounter_id=? AND version=?',[$t,$e['id'],integer($m[2])]); if (!$r) fail(404,'Versão não encontrada.','not_found');
        return ['version'=>(int)$r['version'],'reason'=>$r['reason'],'created_at'=>$r['created_at'],'content'=>json_decode(decrypt($r['encrypted_payload'],encounterPurpose($t,(int)$e['id'],(int)$r['version'])),true)];
    }
    if (preg_match('#^encounters/(\d+)(/finalize|/revise)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $e=encounterOwned($c,$m[1],true); $e=lockOwned($c,'ae_encounters',(int)$e['id'],'Atendimento');
            if ((int)$e['professional_id']!==$c['id']) fail(403,'Somente o profissional responsável altera o registro.','forbidden');
            if ((int)$e['version']!==integer($d['version']??0)) fail(409,'O registro foi alterado. Recarregue antes de salvar.','version_conflict');
            if ($action==='/finalize') { if ($e['status']==='final') return ['status'=>'final','already'=>true]; return finalizeEncounter($c,$e); }
            $content=encounterContent($d); $return=array_key_exists('return_date',$d)?dateValue($d['return_date'],true):$e['return_date'];
            if ($action==='/revise') {
                if ($e['status']!=='final') fail(422,'Rascunhos são editados diretamente. Retificações valem para registros finalizados.');
                $reason=text($d,'reason',5,500); $v=(int)$e['version']+1; $cipher=encrypt(json($content),encounterPurpose($t,(int)$e['id'],$v));
                insert('ae_encounter_revisions',['tenant_id'=>$t,'encounter_id'=>$e['id'],'version'=>$v,'status'=>'final','encrypted_payload'=>encrypt(json($content),encounterPurpose($t,(int)$e['id'],$v)),'reason'=>$reason,'actor_id'=>$c['id']]);
                query('UPDATE ae_encounters SET encrypted_payload=?,version=?,return_date=?,updated_at=? WHERE tenant_id=? AND id=?',[$cipher,$v,$return,now(),$t,$e['id']]);
                trail($c,'encounter.revised','ae_encounter',(int)$e['id'],['version'=>$v]); return ['version'=>$v];
            }
            if ($e['status']==='final') fail(422,'Registro finalizado: use a retificação, que mantém o histórico.');
            $products=productsInput($c,$d['products']??[]);
            query('UPDATE ae_encounters SET encrypted_payload=?,return_date=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($content),encounterPurpose($t,(int)$e['id'],(int)$e['version'])),$return,now(),$t,$e['id']]);
            storeProducts($c,(int)$e['id'],$products); trail($c,'encounter.draft_saved','ae_encounter',(int)$e['id']); return ['saved'=>true];
        });
    }
    // ---------- Fotos ----------
    if ($route==='photos' && $method==='GET') {
        if (!can($c,'photos')) fail(403,'Sem permissão para fotos.','forbidden');
        $client=(int)owned($c,'ae_clients',$_GET['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client,'photos');
        return ['items'=>rows('SELECT ph.id,ph.phase,ph.taken_on,ph.region,ph.caption,ph.width,ph.height,ph.encounter_id,ph.procedure_id,ph.created_at,p.name procedure_name,u.name uploaded_by_name FROM ae_photos ph LEFT JOIN ae_procedures p ON p.tenant_id=ph.tenant_id AND p.id=ph.procedure_id JOIN users u ON u.id=ph.uploaded_by WHERE ph.tenant_id=? AND ph.client_id=? AND ph.deleted_at IS NULL ORDER BY ph.taken_on DESC,ph.id DESC',[$t,$client]),
            'consent'=>['clinical'=>consentActive($c,$client,'photo_clinical'),'marketing'=>consentActive($c,$client,'photo_marketing')]];
    }
    if ($route==='photos' && $method==='POST') {
        if (!can($c,'photos')) fail(403,'Sem permissão para fotos.','forbidden');
        $client=(int)owned($c,'ae_clients',$_POST['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client,'photos');
        if (!consentActive($c,$client,'photo_clinical')) fail(422,'Registre a autorização de uso clínico de imagem antes de enviar fotos.','consent_required');
        $phase=choice($_POST['phase']??'',['before','after','progress']); $taken=dateValue($_POST['taken_on']??''); if ($taken>today($c)) fail(422,'A data da foto não pode estar no futuro.');
        $region=text($_POST,'region',0,120); $caption=text($_POST,'caption',0,300);
        $procedure=idOrNull($_POST['procedure_id']??null); if ($procedure) owned($c,'ae_procedures',$procedure,'Procedimento');
        $encounter=idOrNull($_POST['encounter_id']??null); if ($encounter) { $e=owned($c,'ae_encounters',$encounter,'Atendimento'); if ((int)$e['client_id']!==$client) fail(422,'Atendimento de outro cliente.'); }
        $file=$_FILES['file']??null; if (!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) fail(422,'Selecione uma imagem válida.');
        $img=sanitizeImage($file['tmp_name'],(int)$file['size']); $dir=photoStore(); $path=null;
        try {
            return write($c,function() use($c,$t,$client,$phase,$taken,$region,$caption,$procedure,$encounter,$img,$dir,&$path) {
                $name=bin2hex(random_bytes(32));
                $id=insert('ae_photos',['tenant_id'=>$t,'client_id'=>$client,'encounter_id'=>$encounter,'procedure_id'=>$procedure,'phase'=>$phase,'taken_on'=>$taken,'region'=>$region,'caption'=>$caption,'mime'=>'image/jpeg','byte_size'=>strlen($img['bytes']),'width'=>$img['width'],'height'=>$img['height'],'storage_name'=>$name,'ciphertext_hash'=>'','uploaded_by'=>$c['id']]);
                $cipher=encrypt($img['bytes'],"$t:ae_photo:$id"); $path=$dir.'/'.$name.'.vault';
                if (file_put_contents($path,$cipher,LOCK_EX)!==strlen($cipher)) throw new \RuntimeException('storage-write');
                query('UPDATE ae_photos SET ciphertext_hash=? WHERE tenant_id=? AND id=?',[hash('sha256',$cipher),$t,$id]);
                trail($c,'photo.uploaded','ae_photo',$id,['phase'=>$phase]); return ['id'=>$id];
            });
        } catch (\Throwable $error) { if ($path && is_file($path)) unlink($path); throw $error; }
    }
    if (preg_match('#^photos/(\d+)/file$#',$route,$m) && $method==='GET') {
        if (!can($c,'photos')) fail(403,'Sem permissão para fotos.','forbidden');
        $p=owned($c,'ae_photos',$m[1],'Foto'); if ($p['deleted_at']) fail(404,'Foto não encontrada.','not_found'); clinicalAccess($c,(int)$p['client_id'],'photos');
        $cipher=file_get_contents(photoStore().'/'.$p['storage_name'].'.vault'); if ($cipher===false || !hash_equals($p['ciphertext_hash'],hash('sha256',$cipher))) throw new \RuntimeException('file-integrity');
        $bytes=decrypt($cipher,"$t:ae_photo:".$p['id']); write($c,fn()=>trail($c,'photo.viewed','ae_photo',(int)$p['id']));
        header('X-Content-Type-Options: nosniff'); header("Content-Security-Policy: default-src 'none'");
        sendFile($bytes,'image/jpeg','foto-'.$p['id'].'.jpg',true);
    }
    if (preg_match('#^photos/(\d+)/delete$#',$route,$m) && $method==='POST') {
        if (!isManager($c)) fail(403,'Somente gestores removem fotos.','forbidden'); $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $p=lockOwned($c,'ae_photos',(int)$m[1],'Foto'); if ($p['deleted_at']) return ['deleted'=>true]; query('UPDATE ae_photos SET deleted_at=?,deleted_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$p['id']]); trail($c,'photo.removed','ae_photo',(int)$p['id'],['reason'=>$reason]); return ['deleted'=>true]; });
    }
    // ---------- Consentimentos ----------
    if ($route==='consents' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'clients.read')) fail(403,'Sem permissão.','forbidden'); $client=(int)owned($c,'ae_clients',$_GET['client_id']??0,'Cliente')['id'];
        return ['items'=>rows('SELECT k.id,k.kind,k.granted,k.notes,k.document_id,k.granted_at,k.revoked_at,u.name recorded_by_name FROM ae_consents k JOIN users u ON u.id=k.recorded_by WHERE k.tenant_id=? AND k.client_id=? ORDER BY k.id DESC',[$t,$client])];
    }
    if ($route==='consents' && $method==='POST') {
        $d=body(); $kind=choice($d['kind']??'',['photo_clinical','photo_marketing','procedure','whatsapp','data_processing']);
        if (in_array($kind,['whatsapp','data_processing'],true) ? !(can($c,'clients.write')||can($c,'documents')) : !can($c,'documents')) fail(403,'Sem permissão para registrar este consentimento.','forbidden');
        $client=(int)owned($c,'ae_clients',$d['client_id']??0,'Cliente')['id']; $doc=idOrNull($d['document_id']??null); if ($doc) { $x=owned($c,'ae_documents',$doc,'Documento'); if ((int)$x['client_id']!==$client) fail(422,'Documento de outro cliente.'); }
        $granted=flag($d,'granted'); $notes=text($d,'notes',0,500);
        return write($c,function() use($c,$t,$client,$kind,$granted,$notes,$doc) {
            query('UPDATE ae_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND client_id=? AND kind=? AND revoked_at IS NULL',[now(),$c['id'],$t,$client,$kind]);
            $id=insert('ae_consents',['tenant_id'=>$t,'client_id'=>$client,'kind'=>$kind,'granted'=>$granted?1:0,'notes'=>$notes,'document_id'=>$doc,'recorded_by'=>$c['id'],'granted_at'=>now()]);
            trail($c,'consent.recorded','ae_consent',$id,['kind'=>$kind,'granted'=>$granted]); return ['id'=>$id];
        });
    }
    if (preg_match('#^consents/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'ae_consents',(int)$m[1],'Consentimento'); if (in_array($k['kind'],['whatsapp','data_processing'],true)?!(can($c,'clients.write')||can($c,'documents')):!can($c,'documents')) fail(403,'Sem permissão.','forbidden');
            if (!$k['revoked_at']) query('UPDATE ae_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$k['id']]); trail($c,'consent.revoked','ae_consent',(int)$k['id'],['kind'=>$k['kind']]); return ['revoked'=>true]; });
    }
    // ---------- Documentos ----------
    if ($route==='documents/templates' && $method==='GET') {
        if (!can($c,'documents') && !can($c,'settings.manage')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows('SELECT t.id,t.name,t.kind,t.requires_acceptance,t.active,t.current_version,v.body FROM ae_document_templates t JOIN ae_document_template_versions v ON v.tenant_id=t.tenant_id AND v.template_id=t.id AND v.version=t.current_version WHERE t.tenant_id=? ORDER BY t.active DESC,t.name',[$t]),
            'placeholders'=>['{{cliente.nome}}','{{cliente.cpf}}','{{cliente.nascimento}}','{{cliente.responsavel}}','{{procedimento.nome}}','{{procedimento.orientacoes_pre}}','{{procedimento.orientacoes_pos}}','{{profissional.nome}}','{{profissional.registro}}','{{ambiente.nome}}','{{data}}']];
    }
    if (($route==='documents/templates' || preg_match('#^documents/templates/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('settings.manage'); $d=body(); $name=text($d,'name',2,160); $kind=choice($d['kind']??'',['consent','guidance','form']); $bodyText=text($d,'body',10,30000); $acc=flag($d,'requires_acceptance'); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$name,$kind,$bodyText,$acc,$active) {
            if (empty($m[1])) { $id=insert('ae_document_templates',['tenant_id'=>$t,'name'=>$name,'kind'=>$kind,'requires_acceptance'=>$acc?1:0,'active'=>$active?1:0]); insert('ae_document_template_versions',['tenant_id'=>$t,'template_id'=>$id,'version'=>1,'body'=>$bodyText,'created_by'=>$c['id']]); trail($c,'document.template_created','ae_document_template',$id); return ['id'=>$id,'version'=>1]; }
            $old=lockOwned($c,'ae_document_templates',(int)$m[1],'Modelo'); $v=(int)$old['current_version'];
            if ((string)scalar('SELECT body FROM ae_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$old['id'],$v])!==$bodyText) { $v++; insert('ae_document_template_versions',['tenant_id'=>$t,'template_id'=>$old['id'],'version'=>$v,'body'=>$bodyText,'created_by'=>$c['id']]); }
            query('UPDATE ae_document_templates SET name=?,kind=?,requires_acceptance=?,active=?,current_version=? WHERE tenant_id=? AND id=?',[$name,$kind,$acc?1:0,$active?1:0,$v,$t,$old['id']]);
            trail($c,'document.template_updated','ae_document_template',(int)$old['id'],['version'=>$v]); return ['id'=>(int)$old['id'],'version'=>$v];
        });
    }
    if ($route==='documents' && $method==='GET') {
        $client=(int)owned($c,'ae_clients',$_GET['client_id']??0,'Cliente')['id']; clinicalAccess($c,$client,'documents');
        return ['items'=>rows('SELECT d.id,d.title,d.kind,d.requires_acceptance,d.accepted_at,d.acceptance_method,d.voided_at,d.created_at,v.version template_version,u.name author_name FROM ae_documents d LEFT JOIN ae_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id JOIN users u ON u.id=d.author_id WHERE d.tenant_id=? AND d.client_id=? ORDER BY d.id DESC',[$t,$client])];
    }
    if ($route==='documents' && $method==='POST') {
        $d=body(); $client=owned($c,'ae_clients',$d['client_id']??0,'Cliente'); clinicalAccess($c,(int)$client['id'],'documents');
        $tpl=owned($c,'ae_document_templates',$d['template_id']??0,'Modelo'); if (!$tpl['active']) fail(422,'Modelo inativo.');
        $version=row('SELECT id,version,body FROM ae_document_template_versions WHERE tenant_id=? AND template_id=? AND version=?',[$t,$tpl['id'],$tpl['current_version']]);
        $procedure=idOrNull($d['procedure_id']??null); $procRow=$procedure?owned($c,'ae_procedures',$procedure,'Procedimento'):null;
        $encounter=idOrNull($d['encounter_id']??null); if ($encounter) { $e=owned($c,'ae_encounters',$encounter,'Atendimento'); if ((int)$e['client_id']!==(int)$client['id']) fail(422,'Atendimento de outro cliente.'); if (!$procRow && $e['procedure_id']) $procRow=owned($c,'ae_procedures',$e['procedure_id'],'Procedimento'); }
        $pro=row('SELECT u.name,m.professional_registration FROM users u JOIN ae_memberships m ON m.user_id=u.id AND m.tenant_id=? WHERE u.id=?',[$t,$c['id']]);
        $filled=fillTemplate($c,$version['body'],$client,$procRow,$pro);
        return write($c,function() use($c,$t,$client,$tpl,$version,$encounter,$filled) {
            $id=insert('ae_documents',['tenant_id'=>$t,'client_id'=>$client['id'],'template_version_id'=>$version['id'],'encounter_id'=>$encounter,'title'=>$tpl['name'],'kind'=>$tpl['kind'],'encrypted_body'=>'pending','requires_acceptance'=>$tpl['requires_acceptance'],'author_id'=>$c['id']]);
            query('UPDATE ae_documents SET encrypted_body=? WHERE tenant_id=? AND id=?',[encrypt($filled,"$t:ae_document:$id"),$t,$id]);
            trail($c,'document.issued','ae_document',$id,['template_version'=>(int)$version['version']]); return ['id'=>$id];
        });
    }
    if (preg_match('#^documents/(\d+)(/pdf)?$#',$route,$m) && $method==='GET') {
        $doc=owned($c,'ae_documents',$m[1],'Documento'); clinicalAccess($c,(int)$doc['client_id'],'documents');
        $text=decrypt($doc['encrypted_body'],"$t:ae_document:".$doc['id']);
        $meta=row('SELECT cl.name client_name,u.name author_name,v.version,r.name accepted_by_name FROM ae_documents d JOIN ae_clients cl ON cl.tenant_id=d.tenant_id AND cl.id=d.client_id JOIN users u ON u.id=d.author_id LEFT JOIN ae_document_template_versions v ON v.tenant_id=d.tenant_id AND v.id=d.template_version_id LEFT JOIN users r ON r.id=d.accepted_recorded_by WHERE d.tenant_id=? AND d.id=?',[$t,$doc['id']]);
        write($c,fn()=>trail($c,empty($m[2])?'document.viewed':'document.pdf_exported','ae_document',(int)$doc['id']));
        if (empty($m[2])) return ['id'=>(int)$doc['id'],'title'=>$doc['title'],'kind'=>$doc['kind'],'body'=>$text,'requires_acceptance'=>(bool)$doc['requires_acceptance'],'accepted_at'=>$doc['accepted_at'],'acceptance_method'=>$doc['acceptance_method'],'acceptance_note'=>$doc['acceptance_note'],'voided_at'=>$doc['voided_at'],'created_at'=>$doc['created_at']]+$meta;
        $created=utcToLocal($c,$doc['created_at'])->format('d/m/Y H:i');
        $html='<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($c['tenant']['tenant_name']).' · Cliente: '.esc($meta['client_name']).' · Emitido em '.esc($created).' por '.esc($meta['author_name']).' · Modelo versão '.esc($meta['version']??'—').'</p>'.($doc['voided_at']?'<p><strong>DOCUMENTO ANULADO</strong></p>':'').'<div class="box">'.nl2br(esc($text)).'</div>';
        if ($doc['requires_acceptance']) $html.=$doc['accepted_at']?'<h2>Registro de aceite</h2><p>Aceite registrado em '.esc(utcToLocal($c,$doc['accepted_at'])->format('d/m/Y H:i')).' ('.esc(['presencial'=>'presencial','assinatura_fisica'=>'assinatura física','outro'=>'outro meio'][$doc['acceptance_method']]??$doc['acceptance_method']).') por '.esc($meta['accepted_by_name']).'. '.esc($doc['acceptance_note']).'</p>':'<h2>Aceite</h2><p>Assinatura do cliente ou responsável: ______________________________________ Data: ____/____/______</p>';
        $html.='<p class="muted" style="margin-top:24px">Documento gerado pelo Vortexis Aesthetics. Este PDF não possui assinatura digital certificada (ICP-Brasil). A validade jurídica depende do modelo revisado pela clínica e da forma de aceite adotada.</p>';
        sendFile(pdfBytes($html),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    if (preg_match('#^documents/(\d+)/(accept|void)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $doc=lockOwned($c,'ae_documents',(int)$m[1],'Documento'); clinicalAccess($c,(int)$doc['client_id'],'documents');
            if ($doc['voided_at']) fail(422,'Documento anulado.');
            if ($m[2]==='void') { if (!isManager($c) && (int)$doc['author_id']!==$c['id']) fail(403,'Sem permissão.','forbidden'); $reason=text($d,'reason',5,300); query('UPDATE ae_documents SET voided_at=? WHERE tenant_id=? AND id=?',[now(),$t,$doc['id']]); trail($c,'document.voided','ae_document',(int)$doc['id'],['reason'=>$reason]); return ['voided'=>true]; }
            if (!$doc['requires_acceptance']) fail(422,'Este documento não exige aceite.'); if ($doc['accepted_at']) fail(409,'O aceite já foi registrado.');
            $method=choice($d['method']??'',['presencial','assinatura_fisica','outro']); $note=text($d,'note',0,500);
            query('UPDATE ae_documents SET accepted_at=?,acceptance_method=?,acceptance_note=?,accepted_recorded_by=? WHERE tenant_id=? AND id=?',[now(),$method,$note,$c['id'],$t,$doc['id']]);
            trail($c,'document.accepted','ae_document',(int)$doc['id'],['method'=>$method]); return ['accepted'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
function finalizeEncounter(array $c,array $e): array {
    $t=$c['tenant_id']; $consumed=consumeEncounterProducts($c,$e);
    insert('ae_encounter_revisions',['tenant_id'=>$t,'encounter_id'=>$e['id'],'version'=>$e['version'],'status'=>'final','encrypted_payload'=>encrypt(decrypt($e['encrypted_payload'],encounterPurpose($t,(int)$e['id'],(int)$e['version'])),encounterPurpose($t,(int)$e['id'],(int)$e['version'])),'reason'=>'Finalização','actor_id'=>$c['id']]);
    query("UPDATE ae_encounters SET status='final',finalized_at=?,finalized_by=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),$c['id'],now(),$t,$e['id']]);
    trail($c,'encounter.finalized','ae_encounter',(int)$e['id'],['stock_movements'=>$consumed]);
    return ['status'=>'final','stock_movements'=>$consumed];
}
