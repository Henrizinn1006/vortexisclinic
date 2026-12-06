<?php
declare(strict_types=1);
// Referência administrativa de pacientes: só o necessário para agenda, recepção e cobrança.
// Sem diagnóstico, evolução, arquivos clínicos ou motivo sensível de consulta.
namespace VC\MG;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

function patientInput(array $c,array $d): array {
    $ins=idOrNull($d['insurer_id']??null); if ($ins) owned($c,'mg_insurers',$ins,'Convênio');
    $email=strtolower(text($d,'email',0,254)); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.','validation',['email'=>'Inválido.']);
    $doc=preg_replace('/\D/','',(string)($d['document']??'')); if ($doc!=='' && strlen($doc)!==11) fail(422,'CPF deve ter 11 dígitos.','validation',['document'=>'Inválido.']);
    $birth=dateValue($d['birth_date']??null,true); if ($birth && $birth>today($c)) fail(422,'Data de nascimento no futuro.');
    return ['name'=>text($d,'name',2,160),'birth_date'=>$birth,'phone'=>text($d,'phone',0,40),'email'=>$email,'document'=>$doc,'insurer_id'=>$ins,'insurer_card'=>$ins?text($d,'insurer_card',0,40):'',
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum'])];
}
/** CPF aparece mascarado em listas; completo só para quem cadastra. */
function maskDoc(string $d): string { return $d===''?'':'***.'.substr($d,3,3).'.***-'.substr($d,-2); }

function patientsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='patients' && $method==='GET') {
        if (!can($c,'patients.read') && !can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        $q=trim((string)($_GET['q']??'')); [$p,$per,$off]=page($_GET,25); $where='p.tenant_id=?'; $args=[$t];
        $where.=($_GET['status']??'active')==='archived'?" AND p.status='archived'":" AND p.status='active'";
        if ($q!=='') { $digits=preg_replace('/\D/','',$q); $where.=' AND (p.name LIKE ? OR p.email LIKE ?'.($digits!==''?' OR p.phone LIKE ? OR p.document=?':'').')'; array_push($args,"%$q%","%$q%"); if ($digits!=='') array_push($args,"%$digits%",$digits); }
        $total=(int)scalar("SELECT COUNT(*) FROM mg_patients p WHERE $where",$args);
        $items=rows("SELECT p.id,p.name,p.birth_date,p.phone,p.email,p.document,p.insurer_id,i.name insurer_name,p.status FROM mg_patients p LEFT JOIN mg_insurers i ON i.tenant_id=p.tenant_id AND i.id=p.insurer_id WHERE $where ORDER BY p.name LIMIT $per OFFSET $off",$args);
        $full=can($c,'patients.write'); foreach ($items as &$i) if (!$full) $i['document']=maskDoc($i['document']);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='patients' && $method==='POST') {
        if (!can($c,'patients.write')) fail(403,'Sem permissão.','forbidden'); $d=body(); $v=patientInput($c,$d);
        return write($c,function() use($c,$t,$v,$d) {
            // Duplicidade por CPF bloqueia; por nome+nascimento pede confirmação explícita.
            if ($v['document']!=='' && ($x=scalar('SELECT id FROM mg_patients WHERE tenant_id=? AND document=?',[$t,$v['document']]))) fail(409,'Já existe paciente com este CPF.','duplicate',['existing_id'=>(int)$x]);
            if (!flag($d,'confirm_duplicate') && $v['birth_date'] && scalar('SELECT 1 FROM mg_patients WHERE tenant_id=? AND name=? AND birth_date=?',[$t,$v['name'],$v['birth_date']])) fail(409,'Há um paciente com mesmo nome e nascimento. Confirme para cadastrar mesmo assim.','possible_duplicate');
            $id=insert('mg_patients',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'patient.created','mg_patient',$id); return ['id'=>$id];
        });
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='GET') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $p=owned($c,'mg_patients',$m[1],'Paciente'); if (!can($c,'patients.write')) $p['document']=maskDoc($p['document']);
        [$w,$a]=unitScope($c,'a.unit_id');
        $appts=rows("SELECT a.id,a.uid,a.start_at,a.status,u.name unit_name,s.name service_name,us.name professional_name FROM mg_appointments a JOIN mg_units u ON u.tenant_id=a.tenant_id AND u.id=a.unit_id LEFT JOIN mg_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id JOIN users us ON us.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? AND $w ORDER BY a.start_at DESC LIMIT 50",array_merge([$t,$p['id']],$a));
        $fin=can($c,'finance.read')?['open'=>dec((int)round((float)scalar("SELECT COALESCE(SUM(e.amount-(SELECT COALESCE(SUM(x.amount),0) FROM mg_payment_allocations x WHERE x.tenant_id=e.tenant_id AND x.entry_id=e.id)),0)*100 FROM mg_billing_entries e WHERE e.tenant_id=? AND e.patient_id=? AND e.status IN ('open','partial')",[$t,$p['id']])))]:null;
        return ['patient'=>$p,'appointments'=>$appts,'finance'=>$fin,'packages'=>can($c,'finance.read')||can($c,'schedule.write')?rows("SELECT k.id,pl.name,k.sessions,k.used,k.expires_on,k.status FROM mg_packages k JOIN mg_package_plans pl ON pl.tenant_id=k.tenant_id AND pl.id=k.plan_id WHERE k.tenant_id=? AND k.patient_id=? ORDER BY k.id DESC",[$t,$p['id']]):[]];
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write')) fail(403,'Sem permissão.','forbidden'); $d=body(); $v=patientInput($c,$d);
        return write($c,function() use($c,$t,$m,$v,$d) {
            $o=lockOwned($c,'mg_patients',(int)$m[1],'Paciente'); if ((int)($d['version']??0)!==(int)$o['version']) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue.','version_conflict');
            if ($v['document']!=='' && scalar('SELECT 1 FROM mg_patients WHERE tenant_id=? AND document=? AND id<>?',[$t,$v['document'],$o['id']])) fail(409,'Já existe paciente com este CPF.','duplicate');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v))); query("UPDATE mg_patients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$o['id']]));
            trail($c,'patient.updated','mg_patient',(int)$o['id'],['fields'=>array_keys(array_diff_assoc(array_map('strval',$v),array_map('strval',array_intersect_key($o,$v))))]); return ['version'=>(int)$o['version']+1];
        });
    }
    if (preg_match('#^patients/(\d+)/(archive|restore)$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $p=lockOwned($c,'mg_patients',(int)$m[1],'Paciente'); query('UPDATE mg_patients SET status=?,version=version+1 WHERE tenant_id=? AND id=?',[$m[2]==='archive'?'archived':'active',$t,$p['id']]); trail($c,'patient.'.$m[2].'d','mg_patient',(int)$p['id']); return ['status'=>$m[2]==='archive'?'archived':'active']; });
    }
    fail(404,'Operação não encontrada.');
}
