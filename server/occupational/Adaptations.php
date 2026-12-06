<?php
declare(strict_types=1);
// Plano de adaptação ambiental e de rotina: barreiras observadas, adaptações propostas pelo terapeuta, responsável pela implementação,
// contexto, prazo, resultado e acompanhamento do uso de recursos assistivos. Conteúdo cifrado e versionado. Nada é recomendado automaticamente.
namespace VC\OC;

require_once __DIR__.'/Domain.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt};

const ADAPTATION_STATUS=['planned'=>'Planejada','in_progress'=>'Em implementação','done'=>'Concluída','discarded'=>'Descartada'];

function adaptationPurpose(int $t,int $id,int $v): string { return "$t:oc_adaptation:$id:$v"; }
function adaptationPayload(array $c,array $a): array { return json_decode(decrypt($a['encrypted_payload'],adaptationPurpose($c['tenant_id'],(int)$a['id'],(int)$a['version'])),true); }
function adaptationInput(array $d): array {
    return ['barrier'=>text($d,'barrier',3,2000),'proposal'=>text($d,'proposal',3,2000),'source'=>choice($d['source']??'observation',array_keys(SOURCES)),
        'result'=>text($d,'result',0,2000),'assistive_use'=>text($d,'assistive_use',0,2000),'notes'=>text($d,'notes',0,2000)];
}
function adaptationRow(array $c,array $a): array {
    return ['id'=>(int)$a['id'],'patient_id'=>(int)$a['patient_id'],'episode_id'=>$a['episode_id'],'resource_id'=>$a['resource_id'],'resource_name'=>$a['resource_name']??null,'context'=>$a['context'],'context_label'=>CONTEXTS[$a['context']],
        'responsible'=>$a['responsible'],'due_on'=>$a['due_on'],'status'=>$a['status'],'status_label'=>ADAPTATION_STATUS[$a['status']],'version'=>(int)$a['version'],'professional_name'=>$a['professional_name']??null,'updated_at'=>$a['updated_at']]+adaptationPayload($c,$a);
}
function adaptationsHtml(array $c,int $pid): string {
    $items=rows("SELECT a.*,r.name resource_name FROM oc_adaptations a LEFT JOIN oc_resources r ON r.tenant_id=a.tenant_id AND r.id=a.resource_id WHERE a.tenant_id=? AND a.patient_id=? AND a.status<>'discarded' ORDER BY a.id",[$c['tenant_id'],$pid]);
    if (!$items) return '';
    $h='<h2>Adaptações ambientais e de rotina</h2><table><tr><th>Barreira</th><th>Adaptação proposta</th><th>Contexto</th><th>Responsável</th><th>Prazo</th><th>Situação e resultado</th></tr>';
    foreach ($items as $a) { $x=adaptationRow($c,$a); $h.='<tr><td>'.nl2br(esc($x['barrier'])).'</td><td>'.nl2br(esc($x['proposal'])).($x['resource_name']?'<br><em>Recurso: '.esc($x['resource_name']).'</em>':'').'</td><td>'.esc($x['context_label']).'</td><td>'.esc($x['responsible']).'</td><td>'.esc(brDate($x['due_on'])).'</td><td>'.esc($x['status_label']).($x['result']?': '.nl2br(esc($x['result'])):'').'</td></tr>'; }
    return $h.'</table>';
}

function adaptationsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='adaptations' && $method==='GET') {
        $p=(int)owned($c,'oc_patients',$_GET['patient_id']??0,'Paciente')['id']; clinicalAccess($c,$p);
        return ['items'=>array_map(fn($a)=>adaptationRow($c,$a),rows('SELECT a.*,r.name resource_name,u.name professional_name FROM oc_adaptations a LEFT JOIN oc_resources r ON r.tenant_id=a.tenant_id AND r.id=a.resource_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY FIELD(a.status,\'in_progress\',\'planned\',\'done\',\'discarded\'),a.due_on IS NULL,a.due_on,a.id DESC',[$t,$p])),
            'status'=>ADAPTATION_STATUS,'contexts'=>CONTEXTS,'sources'=>SOURCES];
    }
    if (($route==='adaptations' || preg_match('#^adaptations/(\d+)$#',$route,$m)) && $method==='POST') {
        $d=body(); $x=adaptationInput($d); $ctxv=choice($d['context']??'domiciliar',array_keys(CONTEXTS)); $resp=text($d,'responsible',2,160); $due=dateValue($d['due_on']??null,true);
        $status=choice($d['status']??'planned',array_keys(ADAPTATION_STATUS)); if ($status==='done' && $x['result']==='') fail(422,'Registre o resultado antes de concluir a adaptação.');
        $res=idOrNull($d['resource_id']??null); if ($res) owned($c,'oc_resources',$res,'Recurso');
        if (empty($m[1])) {
            $p=owned($c,'oc_patients',$d['patient_id']??0,'Paciente'); clinicalAccess($c,(int)$p['id'],'clinical.write'); $episode=episodeValue($c,$d['episode_id']??null,(int)$p['id']);
            return write($c,function() use($c,$t,$p,$episode,$res,$ctxv,$resp,$due,$status,$x) {
                $id=insert('oc_adaptations',['tenant_id'=>$t,'patient_id'=>$p['id'],'professional_id'=>$c['id'],'episode_id'=>$episode,'resource_id'=>$res,'context'=>$ctxv,'responsible'=>$resp,'due_on'=>$due,'status'=>$status,'encrypted_payload'=>'pending']);
                query('UPDATE oc_adaptations SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($x),adaptationPurpose($t,$id,1)),$t,$id]);
                trail($c,'adaptation.created','oc_adaptation',$id,['context'=>$ctxv]); return ['id'=>$id];
            });
        }
        return write($c,function() use($c,$t,$m,$d,$res,$ctxv,$resp,$due,$status,$x) {
            $a=lockOwned($c,'oc_adaptations',(int)$m[1],'Adaptação'); clinicalAccess($c,(int)$a['patient_id'],'clinical.write'); $id=(int)$a['id'];
            if ((int)$a['version']!==integer($d['version']??0)) fail(409,'A adaptação foi alterada. Recarregue.','version_conflict');
            if (in_array($a['status'],['done','discarded'],true)) fail(422,'Adaptação encerrada: registre uma nova se precisar retomar.');
            if ($status==='discarded' && text($d,'reason',5,300)==='') fail(422,'Informe o motivo do descarte.');
            // Histórico: a versão anterior fica guardada cifrada antes da alteração.
            revisionSave($c,'adaptation',$id,(int)$a['version'],$a['encrypted_payload'],text($d,'reason',0,300)?:'Atualização');
            $v=(int)$a['version']+1;
            query('UPDATE oc_adaptations SET resource_id=?,context=?,responsible=?,due_on=?,status=?,encrypted_payload=?,version=?,updated_at=? WHERE tenant_id=? AND id=?',[array_key_exists('resource_id',$d)?$res:$a['resource_id'],$ctxv,$resp,$due,$status,encrypt(json($x),adaptationPurpose($t,$id,$v)),$v,now(),$t,$id]);
            trail($c,'adaptation.updated','oc_adaptation',$id,['status'=>$status]); return ['version'=>$v];
        });
    }
    if (preg_match('#^adaptations/(\d+)/revisions$#',$route,$m) && $method==='GET') {
        $a=owned($c,'oc_adaptations',$m[1],'Adaptação'); clinicalAccess($c,(int)$a['patient_id']);
        return ['items'=>array_map(fn($r)=>$r+revisionGet($c,'adaptation',(int)$a['id'],(int)$r['version'],adaptationPurpose($t,(int)$a['id'],(int)$r['version'])),revisionList($c,'adaptation',(int)$a['id']))];
    }
    fail(404,'Operação não encontrada.');
}
