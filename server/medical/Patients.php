<?php
declare(strict_types=1);
// Pacientes: cadastro administrativo (separado do clínico), busca paginada, arquivamento, duplicidades, fusão autorizada e auditada, responsáveis e consentimentos.
namespace VC\MD;

require_once __DIR__.'/Domain.php';

use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue,encrypt,decrypt};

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
        'emergency_contact'=>text($d,'emergency_contact',0,250),'social_name'=>text($d,'social_name',0,160),'accessibility_needs'=>text($d,'accessibility_needs',0,500),
        'insurer_id'=>($ins=idOrNull($d['insurer_id']??null))?(int)owned($c,'md_insurers',$ins,'Convênio')['id']:null,'insurer_card'=>$ins?text($d,'insurer_card',0,40):'',
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum']),'notes'=>text($d,'notes',0,4000)];
}
const CONSENT_KINDS=['whatsapp','data_processing','image_use','portal','external_sharing','telehealth'];
/** Endereço do paciente: cifrado, lido só por quem cadastra ou atende, sob demanda e com auditoria. */
function addressPurpose(int $t,int $id): string { return "$t:md_patient_address:$id"; }
function canSeeAddress(array $c,int $patient): bool { return can($c,'patients.write') || ($c['is_professional'] && can($c,'clinical.read') && inCareTeam($c,$patient)); }
/** Escopos que um responsável pode receber. Revogação ou fim da vigência encerra o acesso na hora. */
const GUARDIAN_SCOPES=['schedule'=>'Consultas agendadas','documents'=>'Documentos liberados','returns'=>'Pedidos de retorno','financial'=>'Financeiro'];
function guardianLinks(array $c,int $patient): array {
    $rows=rows('SELECT pg.*,g.name,g.phone,g.email,g.cpf FROM md_patient_guardians pg JOIN md_guardians g ON g.tenant_id=pg.tenant_id AND g.id=pg.guardian_id WHERE pg.tenant_id=? AND pg.patient_id=? ORDER BY pg.revoked_at IS NOT NULL,g.name',[$c['tenant_id'],$patient]);
    $today=today($c); foreach ($rows as &$r) { $r['scope']=json_decode($r['scope_json'],true)?:[]; $r['active']=!$r['revoked_at'] && $r['valid_from']<=$today && (!$r['valid_until'] || $r['valid_until']>=$today); }
    return $rows;
}
/** Vínculo ativo de um responsável com o paciente, dentro do escopo pedido. */
function guardianActive(array $c,int $patient,int $guardian,?string $scope=null): ?array {
    foreach (guardianLinks($c,$patient) as $l) if ((int)$l['guardian_id']===$guardian && $l['active'] && ($scope===null || in_array($scope,$l['scope'],true))) return $l;
    return null;
}
/** Possíveis duplicidades no mesmo ambiente: mesmo CPF, e-mail, telefone ou nome com mesma data de nascimento. Nunca consulta outros tenants. */
function duplicates(array $c,array $v,int $except=0): array {
    $cond=[]; $args=[$c['tenant_id'],$except];
    if ($v['cpf']!=='') { $cond[]='cpf=?'; $args[]=$v['cpf']; }
    if ($v['email']!=='') { $cond[]='email=?'; $args[]=$v['email']; }
    $digits=preg_replace('/\D/','',$v['phone']); if (strlen($digits)>=8) { $cond[]="REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'(',''),')','')=?"; $args[]=$digits; }
    if ($v['birth_date']) { $cond[]='(name=? AND birth_date=?)'; array_push($args,$v['name'],$v['birth_date']); }
    if (!$cond) return [];
    return rows('SELECT id,name,status FROM md_patients WHERE tenant_id=? AND id<>? AND ('.implode(' OR ',$cond).') LIMIT 5',$args);
}
function patientsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if ($route==='patients' && $method==='GET') {
        $c=permit('patients.read'); [$p,$per,$off]=page($_GET);
        $q=text($_GET,'q',0,100); $status=text($_GET,'status',0,20); if ($status!=='') choice($status,['active','archived','merged']);
        $where='pt.tenant_id=?'; $args=[$t];
        if ($q!=='') {
            $digits=preg_replace('/\D/','',$q); $where.=' AND (pt.name LIKE ? OR pt.email LIKE ?'; array_push($args,'%'.$q.'%','%'.$q.'%');
            if ($digits!=='') { $where.=" OR REPLACE(REPLACE(REPLACE(REPLACE(pt.phone,' ',''),'-',''),'(',''),')','') LIKE ? OR REPLACE(REPLACE(pt.cpf,'.',''),'-','') LIKE ?"; array_push($args,'%'.$digits.'%',$digits.'%'); }
            $where.=')';
        }
        if ($status!=='') { $where.=' AND pt.status=?'; $args[]=$status; } else $where.=" AND pt.status<>'merged'";
        $total=(int)scalar("SELECT COUNT(*) FROM md_patients pt WHERE $where",$args);
        $items=rows("SELECT pt.id,pt.name,pt.phone,pt.email,pt.status,pt.birth_date,
            (SELECT MAX(a.start_at) FROM md_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.status='completed') last_visit,
            (SELECT MIN(a.start_at) FROM md_appointments a WHERE a.tenant_id=pt.tenant_id AND a.patient_id=pt.id AND a.start_at>=UTC_TIMESTAMP() AND a.status IN ('scheduled','confirmed')) next_visit,
            (SELECT COUNT(*) FROM md_care_team ct WHERE ct.tenant_id=pt.tenant_id AND ct.patient_id=pt.id AND ct.professional_id=".(int)$c['id'].") in_my_care
            FROM md_patients pt WHERE $where ORDER BY pt.name LIMIT $per OFFSET $off",$args);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='patients' && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d); $addr=text($d,'address',0,400);
        return write($c,function() use($c,$t,$v,$addr) { $id=insert('md_patients',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); if ($addr!=='') query('UPDATE md_patients SET encrypted_address=? WHERE tenant_id=? AND id=?',[encrypt($addr,addressPurpose($t,$id)),$t,$id]); if ($c['is_professional']) addCareTeam($c,$id,$c['id']); trail($c,'patient.created','md_patient',$id); return ['id'=>$id,'possible_duplicates'=>duplicates($c,$v,$id)]; });
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $p=owned($c,'md_patients',$m[1],'Paciente'); $id=(int)$p['id'];
        $s=['completed'=>(int)scalar("SELECT COUNT(*) FROM md_appointments WHERE tenant_id=? AND patient_id=? AND status='completed'",[$t,$id]),
            'no_show'=>(int)scalar("SELECT COUNT(*) FROM md_appointments WHERE tenant_id=? AND patient_id=? AND status='no_show'",[$t,$id]),
            'next'=>row("SELECT a.id,a.start_at,md.name service_name FROM md_appointments a LEFT JOIN md_services md ON md.tenant_id=a.tenant_id AND md.id=a.service_id WHERE a.tenant_id=? AND a.patient_id=? AND a.start_at>=? AND a.status IN ('scheduled','confirmed') ORDER BY a.start_at LIMIT 1",[$t,$id,now()]),
            'last'=>row("SELECT a.id,a.start_at FROM md_appointments a WHERE a.tenant_id=? AND a.patient_id=? AND a.status='completed' ORDER BY a.start_at DESC LIMIT 1",[$t,$id]),
            'active_packages'=>(int)scalar("SELECT COUNT(*) FROM md_patient_packages WHERE tenant_id=? AND patient_id=? AND status='active'",[$t,$id]),
            'sessions_left'=>(int)scalar("SELECT COALESCE(SUM(total_sessions-used_sessions),0) FROM md_patient_packages WHERE tenant_id=? AND patient_id=? AND status='active'",[$t,$id])];
        if (can($c,'finance.read')) $s['open_cents']=(int)array_sum(array_map(fn($r)=>max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])),rows('SELECT r.amount,r.discount,(SELECT COALESCE(SUM(p.amount),0) FROM md_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM md_receivables r WHERE r.tenant_id=? AND r.patient_id=? AND r.canceled_at IS NULL',[$t,$id])));
        $clinical=false; try { clinicalAccess($c,$id); $clinical=true; } catch (\VC\ApiError) {}
        $team=rows('SELECT u.id,u.name FROM md_care_team ct JOIN users u ON u.id=ct.professional_id WHERE ct.tenant_id=? AND ct.patient_id=? ORDER BY u.name',[$t,$id]);
        $p['insurer_name']=$p['insurer_id']?scalar('SELECT name FROM md_insurers WHERE tenant_id=? AND id=?',[$t,$p['insurer_id']]):null;
        return ['patient'=>['has_address'=>$p['encrypted_address']!==null]+array_diff_key($p,['encrypted_address'=>1]),'can_see_address'=>canSeeAddress($c,$id),'summary'=>$s,'clinical_access'=>$clinical,'care_team'=>$team,'alerts'=>$clinical?patientAlerts($c,$id):null,
            'guardians'=>array_map(fn($g)=>array_intersect_key($g,array_flip(['id','guardian_id','name','phone','email','relation','is_legal','is_financial','is_caregiver','scope','valid_from','valid_until','revoked_at','active'])),guardianLinks($c,$id)),'insurer_name'=>$p['insurer_id']?scalar('SELECT name FROM md_insurers WHERE tenant_id=? AND id=?',[$t,$p['insurer_id']]):null,'merged_into'=>$p['merged_into_id']?(int)$p['merged_into_id']:null,'scopes'=>GUARDIAN_SCOPES,'consent_kinds'=>CONSENT_KINDS,
            'consents'=>rows('SELECT kind,granted,granted_at FROM md_consents WHERE tenant_id=? AND patient_id=? AND revoked_at IS NULL ORDER BY id DESC',[$t,$id])];
    }
    if (preg_match('#^patients/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d); $version=integer($d['version']??0); $addr=array_key_exists('address',$d)?text($d,'address',0,400):null;
        return write($c,function() use($c,$t,$m,$v,$version,$addr) {
            $old=lockOwned($c,'md_patients',(int)$m[1],'Paciente'); if ($old['status']==='merged') fail(422,'Cadastro fundido: edite o cadastro de destino.'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            $sets=implode(',',array_map(fn($k)=>"$k=?",array_keys($v)));
            query("UPDATE md_patients SET $sets,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",array_merge(array_values($v),[now(),$t,$old['id']]));
            if ($addr!==null) { query('UPDATE md_patients SET encrypted_address=? WHERE tenant_id=? AND id=?',[$addr===''?null:encrypt($addr,addressPurpose($t,(int)$old['id'])),$t,$old['id']]); trail($c,'patient.address_updated','md_patient',(int)$old['id']); }
            trail($c,'patient.updated','md_patient',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    if (preg_match('#^patients/(\d+)/(archive|restore)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write');
        return write($c,function() use($c,$t,$m) {
            $old=lockOwned($c,'md_patients',(int)$m[1],'Paciente'); $status=$m[2]==='archive'?'archived':'active';
            if ($status==='archived' && scalar("SELECT 1 FROM md_appointments WHERE tenant_id=? AND patient_id=? AND start_at>=? AND status IN ('scheduled','confirmed') LIMIT 1",[$t,$old['id'],now()])) fail(409,'Cancele ou conclua as consultas futuras antes de arquivar.');
            query('UPDATE md_patients SET status=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[$status,now(),$t,$old['id']]);
            trail($c,'patient.'.$m[2].'d','md_patient',(int)$old['id']); return ['status'=>$status];
        });
    }
    if (preg_match('#^patients/(\d+)/history$#',$route,$m) && $method==='GET') {
        if (!can($c,'patients.read') || !can($c,'schedule.read')) fail(403,'Você não tem permissão para esta operação.','forbidden'); $p=owned($c,'md_patients',$m[1],'Paciente');
        return ['items'=>rows("SELECT a.id,a.start_at,a.end_at,a.status,a.price,a.notes,md.name service_name,u.name professional_name,(SELECT r.id FROM md_records r WHERE r.tenant_id=a.tenant_id AND r.appointment_id=a.id LIMIT 1) record_id,a.mode FROM md_appointments a LEFT JOIN md_services md ON md.tenant_id=a.tenant_id AND md.id=a.service_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.start_at DESC LIMIT 300",[$t,$p['id']])];
    }
    if (preg_match('#^patients/(\d+)/address$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $p=owned($c,'md_patients',$m[1],'Paciente'); if (!canSeeAddress($c,(int)$p['id'])) fail(403,'O endereço é visível apenas para cadastro e equipe de cuidado.','forbidden');
        write($c,fn()=>trail($c,'patient.address_viewed','md_patient',(int)$p['id']));
        return ['address'=>$p['encrypted_address']?decrypt($p['encrypted_address'],addressPurpose($t,(int)$p['id'])):''];
    }
    if ($route==='patients/duplicates' && $method==='POST') { $c=permit('patients.read'); $d=body(); return ['items'=>duplicates($c,['name'=>text($d,'name',0,160),'cpf'=>cpfValue(text($d,'cpf',0,14)),'email'=>strtolower(text($d,'email',0,254)),'phone'=>text($d,'phone',0,30),'birth_date'=>dateValue($d['birth_date']??null,true)],integer($d['except']??0,0))]; }
    // Fusão autorizada de duplicidade: nunca automática. Exige permissão própria, senha recente e motivo. Tudo é movido para o cadastro de destino
    // na mesma transação; a origem fica "fundida" (não é apagada), o acesso ao portal da origem é revogado e a operação fica na auditoria.
    if (preg_match('#^patients/(\d+)/merge$#',$route,$m) && $method==='POST') {
        $c=permit('patients.merge'); recentAuth($c); $d=body(); $reason=text($d,'reason',5,300); $target=integer($d['target_id']??0);
        if ($target===(int)$m[1]) fail(422,'Escolha outro cadastro como destino.');
        return write($c,function() use($c,$t,$m,$target,$reason) {
            $src=lockOwned($c,'md_patients',(int)$m[1],'Paciente de origem'); $dst=lockOwned($c,'md_patients',$target,'Paciente de destino');
            if ($src['status']==='merged' || $dst['status']==='merged') fail(422,'Um dos cadastros já foi fundido.');
            $moved=[];
            foreach (['md_appointments','md_receivables','md_patient_packages','md_records','md_encounters','md_allergies','md_medications','md_vitals','md_exam_orders','md_exam_results','md_documents','md_attachments','md_consents','md_waitlist','md_insurance_guides','md_return_requests','md_exports'] as $tb)
                $moved[$tb]=query("UPDATE $tb SET patient_id=? WHERE tenant_id=? AND patient_id=?",[$dst['id'],$t,$src['id']])->rowCount();
            $moved['md_patient_guardians']=query('UPDATE md_patient_guardians SET patient_id=? WHERE tenant_id=? AND patient_id=?',[$dst['id'],$t,$src['id']])->rowCount();
            query('INSERT IGNORE INTO md_care_team(tenant_id,patient_id,professional_id,added_by) SELECT tenant_id,?,professional_id,? FROM md_care_team WHERE tenant_id=? AND patient_id=?',[$dst['id'],$c['id'],$t,$src['id']]);
            $moved['portal_revoked']=query("UPDATE md_portal_accounts SET status='revoked',updated_at=? WHERE tenant_id=? AND patient_id=? AND status<>'revoked'",[now(),$t,$src['id']])->rowCount();
            query("UPDATE md_patients SET status='merged',merged_into_id=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",[$dst['id'],now(),$t,$src['id']]);
            $id=insert('md_patient_merges',['tenant_id'=>$t,'source_id'=>$src['id'],'target_id'=>$dst['id'],'reason'=>$reason,'moved_json'=>json_encode(array_filter($moved)),'actor_id'=>$c['id']]);
            trail($c,'patient.merged','md_patient',(int)$dst['id'],['source_id'=>(int)$src['id'],'merge_id'=>$id,'reason'=>$reason,'moved'=>array_filter($moved)]);
            return ['merged'=>true,'target_id'=>(int)$dst['id'],'moved'=>array_filter($moved)];
        });
    }
    // Equipe de cuidado (relação assistencial): definida pelo gestor ou ao atribuir agendamento. Só dá acesso clínico a médicos.
    if (preg_match('#^patients/(\d+)/care-team$#',$route,$m) && $method==='POST') {
        $c=permit('team.manage'); $d=body(); $p=owned($c,'md_patients',$m[1],'Paciente'); $pro=assertProfessional($c,$d['professional_id']??0); $op=choice($d['op']??'add',['add','remove']);
        return write($c,function() use($c,$t,$p,$pro,$op) {
            if ($op==='add') addCareTeam($c,(int)$p['id'],$pro); else query('DELETE FROM md_care_team WHERE tenant_id=? AND patient_id=? AND professional_id=?',[$t,$p['id'],$pro]);
            trail($c,'care_team.'.$op,'md_patient',(int)$p['id'],['professional_id'=>$pro]); return ['ok'=>true];
        });
    }
    // Responsáveis: legal, financeiro e cuidador são papéis distintos, com escopo e vigência. Reutiliza o cadastro do responsável entre irmãos.
    if ($route==='guardians' && $method==='GET') {
        $c=permit('patients.read'); $q=text($_GET,'q',0,100);
        return ['items'=>rows('SELECT id,name,phone,email FROM md_guardians WHERE tenant_id=?'.($q!==''?' AND (name LIKE ? OR email LIKE ? OR phone LIKE ?)':'').' ORDER BY name LIMIT 50',$q!==''?[$t,"%$q%","%$q%","%$q%"]:[$t])];
    }
    if (preg_match('#^patients/(\d+)/guardians$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $p=owned($c,'md_patients',$m[1],'Paciente');
        $roles=['is_legal'=>flag($d,'is_legal')?1:0,'is_financial'=>flag($d,'is_financial')?1:0,'is_caregiver'=>flag($d,'is_caregiver')?1:0];
        if (!array_sum($roles)) fail(422,'Marque ao menos um papel: representante legal, responsável financeiro ou cuidador.');
        $scope=array_values(array_unique(array_map(fn($x)=>choice($x,array_keys(GUARDIAN_SCOPES)),is_array($d['scope']??null)?$d['scope']:[])));
        $from=dateValue($d['valid_from']??today($c)); $until=dateValue($d['valid_until']??null,true); if ($until && $until<$from) fail(422,'A vigência termina antes de começar.');
        $relation=text($d,'relation',0,60);
        $gid=idOrNull($d['guardian_id']??null); $gv=null;
        if (!$gid) { $email=strtolower(text($d,'email',0,254)); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.'); $gv=['name'=>text($d,'name',2,160),'phone'=>text($d,'phone',0,30),'email'=>$email,'cpf'=>cpfValue(text($d,'cpf',0,14)),'notes'=>text($d,'notes',0,500)]; }
        else owned($c,'md_guardians',$gid,'Responsável');
        return write($c,function() use($c,$t,$p,$roles,$scope,$from,$until,$relation,$gid,$gv) {
            if (!$gid) $gid=insert('md_guardians',$gv+['tenant_id'=>$t,'created_by'=>$c['id']]);
            if (scalar('SELECT 1 FROM md_patient_guardians WHERE tenant_id=? AND patient_id=? AND guardian_id=? AND revoked_at IS NULL',[$t,$p['id'],$gid])) fail(409,'Este responsável já está vinculado. Revogue o vínculo atual para alterar papéis ou escopo.');
            $id=insert('md_patient_guardians',$roles+['tenant_id'=>$t,'patient_id'=>$p['id'],'guardian_id'=>$gid,'relation'=>$relation,'scope_json'=>json_encode($scope),'valid_from'=>$from,'valid_until'=>$until,'created_by'=>$c['id']]);
            trail($c,'guardian.linked','md_patient',(int)$p['id'],['guardian_id'=>$gid,'roles'=>array_keys(array_filter($roles)),'scope'=>$scope,'valid_until'=>$until]); return ['id'=>$id,'guardian_id'=>$gid];
        });
    }
    if (preg_match('#^guardian-links/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $reason=text(body(),'reason',3,300);
        return write($c,function() use($c,$t,$m,$reason) {
            $l=lockOwned($c,'md_patient_guardians',(int)$m[1],'Vínculo'); if ($l['revoked_at']) return ['already'=>true];
            query('UPDATE md_patient_guardians SET revoked_at=?,revoked_by=?,revoke_reason=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$reason,$t,$l['id']]);
            // Acesso ao portal do responsável cai junto, na mesma transação.
            query("UPDATE md_portal_accounts SET status='revoked',updated_at=? WHERE tenant_id=? AND patient_id=? AND guardian_id=? AND status<>'revoked'",[now(),$t,$l['patient_id'],$l['guardian_id']]);
            trail($c,'guardian.revoked','md_patient',(int)$l['patient_id'],['guardian_id'=>(int)$l['guardian_id'],'reason'=>$reason]); return ['revoked'=>true];
        });
    }
    // Consentimentos (contato, tratamento de dados, uso de imagem, portal, compartilhamento externo).
    if ($route==='consents' && $method==='GET') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $p=(int)owned($c,'md_patients',$_GET['patient_id']??0,'Paciente')['id'];
        return ['items'=>rows('SELECT k.id,k.kind,k.granted,k.notes,k.granted_at,k.revoked_at,u.name recorded_by_name FROM md_consents k JOIN users u ON u.id=k.recorded_by WHERE k.tenant_id=? AND k.patient_id=? ORDER BY k.id DESC',[$t,$p])];
    }
    if ($route==='consents' && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',CONSENT_KINDS); $p=(int)owned($c,'md_patients',$d['patient_id']??0,'Paciente')['id']; $granted=flag($d,'granted'); $notes=text($d,'notes',0,500);
        return write($c,function() use($c,$t,$p,$kind,$granted,$notes) {
            query('UPDATE md_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND patient_id=? AND kind=? AND revoked_at IS NULL',[now(),$c['id'],$t,$p,$kind]);
            $id=insert('md_consents',['tenant_id'=>$t,'patient_id'=>$p,'kind'=>$kind,'granted'=>$granted?1:0,'notes'=>$notes,'recorded_by'=>$c['id'],'granted_at'=>now()]);
            trail($c,'consent.recorded','md_consent',$id,['kind'=>$kind,'granted'=>$granted]); return ['id'=>$id];
        });
    }
    if (preg_match('#^consents/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'md_consents',(int)$m[1],'Consentimento'); if (!$k['revoked_at']) query('UPDATE md_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$k['id']]); trail($c,'consent.revoked','md_consent',(int)$k['id'],['kind'=>$k['kind']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
