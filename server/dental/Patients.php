<?php
declare(strict_types=1);
// Pacientes do Dental: cadastro mínimo, convênio opcional, busca paginada, arquivamento, histórico, resumo e consentimentos.
namespace VC\DT;

require_once __DIR__.'/Domain.php';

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
    return ['name'=>text($d,'name',2,160),'phone'=>$phone,'email'=>$email,'birth_date'=>$birth,'cpf'=>cpfValue(text($d,'cpf',0,14)),
        'guardian_name'=>text($d,'guardian_name',0,160),'guardian_contact'=>text($d,'guardian_contact',0,160),'referral'=>text($d,'referral',0,300),
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum']),'notes'=>text($d,'notes',0,4000),
        'insurer_id'=>($ins=idOrNull($d['insurer_id']??null))?(int)owned($c,'dt_insurers',$ins,'Convênio')['id']:null,'insurance_card'=>text($d,'insurance_card',0,40)];
}
const CONSENT_KINDS=['whatsapp','data_processing','image_use','portal'];
/** Possíveis duplicidades no mesmo ambiente: mesmo CPF, e-mail, telefone ou nome com mesma data de nascimento. Nunca consulta outros tenants. */
function duplicates(array $c,array $v,int $except=0): array {
    $cond=[]; $args=[$c['tenant_id'],$except];
    if ($v['cpf']!=='') { $cond[]='cpf=?'; $args[]=$v['cpf']; }
    if ($v['email']!=='') { $cond[]='email=?'; $args[]=$v['email']; }
    $digits=preg_replace('/\D/','',$v['phone']); if (strlen($digits)>=8) { $cond[]="REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'(',''),')','')=?"; $args[]=$digits; }
    if ($v['birth_date']) { $cond[]='(name=? AND birth_date=?)'; array_push($args,$v['name'],$v['birth_date']); }
    if (!$cond) return [];
    return rows('SELECT id,name,status FROM dt_patients WHERE tenant_id=? AND id<>? AND ('.implode(' OR ',$cond).') LIMIT 5',$args);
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
        $total=(int)scalar("SELECT COUNT(*) FROM dt_patients pt WHERE $where",$args);
        $items=rows("SELECT pt.id,pt.name,pt.phone,pt.email,pt.status,pt.birth_date,(SELECT name FROM dt_insurers i WHERE i.tenant_id=pt.tenant_id AND i.id=pt.insurer_id) insurer_name,
            (SELECT MAX(a.start_at) FROM dt_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.status='completed') last_visit,
            (SELECT MIN(a.start_at) FROM dt_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.start_at>=UTC_TIMESTAMP() AND a.status IN ('scheduled','confirmed')) next_visit,
            (SELECT COUNT(*) FROM dt_care_team ct WHERE ct.tenant_id=pt.tenant_id AND ct.patient_id=pt.id AND ct.professional_id=".(int)$c['id'].") in_my_care
            FROM dt_patients pt WHERE $where ORDER BY pt.name LIMIT $per OFFSET $off",$args);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='patients' && $method==='POST') {
        $c=permit('patients.write'); $v=patientInput($c,body());
        return write($c,function() use($c,$t,$v) { $id=insert('dt_patients',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); if ($c['is_professional']) addCareTeam($c,$id,$c['id']); trail($c,'patient.created','dt_patient',$id); return ['id'=>$id,'possible_duplicates'=>duplicates($c,$v,$id)]; });
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $p=owned($c,'dt_patients',$m[1],'Paciente'); $id=(int)$p['id'];
        $s=['completed'=>(int)scalar("SELECT COUNT(*) FROM dt_appointments WHERE tenant_id=? AND patient_id=? AND status='completed'",[$t,$id]),
            'no_show'=>(int)scalar("SELECT COUNT(*) FROM dt_appointments WHERE tenant_id=? AND patient_id=? AND status='no_show'",[$t,$id]),
            'next'=>row("SELECT a.id,a.start_at,md.name service_name FROM dt_appointments a LEFT JOIN dt_procedures md ON md.tenant_id=a.tenant_id AND md.id=a.service_id WHERE a.tenant_id=? AND a.patient_id=? AND a.start_at>=? AND a.status IN ('scheduled','confirmed') ORDER BY a.start_at LIMIT 1",[$t,$id,now()]),
            'last'=>row("SELECT a.id,a.start_at FROM dt_appointments a WHERE a.tenant_id=? AND a.patient_id=? AND a.status='completed' ORDER BY a.start_at DESC LIMIT 1",[$t,$id]),
            'open_plans'=>can($c,'treatment.read')?(int)scalar("SELECT COUNT(*) FROM dt_treatment_plans WHERE tenant_id=? AND patient_id=? AND status IN ('presented','accepted','in_progress')",[$t,$id]):null];
        if (can($c,'finance.read')) $s['open_cents']=(int)array_sum(array_map(fn($r)=>max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])),rows('SELECT r.amount,r.discount,(SELECT COALESCE(SUM(p.amount),0) FROM dt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM dt_receivables r WHERE r.tenant_id=? AND r.patient_id=? AND r.canceled_at IS NULL',[$t,$id])));
        $clinical=false; try { clinicalAccess($c,$id); $clinical=true; } catch (\VC\ApiError) {}
        $team=rows('SELECT u.id,u.name FROM dt_care_team ct JOIN users u ON u.id=ct.professional_id WHERE ct.tenant_id=? AND ct.patient_id=? ORDER BY u.name',[$t,$id]);
        return ['patient'=>$p,'summary'=>$s,'clinical_access'=>$clinical,'care_team'=>$team,'alerts'=>$clinical?patientAlerts($c,$id):null,
            'insurer'=>$p['insurer_id']?row('SELECT id,name FROM dt_insurers WHERE tenant_id=? AND id=?',[$t,$p['insurer_id']]):null,
            'consents'=>rows('SELECT kind,granted,granted_at FROM dt_consents WHERE tenant_id=? AND patient_id=? AND revoked_at IS NULL ORDER BY id DESC',[$t,$id])];
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d); $version=integer($d['version']??0);
        return write($c,function() use($c,$t,$m,$v,$version) {
            $old=lockOwned($c,'dt_patients',(int)$m[1],'Paciente'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE dt_patients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$old['id']]));
            trail($c,'patient.updated','dt_patient',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/(archive|restore)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write');
        return write($c,function() use($c,$t,$m) {
            $old=lockOwned($c,'dt_patients',(int)$m[1],'Paciente'); $status=$m[2]==='archive'?'archived':'active';
            if ($status==='archived' && scalar("SELECT 1 FROM dt_appointments WHERE tenant_id=? AND patient_id=? AND start_at>=? AND status IN ('scheduled','confirmed') LIMIT 1",[$t,$old['id'],now()])) fail(409,'Cancele ou conclua os horários futuros antes de arquivar.');
            query('UPDATE dt_patients SET status=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[$status,now(),$t,$old['id']]);
            trail($c,'patient.'.$m[2].'d','dt_patient',(int)$old['id']); return ['status'=>$status];
        });
    }
    if (preg_match('#^patients/(\d+)/history$#',$route,$m) && $method==='GET') {
        if (!can($c,'patients.read') || !can($c,'schedule.read')) fail(403,'Você não tem permissão para esta operação.','forbidden'); $p=owned($c,'dt_patients',$m[1],'Paciente');
        return ['items'=>rows("SELECT a.id,a.start_at,a.end_at,a.status,a.price,a.notes,md.name service_name,u.name professional_name,(SELECT r.id FROM dt_records r WHERE r.tenant_id=a.tenant_id AND r.appointment_id=a.id LIMIT 1) record_id,a.purpose FROM dt_appointments a LEFT JOIN dt_procedures md ON md.tenant_id=a.tenant_id AND md.id=a.service_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.start_at DESC LIMIT 300",[$t,$p['id']])];
    }
    if ($route==='patients/duplicates' && $method==='POST') { $c=permit('patients.read'); $d=body(); return ['items'=>duplicates($c,['name'=>text($d,'name',0,160),'cpf'=>cpfValue(text($d,'cpf',0,14)),'email'=>strtolower(text($d,'email',0,254)),'phone'=>text($d,'phone',0,30),'birth_date'=>dateValue($d['birth_date']??null,true)],integer($d['except']??0,0))]; }
    // Equipe de cuidado: definida pelo gestor (administrativo) ou automaticamente ao agendar. Somente dentistas e auxiliares autorizados.
    if (preg_match('#^patients/(\d+)/care-team$#',$route,$m) && $method==='POST') {
        $c=permit('team.manage'); $d=body(); $p=owned($c,'dt_patients',$m[1],'Paciente'); $pro=assertCareMember($c,$d['professional_id']??0); $op=choice($d['op']??'add',['add','remove']);
        return write($c,function() use($c,$t,$p,$pro,$op) {
            if ($op==='add') addCareTeam($c,(int)$p['id'],$pro); else query('DELETE FROM dt_care_team WHERE tenant_id=? AND patient_id=? AND professional_id=?',[$t,$p['id'],$pro]);
            trail($c,'care_team.'.$op,'dt_patient',(int)$p['id'],['professional_id'=>$pro]); return ['ok'=>true];
        });
    }
    // Consentimentos (contato, tratamento de dados, uso de imagem e portal).
    if ($route==='consents' && $method==='GET') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $p=(int)owned($c,'dt_patients',$_GET['patient_id']??0,'Paciente')['id'];
        return ['items'=>rows('SELECT k.id,k.kind,k.granted,k.notes,k.granted_at,k.revoked_at,u.name recorded_by_name FROM dt_consents k JOIN users u ON u.id=k.recorded_by WHERE k.tenant_id=? AND k.patient_id=? ORDER BY k.id DESC',[$t,$p])];
    }
    if ($route==='consents' && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',CONSENT_KINDS); $p=(int)owned($c,'dt_patients',$d['patient_id']??0,'Paciente')['id']; $granted=flag($d,'granted'); $notes=text($d,'notes',0,500);
        return write($c,function() use($c,$t,$p,$kind,$granted,$notes) {
            query('UPDATE dt_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND patient_id=? AND kind=? AND revoked_at IS NULL',[now(),$c['id'],$t,$p,$kind]);
            $id=insert('dt_consents',['tenant_id'=>$t,'patient_id'=>$p,'kind'=>$kind,'granted'=>$granted?1:0,'notes'=>$notes,'recorded_by'=>$c['id'],'granted_at'=>now()]);
            trail($c,'consent.recorded','dt_consent',$id,['kind'=>$kind,'granted'=>$granted]); return ['id'=>$id];
        });
    }
    if (preg_match('#^consents/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'dt_consents',(int)$m[1],'Consentimento'); if (!$k['revoked_at']) query('UPDATE dt_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$k['id']]); trail($c,'consent.revoked','dt_consent',(int)$k['id'],['kind'=>$k['kind']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
