<?php
declare(strict_types=1);
namespace VC;
// Caderno do paciente: anotações livres do terapeuta, sem vínculo com sessão. Conteúdo criptografado.
function notePurpose(int $tenant,int $id): string { return "$tenant:note:$id"; }
function noteContent(array $d): array {
    $date=dateValue($d['note_date']??null,true)??localToday(); if ($date>localToday()) fail(422,'A data da anotação não pode estar no futuro.');
    return [$date,['title'=>text($d,'title',0,160),'text'=>text($d,'text',1,20000)]];
}
function noteRow(array $note,int $tenant): array {
    $content=json_decode(decrypt($note['encrypted_payload'],notePurpose($tenant,(int)$note['id'])),true,32,JSON_THROW_ON_ERROR);
    return ['id'=>(int)$note['id'],'patient_id'=>(int)$note['patient_id'],'note_date'=>$note['note_date'],'title'=>$content['title']??'','text'=>$content['text']??'','author_name'=>$note['author_name']??null,'created_at'=>$note['created_at'],'updated_at'=>$note['updated_at']];
}
function ownedNote(int $id): array {
    $note=owned('patient_notes',$id,true); if ($note['deleted_at']!==null) fail(404,'Anotação não encontrada.','not_found'); return $note;
}
function notesRoute(string $route,string $method): mixed {
    $c=permit('clinical'); $tenant=$c['tenant_id'];
    if ($route==='notes' && $method==='GET') {
        $patient=owned('patients',integer($_GET['patient_id']??0),true); [$where,$args]=scope('n'); $args[]=$patient['id'];
        $items=array_map(fn($n)=>noteRow($n,$tenant),rows("SELECT n.*,u.name author_name FROM patient_notes n JOIN users u ON u.id=n.professional_id WHERE $where AND n.patient_id=? AND n.deleted_at IS NULL ORDER BY n.note_date DESC,n.id DESC LIMIT 1000",$args));
        $q=trim((string)($_GET['q']??''));
        if ($q!=='') { $needle=mb_strtolower($q); $items=array_values(array_filter($items,fn($n)=>str_contains(mb_strtolower($n['title'].' '.$n['text']),$needle))); }
        return ['items'=>$items];
    }
    if ($route==='notes' && $method==='POST') {
        $d=body(); $patient=owned('patients',integer($d['patient_id']??0),true); [$date,$content]=noteContent($d);
        return tx($tenant,function() use($tenant,$c,$patient,$date,$content){
            $id=insert('patient_notes',['tenant_id'=>$tenant,'patient_id'=>$patient['id'],'professional_id'=>$c['id'],'note_date'=>$date,'encrypted_payload'=>'']);
            query('UPDATE patient_notes SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),notePurpose($tenant,$id)),$tenant,$id]);
            audit('note.created','patient_note',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^notes/(\d+)(/delete)?$#',$route,$m)) {
        $id=integer($m[1]);
        if ($method==='GET' && empty($m[2])) { $note=ownedNote($id); $note['author_name']=row('SELECT name FROM users WHERE id=?',[$note['professional_id']])['name']??null; return ['note'=>noteRow($note,$tenant)]; }
        if ($method==='POST' && !empty($m[2])) { ownedNote($id); return tx($tenant,function() use($tenant,$id){ query('UPDATE patient_notes SET deleted_at=?,encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[now(),'',now(),$tenant,$id]); audit('note.deleted','patient_note',$id); return ['id'=>$id]; }); }
        if ($method==='POST') {
            ownedNote($id); [$date,$content]=noteContent(body());
            return tx($tenant,function() use($tenant,$id,$date,$content){ query('UPDATE patient_notes SET note_date=?,encrypted_payload=?,updated_at=? WHERE tenant_id=? AND id=?',[$date,encrypt(json($content),notePurpose($tenant,$id)),now(),$tenant,$id]); audit('note.updated','patient_note',$id); return ['id'=>$id]; });
        }
    }
    fail(404,'Operação não encontrada.');
}
