<?php
declare(strict_types=1);
// Episódios de cuidado, planos terapêuticos com objetivos mensuráveis, sessões (vinculadas à agenda e ao plano, sem cobrança)
// e evolução por objetivo. Significado, unidade, linha de base, meta e critérios são definidos pelo fonoaudiólogo.
namespace VC\SP;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Assessments.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const EPISODE_STATUS=['active'=>'Em atendimento','paused'=>'Pausado','discharged'=>'Alta','abandoned'=>'Abandono','referred'=>'Encaminhado'];
const PLAN_STATUS=['draft'=>'Rascunho','active'=>'Vigente','closed'=>'Encerrado'];
const GOAL_STATUS=['active'=>'Em andamento','achieved'=>'Atingido','partial'=>'Parcialmente atingido','not_achieved'=>'Não atingido','suspended'=>'Suspenso'];
const SUPPORT_LEVELS=['independent'=>'Independente','minimal'=>'Auxílio mínimo','moderate'=>'Auxílio moderado','maximal'=>'Auxílio máximo','total'=>'Dependente / auxílio total'];
const ATTENDANCE=['present'=>'Presente','late'=>'Atrasou','remote'=>'Remoto','absent'=>'Ausente'];

function episodePurpose(int $t,int $id,int $v): string { return "$t:sp_episode:$id:$v"; }
function planPurpose(int $t,int $id,int $v): string { return "$t:sp_care_plan:$id:$v"; }
function goalPurpose(int $t,int $id,int $v): string { return "$t:sp_goal:$id:$v"; }
function sessionPurpose(int $t,int $id,int $v): string { return "$t:sp_session:$id:$v"; }

function goalInput(array $g,int $i): array {
    $type=choice($g['measure_type']??'quantitative',['quantitative','qualitative']);
    $p=['description'=>text($g,'description',3,1000),'indicator'=>text($g,'indicator',0,300),'measure_type'=>$type,'unit'=>text($g,'unit',0,30),'method'=>text($g,'method',0,120),
        'baseline'=>$type==='quantitative'?numberValue($g['baseline']??null,'Linha de base',-99999,99999):text($g,'baseline',0,300),
        'target'=>$type==='quantitative'?numberValue($g['target']??null,'Meta',-99999,99999):text($g,'target',0,300),'success_criteria'=>text($g,'success_criteria',0,500),'frequency'=>text($g,'frequency',0,160)];
    if ($type==='quantitative' && $p['unit']==='') fail(422,'Objetivo '.($i+1).': informe a unidade da medida (definida por você).');
    return ['kind'=>choice($g['kind']??'specific',['general','specific']),'domain'=>choice($g['domain']??'outro',array_keys(DOMAINS+AREAS)),'review_on'=>dateValue($g['review_on']??null,true),'parent_index'=>($g['parent_index']??'')===''?null:integer($g['parent_index'],0,100),'payload'=>$p,'id'=>idOrNull($g['id']??null)];
}
function planGoals(array $c,int $plan): array {
    return array_map(fn($g)=>['id'=>(int)$g['id'],'parent_id'=>$g['parent_id']?(int)$g['parent_id']:null,'kind'=>$g['kind'],'domain'=>$g['domain'],'status'=>$g['status'],'review_on'=>$g['review_on'],'version'=>(int)$g['version']]+json_decode(decrypt($g['encrypted_payload'],goalPurpose($c['tenant_id'],(int)$g['id'],(int)$g['version'])),true),
        rows('SELECT * FROM sp_goals WHERE tenant_id=? AND plan_id=? ORDER BY sort_order,id',[$c['tenant_id'],$plan]));
}
function planOwned(array $c,mixed $id,bool $write=false): array { $p=owned($c,'sp_care_plans',$id,'Plano'); clinicalAccess($c,(int)$p['patient_id'],$write?'clinical.write':'clinical.read'); return $p; }
function planPayload(array $c,array $p): array { return json_decode(decrypt($p['encrypted_payload'],planPurpose($c['tenant_id'],(int)$p['id'],(int)$p['version'])),true); }
/** Grava objetivos do plano. Objetivos com sessões medidas não são apagados: são suspensos, preservando histórico. */
function saveGoals(array $c,int $plan,array $goals): void {
    $t=$c['tenant_id']; $ids=[]; $byIndex=[];
    foreach ($goals as $i=>$g) {
        if ($g['id']) { $o=owned($c,'sp_goals',$g['id'],'Objetivo'); if ((int)$o['plan_id']!==$plan) fail(422,'Objetivo de outro plano.'); $v=(int)$o['version']+1;
            query('UPDATE sp_goals SET kind=?,domain=?,review_on=?,sort_order=?,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$g['kind'],$g['domain'],$g['review_on'],$i,encrypt(json($g['payload']),goalPurpose($t,(int)$o['id'],$v)),$v,now(),$t,$o['id']]); $gid=(int)$o['id']; }
        else { $gid=insert('sp_goals',['tenant_id'=>$t,'plan_id'=>$plan,'kind'=>$g['kind'],'domain'=>$g['domain'],'review_on'=>$g['review_on'],'sort_order'=>$i,'encrypted_payload'=>'pending']); query('UPDATE sp_goals SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($g['payload']),goalPurpose($t,$gid,1)),$t,$gid]); }
        $ids[]=$gid; $byIndex[$i]=$gid;
    }
    foreach ($goals as $i=>$g) query('UPDATE sp_goals SET parent_id=? WHERE tenant_id=? AND id=?',[$g['parent_index']!==null && isset($byIndex[$g['parent_index']]) && $g['parent_index']!==$i?$byIndex[$g['parent_index']]:null,$t,$byIndex[$i]]);
    $old=array_map('intval',query('SELECT id FROM sp_goals WHERE tenant_id=? AND plan_id=?',[$t,$plan])->fetchAll(\PDO::FETCH_COLUMN));
    foreach (array_diff($old,$ids) as $gone) query("UPDATE sp_goals SET status='suspended',updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$gone]);
}
function sessionContent(array $c,array $d,?array $plan,bool $strict): array {
    $goals=$plan?array_column(planGoals($c,(int)$plan['id']),null,'id'):[];
    $worked=array_values(array_unique(array_map('intval',is_array($d['goals_worked']??null)?$d['goals_worked']:[]))); foreach ($worked as $g) if (!isset($goals[$g])) fail(422,'Objetivo trabalhado não pertence ao plano da sessão.');
    $measures=[];
    foreach (array_slice(is_array($d['measures']??null)?$d['measures']:[],0,60) as $mm) {
        if (!is_array($mm)) continue; $gid=integer($mm['goal_id']??0); if (!isset($goals[$gid])) fail(422,'Medida de objetivo que não pertence ao plano.'); $g=$goals[$gid];
        $state=choice($mm['state']??'value',['value','not_assessed']);
        $val=$state==='not_assessed'?null:($g['measure_type']==='quantitative'?numberValue($mm['value']??null,'Medida',-99999,99999):text($mm,'value',1,300));
        if ($state==='value' && ($val===null || $val==='')) continue;
        // A unidade e o método são os do objetivo: medidas incompatíveis não são aceitas para o mesmo objetivo.
        $unit=text($mm,'unit',0,30); if ($g['measure_type']==='quantitative' && $unit!=='' && $unit!==$g['unit']) fail(422,'Unidade diferente da definida no objetivo ('.$g['unit'].'). Ajuste o objetivo ou registre como observação.','incompatible_unit');
        $measures[]=['goal_id'=>$gid,'state'=>$state,'value'=>$val,'unit'=>$g['unit'],'method'=>$g['method'],'note'=>text($mm,'note',0,300)];
        if (!in_array($gid,$worked,true)) $worked[]=$gid;
    }
    $x=['goals_worked'=>$worked,'activities'=>text($d,'activities',0,4000),'support_level'=>($d['support_level']??'')===''?'':choice($d['support_level'],array_keys(SUPPORT_LEVELS)),'responses'=>text($d,'responses',0,6000),
        'measures'=>$measures,'incidents'=>text($d,'incidents',0,2000),'guidance'=>text($d,'guidance',0,3000),'notes'=>text($d,'notes',0,4000)];
    if ($strict && $x['activities']==='' && $x['responses']==='' && !$measures && $x['notes']==='') fail(422,'Registre atividades, respostas, medidas ou observações antes de finalizar.');
    return $x;
}
function sessionOwned(array $c,mixed $id,bool $write=false): array {
    $s=owned($c,'sp_sessions',$id,'Sessão'); clinicalAccess($c,(int)$s['patient_id'],$write?'clinical.write':'clinical.read');
    if ($write && (int)$s['professional_id']!==$c['id']) fail(403,'Somente o fonoaudiólogo responsável revisa e finaliza esta sessão.','forbidden');
    return $s;
}
function sessionsHtml(array $c,int $pid,string $from,string $to): string {
    $t=$c['tenant_id']; $h='';
    foreach (rows("SELECT s.*,u.name author FROM sp_sessions s JOIN users u ON u.id=s.professional_id WHERE s.tenant_id=? AND s.patient_id=? AND s.status='final' AND s.held_on BETWEEN ? AND ? ORDER BY s.held_on,s.id",[$t,$pid,$from,$to]) as $s) {
        $x=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version'])),true);
        $h.='<h2>Sessão · '.esc(brDate($s['held_on'])).' · '.esc(ATTENDANCE[$s['attendance']]).($s['duration_minutes']?' · '.(int)$s['duration_minutes'].' min':'').'</h2><p class="muted">'.esc($s['author']).'</p><table>';
        foreach (['activities'=>'Atividades','responses'=>'Respostas observadas','incidents'=>'Intercorrências','guidance'=>'Orientações','notes'=>'Observações'] as $k=>$l) if (($x[$k]??'')!=='') $h.='<tr><th style="width:30%">'.esc($l).'</th><td>'.nl2br(esc($x[$k])).'</td></tr>';
        if ($x['support_level']) $h.='<tr><th>Nível de auxílio</th><td>'.esc(SUPPORT_LEVELS[$x['support_level']]).'</td></tr>';
        foreach ($x['measures'] as $mm) $h.='<tr><th>Medida (objetivo #'.(int)$mm['goal_id'].')</th><td>'.esc($mm['state']==='value'?str_replace('.',',',(string)$mm['value']).' '.$mm['unit']:'Não avaliado').'</td></tr>';
        foreach (addendaList($c,'session',(int)$s['id']) as $a) $h.='<tr><th>Adendo</th><td>'.esc($a['author_name']).': '.nl2br(esc($a['text'])).' <em>('.esc($a['reason']).')</em></td></tr>';
        $h.='</table>';
    }
    return $h;
}
function plansHtml(array $c,int $pid): string {
    $h=''; foreach (rows("SELECT * FROM sp_care_plans WHERE tenant_id=? AND patient_id=? AND status<>'draft' ORDER BY id",[$c['tenant_id'],$pid]) as $p) {
        $x=planPayload($c,$p); $h.='<h2>Plano terapêutico #'.(int)$p['id'].' · '.esc(PLAN_STATUS[$p['status']]).'</h2><p>'.nl2br(esc($x['general_objectives']??'')).'</p><table><tr><th>Objetivo</th><th>Indicador</th><th>Linha de base</th><th>Meta</th><th>Situação</th></tr>';
        foreach (planGoals($c,(int)$p['id']) as $g) $h.='<tr><td>'.esc(($g['kind']==='general'?'[Geral] ':'').$g['description']).'</td><td>'.esc($g['indicator']).'</td><td>'.esc(trim(($g['baseline']??'').' '.$g['unit'])).'</td><td>'.esc(trim(($g['target']??'').' '.$g['unit'])).'</td><td>'.esc(GOAL_STATUS[$g['status']]).'</td></tr>';
        $h.='</table>';
    }
    return $h;
}
/** Série por objetivo: só medidas da mesma unidade e método, de sessões finalizadas. Sessões que trabalharam o objetivo sem medida aparecem como lacuna. */
function goalSeries(array $c,array $goal,int $patient): array {
    $t=$c['tenant_id']; $points=[]; $gaps=[]; $incompatible=0;
    foreach (rows("SELECT id,held_on,version,encrypted_payload FROM sp_sessions WHERE tenant_id=? AND patient_id=? AND status='final' ORDER BY held_on,id",[$t,$patient]) as $s) {
        $x=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version'])),true); $found=false;
        foreach ($x['measures'] as $mm) if ((int)$mm['goal_id']===$goal['id']) { if ($mm['state']!=='value') continue; if ($mm['unit']!==$goal['unit'] || $mm['method']!==$goal['method']) { $incompatible++; continue; } $points[]=['date'=>$s['held_on'],'value'=>$mm['value'],'session_id'=>(int)$s['id'],'note'=>$mm['note']]; $found=true; }
        if (!$found && in_array($goal['id'],array_map('intval',$x['goals_worked']),true)) $gaps[]=$s['held_on'];
    }
    return ['goal_id'=>$goal['id'],'description'=>$goal['description'],'measure_type'=>$goal['measure_type'],'unit'=>$goal['unit'],'method'=>$goal['method'],'baseline'=>$goal['baseline'],'target'=>$goal['target'],'points'=>$points,'gaps'=>$gaps,'incompatible'=>$incompatible];
}
/** Séries das avaliações: agrupadas por rótulo + unidade + método (+ orelha e frequência). Grupos diferentes nunca são somados. */
function assessmentSeries(array $c,int $patient): array {
    $t=$c['tenant_id']; $groups=[];
    foreach (rows("SELECT id,domain,assessed_on,version,encrypted_payload FROM sp_assessments WHERE tenant_id=? AND patient_id=? AND status='final' ORDER BY assessed_on,id",[$t,$patient]) as $a) {
        $x=json_decode(decrypt($a['encrypted_payload'],assessmentPurpose($t,(int)$a['id'],(int)$a['version'])),true);
        foreach ($x['measures'] as $mm) { if ($mm['state']!=='value') continue; $k=implode('|',[$a['domain'],$mm['label'],$mm['unit'],$mm['method'],$mm['ear']??'',$mm['frequency_hz']??'']);
            $groups[$k]??=['domain'=>$a['domain'],'label'=>$mm['label'],'unit'=>$mm['unit'],'method'=>$mm['method'],'ear'=>$mm['ear']??null,'frequency_hz'=>$mm['frequency_hz']??null,'points'=>[]]; $groups[$k]['points'][]=['date'=>$a['assessed_on'],'value'=>$mm['value'],'assessment_id'=>(int)$a['id']]; }
    }
    return array_values($groups);
}

function therapyRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Episódios de cuidado ----------
    if ($route==='episodes' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($e)=>['id'=>(int)$e['id'],'area'=>$e['area'],'started_on'=>$e['started_on'],'status'=>$e['status'],'status_label'=>EPISODE_STATUS[$e['status']],'closed_on'=>$e['closed_on'],'version'=>(int)$e['version'],'professional_name'=>$e['professional_name']]+json_decode(decrypt($e['encrypted_payload'],episodePurpose($t,(int)$e['id'],(int)$e['version'])),true),
            rows('SELECT e.*,u.name professional_name FROM sp_episodes e JOIN users u ON u.id=e.professional_id WHERE e.tenant_id=? AND e.patient_id=? ORDER BY e.started_on DESC,e.id DESC',[$t,$p])),'status_labels'=>EPISODE_STATUS,'areas'=>AREAS];
    }
    if ($route==='episodes' && $method==='POST') {
        $d=body(); $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $area=choice($d['area']??'',array_keys(AREAS)); $on=dateValue($d['started_on']??today($c)); if ($on>today($c)) fail(422,'Data futura.');
        $x=['reason'=>text($d,'reason',0,2000),'history'=>[]];
        return write($c,function() use($c,$t,$p,$area,$on,$x) { $id=insert('sp_episodes',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'area'=>$area,'started_on'=>$on,'encrypted_payload'=>'pending']); query('UPDATE sp_episodes SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),episodePurpose($t,$id,1)),$t,$id]); trail($c,'episode.created','sp_episode',$id,['area'=>$area]); return ['id'=>$id]; });
    }
    if (preg_match('#^episodes/(\d+)/(close|reopen)$#',$route,$m) && $method==='POST') {
        $d=body();
        return write($c,function() use($c,$t,$m,$d) {
            $e=lockOwned($c,'sp_episodes',(int)$m[1],'Episódio'); clinicalAccess($c,(int)$e['patient_id'],'clinical.write'); $id=(int)$e['id'];
            if ((int)$e['version']!==integer($d['version']??0)) fail(409,'O episódio foi alterado. Recarregue.','version_conflict');
            $x=json_decode(decrypt($e['encrypted_payload'],episodePurpose($t,$id,(int)$e['version'])),true); $v=(int)$e['version']+1;
            if ($m[2]==='close') {
                if ($e['status']!=='active') fail(422,'Somente episódios em atendimento são encerrados ou pausados.');
                $status=choice($d['status']??'',['paused','discharged','abandoned','referred']); $on=dateValue($d['closed_on']??today($c)); if ($on<$e['started_on'] || $on>today($c)) fail(422,'Data de encerramento inválida.');
                $entry=['action'=>$status,'on'=>$on,'justification'=>text($d,'justification',5,3000),'summary'=>text($d,'summary',0,6000),'referral_to'=>$status==='referred'?text($d,'referral_to',3,300):'','by'=>$c['name'],'at'=>now()];
                $x['history'][]=$entry; query('UPDATE sp_episodes SET status=?,closed_on=?,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$status,$on,encrypt(json($x),episodePurpose($t,$id,$v)),$v,now(),$t,$id]);
                revisionSave($c,'episode',$id,$v,encrypt(json($x),episodePurpose($t,$id,$v)),EPISODE_STATUS[$status]); trail($c,'episode.'.$status,'sp_episode',$id); return ['status'=>$status];
            }
            if ($e['status']==='active') fail(422,'O episódio já está em atendimento.');
            // Reabertura autorizada: fonoaudiólogo da equipe de cuidado, com justificativa. O histórico de encerramento é preservado.
            $x['history'][]=['action'=>'reopened','on'=>today($c),'justification'=>text($d,'justification',5,3000),'by'=>$c['name'],'at'=>now()];
            query("UPDATE sp_episodes SET status='active',closed_on=NULL,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?",[encrypt(json($x),episodePurpose($t,$id,$v)),$v,now(),$t,$id]);
            trail($c,'episode.reopened','sp_episode',$id); return ['status'=>'active'];
        });
    }
    // ---------- Planos terapêuticos ----------
    if ($route==='care-plans' && $method==='GET' && ($_GET['patient_id']??'')==='') {
        // Visão geral do profissional: planos dos pacientes da sua equipe de cuidado, por data de revisão.
        if (!can($c,'clinical.read') || !$c['is_professional']) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows("SELECT p.id,p.patient_id,pt.name patient_name,p.status,p.review_on,p.updated_at,(SELECT COUNT(*) FROM sp_goals g WHERE g.tenant_id=p.tenant_id AND g.plan_id=p.id AND g.status='active') active_goals FROM sp_care_plans p JOIN sp_patients pt ON pt.tenant_id=p.tenant_id AND pt.id=p.patient_id JOIN sp_care_team ct ON ct.tenant_id=p.tenant_id AND ct.patient_id=p.patient_id AND ct.professional_id=? WHERE p.tenant_id=? AND p.status<>'closed' ORDER BY p.review_on IS NULL,p.review_on,pt.name LIMIT 500",[$c['id'],$t]),'status_labels'=>PLAN_STATUS];
    }
    if ($route==='sessions' && $method==='GET' && ($_GET['patient_id']??'')==='') {
        // Pendências de documentação do profissional: atendimentos concluídos sem sessão e rascunhos.
        if (!can($c,'clinical.read') || !$c['is_professional']) fail(403,'Sem permissão.','forbidden');
        return ['missing'=>rows("SELECT a.id appointment_id,a.patient_id,pt.name patient_name,a.start_at,s.name service_name FROM sp_appointments a JOIN sp_patients pt ON pt.tenant_id=a.tenant_id AND pt.id=a.patient_id LEFT JOIN sp_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE a.tenant_id=? AND a.professional_id=? AND a.kind='appointment' AND a.status IN ('completed','in_progress') AND a.start_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 DAY) AND NOT EXISTS (SELECT 1 FROM sp_sessions x WHERE x.tenant_id=a.tenant_id AND x.appointment_id=a.id) ORDER BY a.start_at DESC LIMIT 200",[$t,$c['id']]),
            'drafts'=>rows("SELECT s.id,s.patient_id,pt.name patient_name,s.held_on FROM sp_sessions s JOIN sp_patients pt ON pt.tenant_id=s.tenant_id AND pt.id=s.patient_id WHERE s.tenant_id=? AND s.professional_id=? AND s.status='draft' ORDER BY s.held_on DESC LIMIT 200",[$t,$c['id']])];
    }
    if ($route==='care-plans' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($x)=>['id'=>(int)$x['id'],'status'=>$x['status'],'status_label'=>PLAN_STATUS[$x['status']],'review_on'=>$x['review_on'],'episode_id'=>$x['episode_id'],'version'=>(int)$x['version'],'professional_name'=>$x['professional_name'],'updated_at'=>$x['updated_at'],'goals'=>(int)$x['goals']],
            rows('SELECT p.*,u.name professional_name,(SELECT COUNT(*) FROM sp_goals g WHERE g.tenant_id=p.tenant_id AND g.plan_id=p.id AND g.status<>\'suspended\') goals FROM sp_care_plans p JOIN users u ON u.id=p.professional_id WHERE p.tenant_id=? AND p.patient_id=? ORDER BY p.id DESC',[$t,$p]))];
    }
    if (($route==='care-plans' || preg_match('#^care-plans/(\d+)$#',$route,$m)) && $method==='POST') {
        $d=body(); $goals=array_map(fn($g,$i)=>goalInput(is_array($g)?$g:[],$i),array_values(is_array($d['goals']??null)?$d['goals']:[]),array_keys(array_values(is_array($d['goals']??null)?$d['goals']:[])));
        if (count($goals)>60) fail(422,'Até 60 objetivos por plano.');
        $x=['general_objectives'=>text($d,'general_objectives',0,4000),'frequency'=>text($d,'frequency',0,160),'notes'=>text($d,'notes',0,4000)]; $review=dateValue($d['review_on']??null,true);
        if (empty($m[1])) {
            $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write'); $episode=episodeValue($c,$d['episode_id']??null,(int)$p['id']);
            return write($c,function() use($c,$t,$p,$episode,$review,$x,$goals) { $id=insert('sp_care_plans',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'episode_id'=>$episode,'review_on'=>$review,'encrypted_payload'=>'pending']); query('UPDATE sp_care_plans SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),planPurpose($t,$id,1)),$t,$id]); saveGoals($c,$id,$goals); trail($c,'plan.created','sp_care_plan',$id,['goals'=>count($goals)]); return ['id'=>$id]; });
        }
        return write($c,function() use($c,$t,$m,$d,$review,$x,$goals) {
            $p=planOwned($c,$m[1],true); $p=lockOwned($c,'sp_care_plans',(int)$p['id'],'Plano'); if ((int)$p['version']!==integer($d['version']??0)) fail(409,'O plano foi alterado. Recarregue.','version_conflict');
            if ($p['status']==='closed') fail(422,'Plano encerrado não é alterado. Crie um novo plano.');
            $id=(int)$p['id']; $old=planPayload($c,$p); revisionSave($c,'plan',$id,(int)$p['version'],encrypt(json(['plan'=>$old,'goals'=>planGoals($c,$id)]),planPurpose($t,$id,(int)$p['version'])),text($d,'reason',0,300)?:'Revisão do plano');
            $v=(int)$p['version']+1; query('UPDATE sp_care_plans SET review_on=?,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[$review,encrypt(json($x),planPurpose($t,$id,$v)),$v,now(),$t,$id]);
            saveGoals($c,$id,$goals); trail($c,'plan.updated','sp_care_plan',$id,['version'=>$v]); return ['version'=>$v];
        });
    }
    if (preg_match('#^care-plans/(\d+)$#',$route,$m) && $method==='GET') {
        $p=planOwned($c,$m[1]); $id=(int)$p['id'];
        return ['id'=>$id,'patient_id'=>(int)$p['patient_id'],'status'=>$p['status'],'status_label'=>PLAN_STATUS[$p['status']],'review_on'=>$p['review_on'],'episode_id'=>$p['episode_id'],'version'=>(int)$p['version'],'content'=>planPayload($c,$p),'goals'=>planGoals($c,$id),
            'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$p['professional_id']]),'revisions'=>revisionList($c,'plan',$id),'goal_status'=>GOAL_STATUS,'domains'=>DOMAINS,'can_edit'=>$p['status']!=='closed' && can($c,'clinical.write')];
    }
    if (preg_match('#^care-plans/(\d+)/revisions/(\d+)$#',$route,$m) && $method==='GET') { $p=planOwned($c,$m[1]); return revisionGet($c,'plan',(int)$p['id'],integer($m[2]),planPurpose($t,(int)$p['id'],integer($m[2]))); }
    if (preg_match('#^care-plans/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); $to=choice($d['status']??'',['active','closed']);
        return write($c,function() use($c,$t,$m,$to,$d) { $p=planOwned($c,$m[1],true); $p=lockOwned($c,'sp_care_plans',(int)$p['id'],'Plano'); $ok=['draft'=>['active','closed'],'active'=>['closed'],'closed'=>[]][$p['status']];
            if (!in_array($to,$ok,true)) fail(422,'Mudança de situação não permitida.'); if ($to==='active' && !scalar("SELECT 1 FROM sp_goals WHERE tenant_id=? AND plan_id=? AND status<>'suspended'",[$t,$p['id']])) fail(422,'Inclua ao menos um objetivo antes de ativar.');
            query('UPDATE sp_care_plans SET status=?,updated_at=? WHERE tenant_id=? AND id=?',[$to,now(),$t,$p['id']]); trail($c,'plan.'.$to,'sp_care_plan',(int)$p['id'],['reason'=>text($d,'reason',0,300)]); return ['status'=>$to]; });
    }
    if (preg_match('#^goals/(\d+)/status$#',$route,$m) && $method==='POST') {
        $d=body(); $st=choice($d['status']??'',array_keys(GOAL_STATUS)); $note=text($d,'note',0,500);
        return write($c,function() use($c,$t,$m,$st,$note) { $g=lockOwned($c,'sp_goals',(int)$m[1],'Objetivo'); $p=planOwned($c,$g['plan_id'],true); if ($p['status']==='closed') fail(422,'Plano encerrado.');
            query('UPDATE sp_goals SET status=?,updated_at=? WHERE tenant_id=? AND id=?',[$st,now(),$t,$g['id']]); trail($c,'goal.status','sp_goal',(int)$g['id'],['status'=>$st,'note'=>$note]); return ['status'=>$st]; });
    }
    // ---------- Sessões ----------
    if ($route==='sessions' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>rows("SELECT s.id,s.held_on,s.attendance,s.duration_minutes,s.status,s.version,s.appointment_id,s.plan_id,u.name professional_name,(SELECT COUNT(*) FROM sp_addenda a WHERE a.tenant_id=s.tenant_id AND a.entity='session' AND a.entity_id=s.id) addenda FROM sp_sessions s JOIN users u ON u.id=s.professional_id WHERE s.tenant_id=? AND s.patient_id=? ORDER BY s.held_on DESC,s.id DESC",[$t,$p]),'attendance'=>ATTENDANCE,'support_levels'=>SUPPORT_LEVELS];
    }
    if ($route==='sessions' && $method==='POST') {
        $d=body(); $p=owned($c,'sp_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write');
        $appointment=idOrNull($d['appointment_id']??null); $on=dateValue($d['held_on']??today($c));
        if ($appointment) { $a=owned($c,'sp_appointments',$appointment,'Agendamento'); if ((int)$a['patient_id']!==(int)$p['id']) fail(422,'O agendamento é de outro paciente.'); if (in_array($a['status'],['canceled','rescheduled'],true)) fail(422,'Agendamento cancelado ou remarcado.'); $on=utcToLocal($c,$a['start_at'])->format('Y-m-d'); }
        if ($on>today($c)) fail(422,'A sessão não pode estar no futuro.');
        $plan=idOrNull($d['plan_id']??null)?planOwned($c,$d['plan_id']):null; if ($plan && (int)$plan['patient_id']!==(int)$p['id']) fail(422,'O plano é de outro paciente.'); if ($plan && $plan['status']!=='active') fail(422,'Vincule a sessão a um plano vigente.');
        $att=choice($d['attendance']??'present',array_keys(ATTENDANCE)); $dur=($d['duration_minutes']??'')===''?null:integer($d['duration_minutes'],1,600);
        $final=flag($d,'finalize'); $x=sessionContent($c,$d,$plan,$final);
        return write($c,function() use($c,$t,$p,$appointment,$plan,$on,$att,$dur,$final,$x) {
            if ($appointment && scalar('SELECT 1 FROM sp_sessions WHERE tenant_id=? AND appointment_id=?',[$t,$appointment])) fail(409,'Já existe registro de sessão para este horário.','session_exists');
            $id=insert('sp_sessions',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment,'plan_id'=>$plan?$plan['id']:null,'held_on'=>$on,'attendance'=>$att,'duration_minutes'=>$dur,'encrypted_payload'=>'pending']);
            query('UPDATE sp_sessions SET encrypted_payload=?,status=?,finalized_at=? WHERE tenant_id=? AND id=?',[encrypt(json($x),sessionPurpose($t,$id,1)),$final?'final':'draft',$final?now():null,$t,$id]);
            trail($c,'session.created','sp_session',$id,['final'=>$final]); return ['id'=>$id];
        });
    }
    if (preg_match('#^sessions/(\d+)$#',$route,$m) && $method==='GET') {
        $s=sessionOwned($c,$m[1]); $x=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,(int)$s['id'],(int)$s['version'])),true);
        write($c,fn()=>trail($c,'session.viewed','sp_session',(int)$s['id']));
        return ['id'=>(int)$s['id'],'patient_id'=>(int)$s['patient_id'],'held_on'=>$s['held_on'],'attendance'=>$s['attendance'],'duration_minutes'=>$s['duration_minutes'],'status'=>$s['status'],'version'=>(int)$s['version'],'appointment_id'=>$s['appointment_id'],'plan_id'=>$s['plan_id'],'content'=>$x,
            'goals'=>$s['plan_id']?planGoals($c,(int)$s['plan_id']):[],'professional_name'=>scalar('SELECT name FROM users WHERE id=?',[$s['professional_id']]),'attendance_labels'=>ATTENDANCE,'support_levels'=>SUPPORT_LEVELS,
            'can_edit'=>$s['status']==='draft' && (int)$s['professional_id']===$c['id'] && can($c,'clinical.write'),'can_addendum'=>$s['status']==='final' && can($c,'clinical.write'),'addenda'=>addendaList($c,'session',(int)$s['id'])];
    }
    if (preg_match('#^sessions/(\d+)/addendum$#',$route,$m) && $method==='POST') {
        $d=body(); $s=sessionOwned($c,$m[1]); clinicalAccess($c,(int)$s['patient_id'],'clinical.write'); if ($s['status']!=='final') fail(422,'Rascunhos são editados diretamente.');
        return write($c,fn()=>['id'=>addendumAdd($c,'session',(int)$s['id'],$d)]);
    }
    if (preg_match('#^sessions/(\d+)(/finalize)?$#',$route,$m) && $method==='POST') {
        $d=body(); $action=$m[2]??'';
        return write($c,function() use($c,$t,$m,$d,$action) {
            $s=sessionOwned($c,$m[1],true); $s=lockOwned($c,'sp_sessions',(int)$s['id'],'Sessão'); $id=(int)$s['id'];
            if ((int)$s['version']!==integer($d['version']??0)) fail(409,'A sessão foi alterada. Recarregue.','version_conflict');
            if ($s['status']==='final') { if ($action) return ['status'=>'final','already'=>true]; fail(422,'Sessão finalizada: o original é preservado. Use um adendo.'); }
            $plan=$s['plan_id']?owned($c,'sp_care_plans',$s['plan_id'],'Plano'):null;
            if ($action) { $x=json_decode(decrypt($s['encrypted_payload'],sessionPurpose($t,$id,(int)$s['version'])),true); sessionContent($c,$x,$plan,true);
                query("UPDATE sp_sessions SET status='final',finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[now(),now(),$t,$id]); trail($c,'session.finalized','sp_session',$id); return ['status'=>'final']; }
            $x=sessionContent($c,$d,$plan,false); $att=choice($d['attendance']??$s['attendance'],array_keys(ATTENDANCE)); $dur=($d['duration_minutes']??'')===''?null:integer($d['duration_minutes'],1,600);
            query('UPDATE sp_sessions SET encrypted_payload=?,attendance=?,duration_minutes=?,updated_at=? WHERE tenant_id=? AND id=?',[encrypt(json($x),sessionPurpose($t,$id,(int)$s['version'])),$att,$dur,now(),$t,$id]);
            trail($c,'session.draft_saved','sp_session',$id); return ['saved'=>true];
        });
    }
    // ---------- Evolução (gráficos) ----------
    if ($route==='evolution' && $method==='GET') {
        $p=(int)owned($c,'sp_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        $goals=[]; foreach (rows("SELECT id FROM sp_care_plans WHERE tenant_id=? AND patient_id=? AND status<>'draft' ORDER BY id DESC",[$t,$p]) as $pl) foreach (planGoals($c,(int)$pl['id']) as $g) if ($g['measure_type']==='quantitative') $goals[]=goalSeries($c,$g,$p);
        return ['goals'=>$goals,'assessments'=>assessmentSeries($c,$p),'note'=>'Valores registrados pelo profissional. Somente medidas com a mesma unidade e método são comparadas; ausência de registro aparece como lacuna. Não há interpretação automática.'];
    }
    fail(404,'Operação não encontrada.');
}
