<?php
declare(strict_types=1);
namespace VC;
function patientData(array $d): array {
    $email=text($d,'email',0,254); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail válido.');
    $birth=dateValue($d['birth_date']??null,true); if ($birth && $birth>localToday()) fail(422,'Nascimento não pode estar no futuro.');
    $phone=text($d,'phone',0,30); if ($phone!=='' && !preg_match('/^[+()0-9 .-]{8,30}$/D',$phone)) fail(422,'Telefone inválido.');
    return ['name'=>text($d,'name',2,160),'birth_date'=>$birth,'phone'=>$phone,'email'=>$email,'emergency_contact'=>text($d,'emergency_contact',0,250),'start_date'=>dateValue($d['start_date']??null,true)??localToday(),'modality'=>choice($d['modality']??'presencial',['presencial','online','hibrido']),'session_price_cents'=>integer($d['session_price_cents']??0,0,100000000),'frequency'=>text($d,'frequency',0,80),'status'=>choice($d['status']??'active',['active','inactive']),'administrative_notes'=>text($d,'administrative_notes',0,5000)];
}
function patientsRoute(string $route,string $method): mixed {
    $c=permit('patients'); [$where,$args]=scope('p');
    if (($route==='patients' || $route==='search') && $method==='GET') {
        $q=text($_GET,'q',0,100); $page=integer($_GET['page']??1,1,100000); $per=integer($_GET['per_page']??30,1,100);
        if ($q!=='') { $where.=' AND (p.name LIKE ? OR p.email LIKE ?)'; $pattern='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$q).'%'; $args[]=$pattern; $args[]=$pattern; }
        if (!empty($_GET['status'])) { $where.=' AND p.status=?'; $args[]=choice($_GET['status'],['active','inactive']); }
        if (!empty($_GET['professional_id'])) { professional(integer($_GET['professional_id'])); $where.=' AND p.professional_id=?'; $args[]=integer($_GET['professional_id']); }
        $total=(int)scalar("SELECT COUNT(*) FROM patients p WHERE $where",$args); $offset=($page-1)*$per;
        return ['items'=>rows("SELECT p.id,p.name,p.phone,p.email,p.modality,p.status,p.frequency,p.session_price_cents,p.professional_id,u.name professional_name FROM patients p JOIN users u ON u.id=p.professional_id WHERE $where ORDER BY p.name,p.id LIMIT $per OFFSET $offset",$args),'total'=>$total,'page'=>$page,'per_page'=>$per];
    }
    if ($route==='patients' && $method==='POST') {
        $d=body(); $values=patientData($d); $professional=integer($d['professional_id']??$c['id']); professional($professional);
        return tx($c['tenant_id'],function() use($c,$professional,$values){ $id=insert('patients',array_merge($values,['tenant_id'=>$c['tenant_id'],'professional_id'=>$professional])); audit('patient.created','patient',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m)) {
        $id=integer($m[1]); $patient=owned('patients',$id);
        if ($method==='GET') {
            $tenant=$c['tenant_id'];
            $summary=['next_session'=>row("SELECT id,start_at,end_at,status FROM appointments WHERE tenant_id=? AND patient_id=? AND kind='session' AND status IN ('scheduled','confirmed') AND start_at>=? ORDER BY start_at LIMIT 1",[$tenant,$id,now()]),'last_session'=>row("SELECT id,start_at,end_at FROM appointments WHERE tenant_id=? AND patient_id=? AND status='completed' ORDER BY start_at DESC LIMIT 1",[$tenant,$id]),'completed'=>(int)scalar("SELECT COUNT(*) FROM appointments WHERE tenant_id=? AND patient_id=? AND status='completed'",[$tenant,$id]),'missed'=>(int)scalar("SELECT COUNT(*) FROM appointments WHERE tenant_id=? AND patient_id=? AND status='missed'",[$tenant,$id])];
            require_once __DIR__.'/Finance.php'; $invoices=invoiceRows($id); $summary['pending_cents']=array_sum(array_column($invoices,'balance_cents')); $summary['financial_status']=in_array('overdue',array_column($invoices,'financial_status'),true)?'overdue':($summary['pending_cents']>0?'pending':'paid');
            return ['patient'=>$patient,'summary'=>$summary];
        }
        $d=body(); $values=patientData($d); $version=integer($d['version']??0);
        return tx($c['tenant_id'],function() use($id,$values,$version,$c){
            $current=owned('patients',$id); if ((int)$current['version']!==$version) fail(409,'Este cadastro mudou. Recarregue antes de salvar.','stale_version');
            $sets=implode(',',array_map(fn($key)=>"$key=?",array_keys($values)));
            query("UPDATE patients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($values),[now(),$c['tenant_id'],$id])); audit('patient.updated','patient',$id,['fields'=>array_keys($values)]); return ['id'=>$id,'version'=>$version+1];
        });
    }
    fail(404,'Operação não encontrada.');
}
