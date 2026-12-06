<?php
declare(strict_types=1);
namespace VC;
function documentsRoute(string $route,string $method): mixed {
    $c=permit('patients');$tenant=$c['tenant_id'];
    if($route==='documents' && $method==='GET'){
        $patient=owned('patients',integer($_GET['patient_id']??0));[$where,$args]=scope();$where.=' AND patient_id=?';$args[]=$patient['id'];
        if($c['role']!=='therapist')$where.=" AND visibility='administrative'";
        return ['items'=>rows("SELECT id,title,visibility,mime,byte_size,created_at FROM documents WHERE $where ORDER BY id DESC LIMIT 1000",$args)];
    }
    if($route==='documents' && $method==='POST'){
        $patient=owned('patients',integer($_POST['patient_id']??0));$visibility=choice($_POST['visibility']??'',['administrative','clinical','restricted']);if($visibility!=='administrative')permit('clinical');
        $title=text($_POST,'title',2,160);$file=$_FILES['file']??null;
        if(!$file || $file['error']!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']) || $file['size']>10*1024*1024 || $file['size']<1)fail(422,'Selecione um PDF, PNG ou JPEG de até 10 MB.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);if(!in_array($mime,['application/pdf','image/png','image/jpeg'],true))fail(422,'Tipo de arquivo não permitido.');
        $plain=file_get_contents($file['tmp_name']); $storage=config()['storage'].'/documents';if(!is_dir($storage)&&!mkdir($storage,0700,true))throw new \RuntimeException('storage');$path=null;
        try{return tx($tenant,function()use($tenant,$c,$patient,$visibility,$title,$mime,$plain,$storage,&$path){
            $name=bin2hex(random_bytes(32));$id=insert('documents',['tenant_id'=>$tenant,'patient_id'=>$patient['id'],'professional_id'=>$patient['professional_id'],'author_id'=>$c['id'],'title'=>$title,'visibility'=>$visibility,'mime'=>$mime,'byte_size'=>strlen($plain),'storage_name'=>$name,'ciphertext_hash'=>'']);
            $cipher=encrypt($plain,"$tenant:document:$id");$path=$storage.'/'.$name.'.vault';if(file_put_contents($path,$cipher,LOCK_EX)!==strlen($cipher))throw new \RuntimeException('storage-write');
            query('UPDATE documents SET ciphertext_hash=? WHERE tenant_id=? AND id=?',[hash('sha256',$cipher),$tenant,$id]);audit('document.uploaded','document',$id,['visibility'=>$visibility]);return ['id'=>$id];
        });}catch(\Throwable $e){if($path && is_file($path))unlink($path);throw $e;}
    }
    if(preg_match('#^documents/(\d+)/download$#',$route,$m) && $method==='GET'){
        $document=owned('documents',integer($m[1]));if($document['visibility']!=='administrative')permit('clinical');recentAuth();$purpose=choice($_GET['purpose']??'',['continuidade','solicitacao_titular','obrigacao_profissional','administrativo']);
        $path=config()['storage'].'/documents/'.$document['storage_name'].'.vault';$cipher=file_get_contents($path);if($cipher===false||!hash_equals($document['ciphertext_hash'],hash('sha256',$cipher)))throw new \RuntimeException('file-integrity');
        $plain=decrypt($cipher,"$tenant:document:".$document['id']);tx($tenant,fn()=>audit('document.downloaded','document',(int)$document['id'],['purpose'=>$purpose]));
        $ext=['application/pdf'=>'pdf','image/png'=>'png','image/jpeg'=>'jpg'][$document['mime']];header('Content-Type: '.$document['mime']);header('Content-Disposition: attachment; filename="documento-'.$document['id'].'.'.$ext.'"');header('Content-Length: '.strlen($plain));echo $plain;exit;
    }
    fail(404,'Operação não encontrada.');
}
