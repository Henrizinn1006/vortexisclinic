<?php
declare(strict_types=1);
// Biblioteca privada de atividades terapêuticas (objetivo, contexto, materiais, instruções, adaptações, supervisão, segurança, categorias configuráveis)
// e atividades domiciliares atribuídas pelo terapeuta, com frequência, duração, orientações, condições de segurança, prazo e adesão relatada.
// Nada é prescrito automaticamente e nenhuma exposição sensorial é sugerida: o sistema só registra o que o profissional define.
namespace VC\OC;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ASSIGNMENT_STATUS=['active'=>'Em andamento','completed'=>'Concluída','canceled'=>'Cancelada'];
const ADHERENCE=['full'=>'Fez','partial'=>'Fez em parte','none'=>'Não fez'];
function assignmentPurpose(int $t,int $id,int $v): string { return "$t:oc_assignment:$id:$v"; }
function adherencePurpose(int $t,int $id): string { return "$t:oc_adherence:$id"; }
function activityInput(array $d): array {
    $tags=implode(',',array_slice(array_filter(array_map(fn($x)=>mb_substr(trim((string)$x),0,40),is_array($d['tags']??null)?$d['tags']:explode(',',(string)($d['tags']??'')))),0,12));
    return ['title'=>text($d,'title',2,160),'purpose'=>text($d,'purpose',0,500),'category'=>text($d,'category',0,40),'context'=>($d['context']??'')===''?'':choice($d['context'],array_keys(CONTEXTS)),
        'materials'=>text($d,'materials',0,3000),'instructions'=>text($d,'instructions',5,12000),'adaptations'=>text($d,'adaptations',0,3000),'supervision'=>text($d,'supervision',0,300),'safety'=>text($d,'safety',0,3000),
        'age_range'=>text($d,'age_range',0,40),'tags'=>$tags];
}
function assignmentRows(array $c,int $patient,bool $portal=false): array {
    $t=$c['tenant_id'];
    $rows=rows('SELECT s.*,a.title,a.purpose,a.materials,a.instructions,a.adaptations,a.supervision,a.safety act_safety,u.name professional_name FROM oc_assignments s JOIN oc_activities a ON a.tenant_id=s.tenant_id AND a.id=s.activity_id JOIN users u ON u.id=s.professional_id WHERE s.tenant_id=? AND s.patient_id=?'.($portal?" AND s.portal_visible=1 AND s.status='active'":'').' ORDER BY s.status,s.starts_on DESC',[$t,$patient]);
    return array_map(function($s) use($c,$t,$portal) {
        $x=json_decode(decrypt($s['encrypted_payload'],assignmentPurpose($t,(int)$s['id'],(int)$s['version'])),true);
        $adh=array_map(function($a) use($t) { $n=$a['encrypted_note']?json_decode(decrypt($a['encrypted_note'],adherencePurpose($t,(int)$a['id'])),true):[]; return ['entry_on'=>$a['entry_on'],'done'=>$a['done'],'source'=>$a['source'],'note'=>$n['note']??'','difficulties'=>$n['difficulties']??'']; },rows('SELECT * FROM oc_assignment_adherence WHERE tenant_id=? AND assignment_id=? ORDER BY entry_on DESC LIMIT 60',[$t,$s['id']]));
        $out=['id'=>(int)$s['id'],'activity_id'=>(int)$s['activity_id'],'title'=>$s['title'],'purpose'=>$s['purpose'],'materials'=>$s['materials'],'instructions'=>$s['instructions'],'adaptations'=>$s['adaptations'],'supervision'=>$s['supervision'],'frequency'=>$s['frequency'],'duration_minutes'=>$s['duration_minutes']!==null?(int)$s['duration_minutes']:null,'starts_on'=>$s['starts_on'],'due_on'=>$s['due_on'],'status'=>$s['status'],'portal_visible'=>(bool)$s['portal_visible'],'guidance'=>$x['guidance']??'','safety'=>trim(($s['act_safety']?$s['act_safety']."\n":'').($x['safety']??'')),'adherence'=>$adh,'professional_name'=>$s['professional_name']];
        if (!$portal) $out+=['goal_id'=>$s['goal_id'],'version'=>(int)$s['version'],'assignment_safety'=>$x['safety']??''];
        if ($portal) $out['files']=rows('SELECT id,title,mime FROM oc_attachments WHERE tenant_id=? AND activity_id=? AND patient_id IS NULL AND deleted_at IS NULL',[$t,$s['activity_id']]);
        return $out;
    },$rows);
}
function activitiesRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='activities' && $method==='GET') {
        if (!can($c,'activities.manage') && !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden');
        $q=text($_GET,'q',0,100); $where='a.tenant_id=?'; $args=[$t]; if ($q!=='') { $where.=' AND (a.title LIKE ? OR a.tags LIKE ? OR a.purpose LIKE ?)'; array_push($args,"%$q%","%$q%","%$q%"); }
        if (($_GET['category']??'')!=='') { $where.=' AND a.category=?'; $args[]=text($_GET,'category',1,40); }
        if (($_GET['active']??'')==='1') $where.=' AND a.active=1';
        $items=rows("SELECT a.*,u.name author_name FROM oc_activities a JOIN users u ON u.id=a.created_by WHERE $where ORDER BY a.active DESC,a.title LIMIT 500",$args);
        foreach ($items as &$i) $i['files']=rows('SELECT id,title,mime,byte_size FROM oc_attachments WHERE tenant_id=? AND activity_id=? AND patient_id IS NULL AND deleted_at IS NULL',[$t,$i['id']]);
        return ['items'=>$items,'categories'=>tenantSettings($t)['activity_categories'],'contexts'=>CONTEXTS];
    }
    if (($route==='activities' || preg_match('#^activities/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('activities.manage'); $d=body(); $v=activityInput($d); $active=!array_key_exists('active',$d)||flag($d,'active');
        return write($c,function() use($c,$t,$m,$v,$d,$active) {
            if (empty($m[1])) { $id=insert('oc_activities',$v+['tenant_id'=>$t,'created_by'=>$c['id'],'active'=>1]); trail($c,'activity.created','oc_activity',$id); return ['id'=>$id]; }
            $o=lockOwned($c,'oc_activities',(int)$m[1],'Atividade'); if ((int)$o['version']!==integer($d['version']??0)) fail(409,'A atividade foi alterada. Recarregue.','version_conflict');
            query('UPDATE oc_activities SET title=?,purpose=?,category=?,context=?,materials=?,instructions=?,adaptations=?,supervision=?,safety=?,age_range=?,tags=?,active=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[...array_values($v),$active?1:0,now(),$t,$o['id']]);
            trail($c,'activity.updated','oc_activity',(int)$o['id']); return ['id'=>(int)$o['id']];
        });
    }
    // ---------- Atividades domiciliares do paciente ----------
    if ($route==='assignments' && $method==='GET') { $p=(int)owned($c,'oc_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p); return ['items'=>assignmentRows($c,$p),'status_labels'=>ASSIGNMENT_STATUS,'adherence_labels'=>ADHERENCE]; }
    if ($route==='assignments' && $method==='POST') {
        $d=body(); $p=owned($c,'oc_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $act=owned($c,'oc_activities',$d['activity_id']??0,'Atividade'); if (!$act['active']) fail(422,'Atividade inativa.');
        $goal=idOrNull($d['goal_id']??null); if ($goal) { $g=owned($c,'oc_goals',$goal,'Objetivo'); if ((int)scalar('SELECT patient_id FROM oc_care_plans WHERE tenant_id=? AND id=?',[$t,$g['plan_id']])!==(int)$p['id']) fail(422,'Objetivo de outro paciente.'); }
        $start=dateValue($d['starts_on']??today($c)); $due=dateValue($d['due_on']??null,true); if ($due && $due<$start) fail(422,'O prazo termina antes do início.');
        $freq=text($d,'frequency',2,160); $dur=($d['duration_minutes']??'')===''?null:integer($d['duration_minutes'],1,600); $x=['guidance'=>text($d,'guidance',0,3000),'safety'=>text($d,'safety',0,2000)]; $portal=flag($d,'portal_visible');
        // Atividade com exigência de supervisão: a condição de segurança precisa ser descrita pelo terapeuta antes de ir para casa.
        if ($act['supervision']!=='' && $x['safety']==='') fail(422,'Esta atividade exige supervisão: descreva as condições de segurança para a família.','validation',['safety'=>'Obrigatório.']);
        return write($c,function() use($c,$t,$p,$act,$goal,$start,$due,$freq,$dur,$x,$portal) {
            $id=insert('oc_assignments',['tenant_id'=>$t,'patient_id'=>$p['id'],'activity_id'=>$act['id'],'goal_id'=>$goal,'professional_id'=>$c['id'],'frequency'=>$freq,'duration_minutes'=>$dur,'starts_on'=>$start,'due_on'=>$due,'portal_visible'=>$portal?1:0,'encrypted_payload'=>'pending']);
            query('UPDATE oc_assignments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),assignmentPurpose($t,$id,1)),$t,$id]);
            trail($c,'assignment.created','oc_assignment',$id,['portal'=>$portal]); return ['id'=>$id];
        });
    }
    if (preg_match('#^assignments/(\d+)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $s=lockOwned($c,'oc_assignments',(int)$m[1],'Atividade'); clinicalAccess($c,(int)$s['patient_id'],'clinical.write');
            if ((int)$s['version']!==integer($d['version']??0)) fail(409,'A atividade foi alterada. Recarregue.','version_conflict');
            $status=choice($d['status']??$s['status'],array_keys(ASSIGNMENT_STATUS)); $portal=array_key_exists('portal_visible',$d)?(flag($d,'portal_visible')?1:0):(int)$s['portal_visible'];
            query('UPDATE oc_assignments SET status=?,portal_visible=?,version=version+1 WHERE tenant_id=? AND id=?',[$status,$portal,$t,$s['id']]);
            $old=json_decode(decrypt($s['encrypted_payload'],assignmentPurpose($t,(int)$s['id'],(int)$s['version'])),true);
            $x=['guidance'=>array_key_exists('guidance',$d)?text($d,'guidance',0,3000):($old['guidance']??''),'safety'=>array_key_exists('safety',$d)?text($d,'safety',0,2000):($old['safety']??'')];
            query('UPDATE oc_assignments SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),assignmentPurpose($t,(int)$s['id'],(int)$s['version']+1)),$t,$s['id']]);
            trail($c,'assignment.updated','oc_assignment',(int)$s['id'],['status'=>$status,'portal'=>(bool)$portal]); return ['updated'=>true];
        });
    }
    if (preg_match('#^assignments/(\d+)/adherence$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $s=lockOwned($c,'oc_assignments',(int)$m[1],'Atividade'); clinicalAccess($c,(int)$s['patient_id'],'clinical.write');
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
    $done=choice($d['done']??'',array_keys(ADHERENCE)); $note=text($d,'note',0,1000); $diff=text($d,'difficulties',0,1000);
    $prev=row('SELECT id FROM oc_assignment_adherence WHERE tenant_id=? AND assignment_id=? AND entry_on=? AND source=?',[$t,$s['id'],$on,$source]);
    $id=$prev?(int)$prev['id']:insert('oc_assignment_adherence',['tenant_id'=>$t,'assignment_id'=>$s['id'],'entry_on'=>$on,'done'=>$done,'source'=>$source,'author_id'=>$source==='professional'?$c['id']:null,'portal_account_id'=>$account]);
    query('UPDATE oc_assignment_adherence SET done=?,encrypted_note=? WHERE tenant_id=? AND id=?',[$done,($note!==''||$diff!=='')?encrypt(json(['note'=>$note,'difficulties'=>$diff]),adherencePurpose($t,$id)):null,$t,$id]);
    return $id;
}
