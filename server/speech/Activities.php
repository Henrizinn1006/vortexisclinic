<?php
declare(strict_types=1);
// Biblioteca privada de atividades e atividades domiciliares atribuídas pelo fonoaudiólogo, com frequência, prazo e adesão relatada.
// Nada é prescrito automaticamente: o sistema só registra o que o profissional define.
namespace VC\SP;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ASSIGNMENT_STATUS=['active'=>'Em andamento','completed'=>'Concluída','canceled'=>'Cancelada'];
const ADHERENCE=['full'=>'Fez','partial'=>'Fez em parte','none'=>'Não fez'];
function assignmentPurpose(int $t,int $id,int $v): string { return "$t:sp_assignment:$id:$v"; }
function adherencePurpose(int $t,int $id): string { return "$t:sp_adherence:$id"; }
function activityInput(array $d): array {
    $tags=implode(',',array_slice(array_filter(array_map(fn($x)=>mb_substr(trim((string)$x),0,40),is_array($d['tags']??null)?$d['tags']:explode(',',(string)($d['tags']??'')))),0,12));
    return ['title'=>text($d,'title',2,160),'purpose'=>text($d,'purpose',0,500),'domain'=>($d['domain']??'')===''?'':choice($d['domain'],array_keys(DOMAINS)),'materials'=>text($d,'materials',0,3000),'instructions'=>text($d,'instructions',5,12000),'age_range'=>text($d,'age_range',0,40),'tags'=>$tags];
}
function assignmentRows(array $c,int $patient,bool $portal=false): array {
    $t=$c['tenant_id'];
    $rows=rows('SELECT s.*,a.title,a.purpose,a.materials,a.instructions,u.name professional_name FROM sp_assignments s JOIN sp_activities a ON a.tenant_id=s.tenant_id AND a.id=s.activity_id JOIN users u ON u.id=s.professional_id WHERE s.tenant_id=? AND s.patient_id=?'.($portal?" AND s.portal_visible=1 AND s.status='active'":'').' ORDER BY s.status,s.starts_on DESC',[$t,$patient]);
    return array_map(function($s) use($c,$t,$portal) {
        $x=json_decode(decrypt($s['encrypted_payload'],assignmentPurpose($t,(int)$s['id'],(int)$s['version'])),true);
        $adh=array_map(fn($a)=>['entry_on'=>$a['entry_on'],'done'=>$a['done'],'source'=>$a['source'],'note'=>$a['encrypted_note']?decrypt($a['encrypted_note'],adherencePurpose($t,(int)$a['id'])):''],rows('SELECT * FROM sp_assignment_adherence WHERE tenant_id=? AND assignment_id=? ORDER BY entry_on DESC LIMIT 60',[$t,$s['id']]));
        $out=['id'=>(int)$s['id'],'activity_id'=>(int)$s['activity_id'],'title'=>$s['title'],'purpose'=>$s['purpose'],'materials'=>$s['materials'],'instructions'=>$s['instructions'],'frequency'=>$s['frequency'],'starts_on'=>$s['starts_on'],'due_on'=>$s['due_on'],'status'=>$s['status'],'portal_visible'=>(bool)$s['portal_visible'],'guidance'=>$x['guidance']??'','adherence'=>$adh,'professional_name'=>$s['professional_name']];
        if (!$portal) $out+=['goal_id'=>$s['goal_id'],'version'=>(int)$s['version']];
        if ($portal) $out['files']=rows('SELECT id,title,mime FROM sp_attachments WHERE tenant_id=? AND activity_id=? AND patient_id IS NULL AND deleted_at IS NULL',[$t,$s['activity_id']]);
        return $out;
    },$rows);
}
function activitiesRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='activities' && $method==='GET') {
        if (!can($c,'activities.manage') && !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden');
        $q=text($_GET,'q',0,100); $where='a.tenant_id=?'; $args=[$t]; if ($q!=='') { $where.=' AND (a.title LIKE ? OR a.tags LIKE ? OR a.purpose LIKE ?)'; array_push($args,"%$q%","%$q%","%$q%"); }
        if (($_GET['active']??'')==='1') $where.=' AND a.active=1';
        $items=rows("SELECT a.*,u.name author_name FROM sp_activities a JOIN users u ON u.id=a.created_by WHERE $where ORDER BY a.active DESC,a.title LIMIT 500",$args);
        foreach ($items as &$i) $i['files']=rows('SELECT id,title,mime,byte_size FROM sp_attachments WHERE tenant_id=? AND activity_id=? AND patient_id IS NULL AND deleted_at IS NULL',[$t,$i['id']]);
        return ['items'=>$items,'domains'=>DOMAINS];
    }
    if (($route==='activities' || preg_match('#^activities/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('activities.manage'); $d=body(); $v=activityInput($d); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$v,$d,$active) {
            if (empty($m[1])) { $id=insert('sp_activities',$v+['tenant_id'=>$t,'created_by'=>$c['id'],'active'=>1]); trail($c,'activity.created','sp_activity',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'sp_activities',(int)$m[1],'Atividade'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'A atividade foi alterada. Recarregue.','version_conflict');
            query('UPDATE sp_activities SET title=?,purpose=?,domain=?,materials=?,instructions=?,age_range=?,tags=?,active=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[...array_values($v),$active?1:0,now(),$t,$o['id']]);
            trail($c,'activity.updated','sp_activity',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Atividades domiciliares do paciente ----------
    if ($route==='assignments' && $method==='GET') { $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p); return ['items'=>assignmentRows($c,$p),'status_labels'=>ASSIGNMENT_STATUS,'adherence_labels'=>ADHERENCE]; }
    if ($route==='assignments' && $method==='POST') {
        $d=body(); $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $act=owned($c,'sp_activities',$d['activity_id']??0,'Atividade'); if (!$act['active']) fail(422,'Atividade inativa.');
        $goal=idOrNull($d['goal_id']??null); if ($goal) { $g=owned($c,'sp_goals',$goal,'Objetivo'); if ((int)scalar('SELECT patient_id FROM sp_care_plans WHERE tenant_id=? AND id=?',[$t,$g['plan_id']])!==(int)$p['id']) fail(422,'Objetivo de outro paciente.'); }
        $start=dateValue($d['starts_on']??today($c)); $due=dateValue($d['due_on']??null,true); if ($due && $due<$start) fail(422,'O prazo termina antes do início.');
        $freq=text($d,'frequency',2,160); $guid=text($d,'guidance',0,3000); $portal=flag($d,'portal_visible');
        return write($c,function() use($c,$t,$p,$act,$goal,$start,$due,$freq,$guid,$portal) {
            $id=insert('sp_assignments',['tenant_id'=>$t,'patient_id'=>$p['id'],'activity_id'=>$act['id'],'goal_id'=>$goal,'professional_id'=>$c['id'],'frequency'=>$freq,'starts_on'=>$start,'due_on'=>$due,'portal_visible'=>$portal?1:0,'encrypted_payload'=>'pending']);
            query('UPDATE sp_assignments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['guidance'=>$guid]),assignmentPurpose($t,$id,1)),$t,$id]);
            trail($c,'assignment.created','sp_assignment',$id,['portal'=>$portal]); return ['id'=>$id];
        });
    }
    if (preg_match('#^assignments/(\d+)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $s=lockOwned($c,'sp_assignments',(int)$m[1],'Atividade'); clinicalAccess($c,(int)$s['patient_id'],'clinical.write');
            if ((int)$s['version']!==integer($d['version']??0)) fail(409,'A atividade foi alterada. Recarregue.','version_conflict');
            $status=choice($d['status']??$s['status'],array_keys(ASSIGNMENT_STATUS)); $portal=array_key_exists('portal_visible',$d)?(flag($d,'portal_visible')?1:0):(int)$s['portal_visible'];
            query('UPDATE sp_assignments SET status=?,portal_visible=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$portal,$t,$s['id']]);
            query('UPDATE sp_assignments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json(['guidance'=>text($d,'guidance',0,3000)]),assignmentPurpose($t,(int)$s['id'],(int)$s['version']+1)),$t,$s['id']]);
            trail($c,'assignment.updated','sp_assignment',(int)$s['id'],['status'=>$status,'portal'=>(bool)$portal]); return ['updated'=>true];
        });
    }
    if (preg_match('#^assignments/(\d+)/adherence$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $s=lockOwned($c,'sp_assignments',(int)$m[1],'Atividade'); clinicalAccess($c,(int)$s['patient_id'],'clinical.write');
            return ['id'=>adherenceSave($c,$s,$d,'professional',null)];
        });
    }
    fail(404,'Operação não encontrada.');
}
/** Adesão relatada (pelo profissional ou pelo portal). Uma entrada por dia e origem; repetir no mesmo dia atualiza. */
function adherenceSave(array $c,array $s,array $d,string $source,?int $account): int {
    $t=(int)$s['tenant_id']; if ($s['status']!=='active') fail(422,'A atividade não está em andamento.');
    $on=dateValue($d['entry_on']??null); $today=(new \DateTimeImmutable('now',new \DateTimeZone((string)scalar('SELECT timezone FROM tenants WHERE id=?',[$t])?:'America/Sao_Paulo')))->format('Y-m-d');
    if ($on>$today || $on<$s['starts_on'] || ($s['due_on'] && $on>$s['due_on'])) fail(422,'Data fora do período da atividade.');
    $done=choice($d['done']??'',array_keys(ADHERENCE)); $note=text($d,'note',0,1000);
    $prev=row('SELECT id FROM sp_assignment_adherence WHERE tenant_id=? AND assignment_id=? AND entry_on=? AND source=?',[$t,$s['id'],$on,$source]);
    $id=$prev?(int)$prev['id']:insert('sp_assignment_adherence',['tenant_id'=>$t,'assignment_id'=>$s['id'],'entry_on'=>$on,'done'=>$done,'source'=>$source,'author_id'=>$source==='professional'?$c['id']:null,'portal_account_id'=>$account]);
    query('UPDATE sp_assignment_adherence SET done=?,encrypted_note=? WHERE tenant_id=? AND id=?',[$done,$note!==''?encrypt($note,adherencePurpose($t,$id)):null,$t,$id]);
    return $id;
}
