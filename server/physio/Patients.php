<?php
declare(strict_types=1);
// Pacientes: cadastro mínimo, busca paginada, arquivamento, histórico, resumo e consentimentos.
namespace VC\PH;

use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue};

function cpfValue(string $cpf): string {
    if ($cpf==='') return '';
    $d=preg_replace('/\D/','',$cpf);
    if (strlen($d)!==11 || preg_match('/^(\d)\1{10}$/',$d)) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']);
    for ($t=9;$t<11;$t++) { $s=0; for ($i=0;$i<$t;$i++) $s+=(int)$d[$i]*($t+1-$i); if ((int)$d[$t]!==((10*$s)%11)%10) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']); }
    return substr($d,0,3).'.'.substr($d,3,3).'.'.substr($d,6,3).'-'.substr($d,9,2);
}
function patientInput(array $c,array $d): array {
    $email=strtolower(text($d,'email',0,254)); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.','validation',['email'=>'Confira o e-mail.']);
    $phone=text($d,'phone',0,30); if ($phone!=='' && !preg_match('/^[\d\s()+.-]{8,30}$/D',$phone)) fail(422,'Telefone inválido.','validation',['phone'=>'Use apenas números, espaços e sinais.']);
    $birth=dateValue($d['birth_date']??null,true); if ($birth && $birth>gmdate('Y-m-d')) fail(422,'A data de nascimento não pode estar no futuro.');
    $insurer=idOrNull($d['insurer_id']??null); if ($insurer) owned($c,'ph_insurers',$insurer,'Convênio');
    return ['name'=>text($d,'name',2,160),'phone'=>$phone,'email'=>$email,'birth_date'=>$birth,'cpf'=>cpfValue(text($d,'cpf',0,14)),
        'guardian_name'=>text($d,'guardian_name',0,160),'guardian_contact'=>text($d,'guardian_contact',0,160),'referral'=>text($d,'referral',0,300),
        'insurer_id'=>$insurer,'insurance_card'=>$insurer?text($d,'insurance_card',0,40):'',
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum']),'notes'=>text($d,'notes',0,4000)];
}
function patientsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='patients' && $method==='GET') {
        $c=permit('patients.read'); [$p,$per,$off]=page($_GET);
        $q=text($_GET,'q',0,100); $status=text($_GET,'status',0,20); if ($status!=='') choice($status,['active','archived']);
        $where='pt.tenant_id=?'; $args=[$t];
        if ($q!=='') {
            $digits=preg_replace('/\D/','',$q); $where.=' AND (pt.name LIKE ? OR pt.email LIKE ?'; array_push($args,'%'.$q.'%','%'.$q.'%');
            if ($digits!=='') { $where.=" OR REPLACE(REPLACE(REPLACE(REPLACE(pt.phone,' ',''),'-',''),'(',''),')','') LIKE ? OR REPLACE(REPLACE(pt.cpf,'.',''),'-','') LIKE ?"; array_push($args,'%'.$digits.'%',$digits.'%'); }
            $where.=')';
        }
        if ($status!=='') { $where.=' AND pt.status=?'; $args[]=$status; }
        $total=(int)scalar("SELECT COUNT(*) FROM ph_patients pt WHERE $where",$args);
        $items=rows("SELECT pt.id,pt.name,pt.phone,pt.email,pt.status,pt.birth_date,i.name insurer_name,
            (SELECT MAX(a.start_at) FROM ph_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.status='completed') last_visit,
            (SELECT MIN(a.start_at) FROM ph_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.start_at>=UTC_TIMESTAMP() AND a.status IN ('scheduled','confirmed')) next_visit,
            (SELECT COUNT(*) FROM ph_treatment_plans tp WHERE tp.tenant_id=pt.tenant_id AND tp.patient_id=pt.id AND tp.status='active') active_plans
            FROM ph_patients pt LEFT JOIN ph_insurers i ON i.tenant_id=pt.tenant_id AND i.id=pt.insurer_id WHERE $where ORDER BY pt.name LIMIT $per OFFSET $off",$args);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='patients' && $method==='POST') {
        $c=permit('patients.write'); $v=patientInput($c,body());
        return write($c,function() use($c,$t,$v) { $id=insert('ph_patients',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'patient.created','ph_patient',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $p=owned($c,'ph_patients',$m[1],'Paciente'); $id=(int)$p['id'];
        $p['insurer_name']=$p['insurer_id']?scalar('SELECT name FROM ph_insurers WHERE tenant_id=? AND id=?',[$t,$p['insurer_id']]):null;
        $s=['completed'=>(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND patient_id=? AND status='completed'",[$t,$id]),
            'no_show'=>(int)scalar("SELECT COUNT(*) FROM ph_appointments WHERE tenant_id=? AND patient_id=? AND status='no_show'",[$t,$id]),
            'next'=>row("SELECT a.id,a.start_at,md.name modality_name FROM ph_appointments a LEFT JOIN ph_modalities md ON md.tenant_id=a.tenant_id AND md.id=a.modality_id WHERE a.tenant_id=? AND a.patient_id=? AND a.start_at>=? AND a.status IN ('scheduled','confirmed') ORDER BY a.start_at LIMIT 1",[$t,$id,now()]),
            'last'=>row("SELECT a.id,a.start_at FROM ph_appointments a WHERE a.tenant_id=? AND a.patient_id=? AND a.status='completed' ORDER BY a.start_at DESC LIMIT 1",[$t,$id]),
            'active_packages'=>(int)scalar("SELECT COUNT(*) FROM ph_patient_packages WHERE tenant_id=? AND patient_id=? AND status='active'",[$t,$id]),
            'active_authorizations'=>(int)scalar("SELECT COUNT(*) FROM ph_authorizations WHERE tenant_id=? AND patient_id=? AND status='active'",[$t,$id])];
        if (can($c,'finance.read')) $s['open_cents']=(int)array_sum(array_map(fn($r)=>max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])),rows('SELECT r.amount,r.discount,(SELECT COALESCE(SUM(p.amount),0) FROM ph_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM ph_receivables r WHERE r.tenant_id=? AND r.patient_id=? AND r.canceled_at IS NULL',[$t,$id])));
        $clinical=false; try { clinicalAccess($c,$id); $clinical=true; } catch (\VC\ApiError) {}
        // Plano ativo: apenas título, estado e contagem (sem conteúdo clínico) para quem não tem acesso ao prontuário.
        $plans=rows("SELECT id,title,status,planned_sessions,reassessment_on,(SELECT COUNT(*) FROM ph_sessions s WHERE s.tenant_id=tp.tenant_id AND s.plan_id=tp.id AND s.status='final') done_sessions FROM ph_treatment_plans tp WHERE tp.tenant_id=? AND tp.patient_id=? AND tp.status IN ('active','suspended') ORDER BY tp.id DESC",[$t,$id]);
        return ['patient'=>$p,'summary'=>$s,'clinical_access'=>$clinical,'plans'=>$clinical?$plans:array_map(fn($x)=>['status'=>$x['status']],$plans),
            'consents'=>rows('SELECT kind,granted,granted_at FROM ph_consents WHERE tenant_id=? AND patient_id=? AND revoked_at IS NULL ORDER BY id DESC',[$t,$id])];
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d); $version=integer($d['version']??0);
        return write($c,function() use($c,$t,$m,$v,$version) {
            $old=lockOwned($c,'ph_patients',(int)$m[1],'Paciente'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE ph_patients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$old['id']]));
            trail($c,'patient.updated','ph_patient',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/(archive|restore)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write');
        return write($c,function() use($c,$t,$m) {
            $old=lockOwned($c,'ph_patients',(int)$m[1],'Paciente'); $status=$m[2]==='archive'?'archived':'active';
            if ($status==='archived' && scalar("SELECT 1 FROM ph_appointments WHERE tenant_id=? AND patient_id=? AND start_at>=? AND status IN ('scheduled','confirmed') LIMIT 1",[$t,$old['id'],now()])) fail(409,'Cancele ou conclua as sessões futuras antes de arquivar.');
            query('UPDATE ph_patients SET status=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[$status,now(),$t,$old['id']]);
            trail($c,'patient.'.$m[2].'d','ph_patient',(int)$old['id']); return ['status'=>$status];
        });
    }
    if (preg_match('#^patients/(\d+)/history$#',$route,$m) && $method==='GET') {
        if (!can($c,'patients.read') || !can($c,'schedule.read')) fail(403,'Você não tem permissão para esta operação.','forbidden'); $p=owned($c,'ph_patients',$m[1],'Paciente');
        return ['items'=>rows("SELECT a.id,a.start_at,a.end_at,a.status,a.price,a.notes,md.name modality_name,u.name professional_name,(SELECT s.id FROM ph_sessions s WHERE s.tenant_id=a.tenant_id AND s.appointment_id=a.id) session_id FROM ph_appointments a LEFT JOIN ph_modalities md ON md.tenant_id=a.tenant_id AND md.id=a.modality_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.start_at DESC LIMIT 300",[$t,$p['id']])];
    }
    // Consentimentos (contato, tratamento de dados, uso de imagem, compartilhamento do programa domiciliar).
    if ($route==='consents' && $method==='GET') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $p=(int)owned($c,'ph_patients',$_GET['patient_id']??0,'Paciente')['id'];
        return ['items'=>rows('SELECT k.id,k.kind,k.granted,k.notes,k.granted_at,k.revoked_at,u.name recorded_by_name FROM ph_consents k JOIN users u ON u.id=k.recorded_by WHERE k.tenant_id=? AND k.patient_id=? ORDER BY k.id DESC',[$t,$p])];
    }
    if ($route==='consents' && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',['whatsapp','data_processing','image_use','home_program_share']); $p=(int)owned($c,'ph_patients',$d['patient_id']??0,'Paciente')['id']; $granted=flag($d,'granted'); $notes=text($d,'notes',0,500);
        return write($c,function() use($c,$t,$p,$kind,$granted,$notes) {
            query('UPDATE ph_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND patient_id=? AND kind=? AND revoked_at IS NULL',[now(),$c['id'],$t,$p,$kind]);
            $id=insert('ph_consents',['tenant_id'=>$t,'patient_id'=>$p,'kind'=>$kind,'granted'=>$granted?1:0,'notes'=>$notes,'recorded_by'=>$c['id'],'granted_at'=>now()]);
            trail($c,'consent.recorded','ph_consent',$id,['kind'=>$kind,'granted'=>$granted]); return ['id'=>$id];
        });
    }
    if (preg_match('#^consents/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'ph_consents',(int)$m[1],'Consentimento'); if (!$k['revoked_at']) query('UPDATE ph_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$k['id']]); trail($c,'consent.revoked','ph_consent',(int)$k['id'],['kind'=>$k['kind']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
