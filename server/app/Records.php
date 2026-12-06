<?php
declare(strict_types=1);
namespace VC;
function recordKind(array $input): array { $kind=choice($input['kind']??'clinical',['clinical','restricted']); return [$kind,$kind==='clinical'?'clinical_records':'restricted_records',$kind==='clinical'?'clinical_record_id':'restricted_record_id']; }
function recordContent(array $d,string $kind,bool $final): array {
    $input=$d['content']??[]; if(!is_array($input))fail(422,'Conteúdo inválido.'); $out=[];
    $keys=$kind==='clinical'?['objectives','evolution','procedures','referrals','continuity']:['notes'];
    foreach($keys as $key) $out[$key]=text($input,$key,($final && in_array($key,['evolution','notes'],true))?1:0,8000);
    return $out;
}
function recordPurpose(int $tenant,string $kind,int $id,int $version): string { return "$tenant:$kind:$id:v$version"; }
function recordDetail(array $record,string $kind,string $foreign): array {
    $c=context(); $tenant=$c['tenant_id']; $id=(int)$record['id'];
    $record['content']=json_decode(decrypt($record['encrypted_payload'],recordPurpose($tenant,$kind,$id,(int)$record['version'])),true,32,JSON_THROW_ON_ERROR); unset($record['encrypted_payload']);
    $versions=rows("SELECT v.version,v.status,v.encrypted_payload,v.created_at,u.name actor_name FROM record_versions v JOIN users u ON u.id=v.actor_id WHERE v.tenant_id=? AND v.$foreign=? ORDER BY v.version DESC",[$tenant,$id]);
    foreach($versions as &$v){$v['content']=json_decode(decrypt($v['encrypted_payload'],recordPurpose($tenant,$kind,$id,(int)$v['version'])),true,32,JSON_THROW_ON_ERROR);unset($v['encrypted_payload']);}
    $addenda=rows("SELECT a.*,u.name actor_name FROM record_addenda a JOIN users u ON u.id=a.actor_id WHERE a.tenant_id=? AND a.$foreign=? ORDER BY a.id",[$tenant,$id]);
    foreach($addenda as &$a){$a['text']=decrypt($a['encrypted_payload'],"$tenant:$kind:$id:addendum:".$a['id']);unset($a['encrypted_payload']);}
    return ['record'=>$record,'versions'=>$versions,'addenda'=>$addenda,'appointment'=>owned('appointments',(int)$record['appointment_id'])];
}
function recordsRoute(string $route,string $method): mixed {
    $c=permit('clinical'); $tenant=$c['tenant_id']; $d=$method==='POST'?body():$_GET; [$kind,$table,$foreign]=recordKind($d);
    if($route==='records' && $method==='GET'){
        $patient=owned('patients',integer($_GET['patient_id']??0),true); [$where,$args]=scope('r'); $args[]=$patient['id'];
        return ['items'=>rows("SELECT r.id,r.patient_id,r.appointment_id,r.status,r.version,r.created_at,r.finalized_at,a.start_at FROM $table r JOIN appointments a ON a.tenant_id=r.tenant_id AND a.id=r.appointment_id WHERE $where AND r.patient_id=? ORDER BY a.start_at DESC LIMIT 1000",$args)];
    }
    if($route==='records' && $method==='POST'){
        $appointment=owned('appointments',integer($d['appointment_id']??0),true);
        if($appointment['kind']!=='session' || in_array($appointment['status'],['canceled','rescheduled'],true))fail(422,'Selecione uma sessão válida para registrar.');
        $final=($d['finalize']??false)===true; if($final && !in_array($appointment['status'],['completed','missed'],true))fail(422,'Registre o comparecimento antes de finalizar.');
        $content=recordContent($d,$kind,$final);
        return tx($tenant,function()use($tenant,$c,$kind,$table,$foreign,$appointment,$final,$content){
            $id=insert($table,['tenant_id'=>$tenant,'patient_id'=>$appointment['patient_id'],'professional_id'=>$c['id'],'appointment_id'=>$appointment['id'],'status'=>$final?'final':'draft','encrypted_payload'=>'','finalized_at'=>$final?now():null]);
            $cipher=encrypt(json($content),recordPurpose($tenant,$kind,$id,1)); query("UPDATE $table SET encrypted_payload=? WHERE tenant_id=? AND id=?",[$cipher,$tenant,$id]);
            insert('record_versions',['tenant_id'=>$tenant,$foreign=>$id,'version'=>1,'status'=>$final?'final':'draft','encrypted_payload'=>$cipher,'actor_id'=>$c['id']]); audit('record.created',$kind,$id,['version'=>1,'status'=>$final?'final':'draft']);return ['id'=>$id,'version'=>1];
        });
    }
    if(preg_match('#^records/(\d+)(?:/(addenda|export))?$#',$route,$m)){
        $id=integer($m[1]); $record=owned($table,$id,true);
        if($method==='GET'){
            if(($m[2]??'')==='export') { recentAuth(); $purpose=choice($_GET['purpose']??'',['continuidade','solicitacao_titular','obrigacao_profissional']); if($record['status']!=='final')fail(422,'Finalize o registro antes de exportar.'); }
            $detail=recordDetail($record,$kind,$foreign); tx($tenant,fn()=>audit(($m[2]??'')==='export'?'record.exported':'record.viewed',$kind,$id,['purpose'=>$purpose??'consulta']));
            if(($m[2]??'')==='export'){
                require_once __DIR__.'/Export.php';$patient=owned('patients',(int)$record['patient_id'],true);
                $lines=[['Paciente',$patient['name']],['Tipo',$kind==='clinical'?'Prontuário psicológico':'Registro documental restrito — uso exclusivo do profissional'],['Profissional',$c['name']],['Sessão (UTC)',$detail['appointment']['start_at']],['Versão',(string)$record['version']],['Finalizado em (UTC)',$record['finalized_at']]];
                $labels=['objectives'=>'Objetivos','evolution'=>'Evolução sintética','procedures'=>'Procedimentos','referrals'=>'Encaminhamentos','continuity'=>'Continuidade','notes'=>'Registro restrito'];
                foreach($detail['record']['content'] as $key=>$value)$lines[]=[$labels[$key],$value];foreach($detail['addenda'] as $a)$lines[]=['Adendo — '.$a['created_at'].' UTC — '.$a['actor_name'],$a['text']];
                pdfDownload('Registro de acompanhamento', ['Campo','Conteúdo'],$lines,'registro-'.$id.'.pdf','Cópia do registro armazenado. A revisão, pertinência e destinação são de responsabilidade do profissional. Não inclui o outro tipo de registro.');
            } return $detail;
        }
        return tx($tenant,function()use($c,$tenant,$id,$d,$kind,$table,$foreign,$m){
            $current=owned($table,$id,true);
            if(($m[2]??'')==='addenda'){
                if($current['status']!=='final')fail(409,'Adendos só podem ser incluídos em registros finalizados.'); $value=text($d,'text',10,8000);
                $aid=insert('record_addenda',['tenant_id'=>$tenant,$foreign=>$id,'actor_id'=>$c['id'],'encrypted_payload'=>'']);
                query('UPDATE record_addenda SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt($value,"$tenant:$kind:$id:addendum:$aid"),$tenant,$aid]);audit('record.addendum',$kind,$id,['addendum_id'=>$aid]);return ['id'=>$aid];
            }
            if($current['status']==='final')fail(409,'Registro finalizado não pode ser alterado. Inclua um adendo.','record_finalized');
            if((int)$current['version']!==integer($d['version']??0))fail(409,'Outra versão foi salva. Recarregue antes de continuar.','stale_version');
            $final=($d['finalize']??false)===true; $appointment=owned('appointments',(int)$current['appointment_id'],true);
            if($final && !in_array($appointment['status'],['completed','missed'],true))fail(422,'Registre o comparecimento antes de finalizar.');
            $version=(int)$current['version']+1; $content=recordContent($d,$kind,$final);$cipher=encrypt(json($content),recordPurpose($tenant,$kind,$id,$version));$status=$final?'final':'draft';
            query("UPDATE $table SET encrypted_payload=?,version=?,status=?,finalized_at=?,updated_at=? WHERE tenant_id=? AND id=?",[$cipher,$version,$status,$final?now():null,now(),$tenant,$id]);
            insert('record_versions',['tenant_id'=>$tenant,$foreign=>$id,'version'=>$version,'status'=>$status,'encrypted_payload'=>$cipher,'actor_id'=>$c['id']]);audit($final?'record.finalized':'record.draft_saved',$kind,$id,['version'=>$version]);return ['id'=>$id,'version'=>$version];
        });
    }
    fail(404,'Operação não encontrada.');
}
