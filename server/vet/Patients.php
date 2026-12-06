<?php
declare(strict_types=1);
// Tutores, animais, espécies configuráveis, vínculos tutor-animal com papéis e vigência, histórico de pesos, duplicidades, fusão autorizada e consentimentos.
// Cadastro administrativo separado do prontuário. Nada é apagado: arquivamento, óbito, transferência e fusão mudam a situação e ficam na auditoria.
namespace VC\VT;

require_once __DIR__.'/Domain.php';

use function VC\{fail,query,row,rows,scalar,insert,now,body,text,integer,choice,dateValue,encrypt,decrypt};

const DEFAULT_SPECIES=['Cão','Gato','Ave','Roedor','Coelho','Réptil','Equino','Bovino','Outro'];
const SEXES=['male'=>'Macho','female'=>'Fêmea','unknown'=>'Não informado'];
const REPRO=['intact'=>'Não castrado(a)','neutered'=>'Castrado(a)','unknown'=>'Não informado'];
const ANIMAL_STATUS=['active'=>'Ativo','archived'=>'Arquivado','deceased'=>'Óbito','transferred'=>'Transferido','merged'=>'Unificado'];
const CONSENT_KINDS=['whatsapp','data_processing','image_use','portal','external_sharing','reminders'];
/** Escopos do vínculo do tutor (portal e informações). Revogação ou fim da vigência encerra o acesso na hora. */
const TUTOR_SCOPES=['schedule'=>'Agenda','vaccines'=>'Carteira de vacinação','documents'=>'Documentos liberados','returns'=>'Pedidos de retorno','financial'=>'Financeiro'];

function cpfValue(string $cpf): string {
    if ($cpf==='') return '';
    $d=preg_replace('/\D/','',$cpf);
    if (strlen($d)!==11 || preg_match('/^(\d)\1{10}$/',$d)) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']);
    for ($t=9;$t<11;$t++) { $s=0; for ($i=0;$i<$t;$i++) $s+=(int)$d[$i]*($t+1-$i); if ((int)$d[$t]!==((10*$s)%11)%10) fail(422,'CPF inválido.','validation',['cpf'=>'Confira os números ou deixe em branco.']); }
    return substr($d,0,3).'.'.substr($d,3,3).'.'.substr($d,6,3).'-'.substr($d,9,2);
}
/** Espécies do ambiente. Criadas na primeira leitura com uma lista inicial editável. */
function speciesList(array $c,bool $activeOnly=false): array {
    $t=$c['tenant_id'];
    if (!scalar('SELECT 1 FROM vt_species WHERE tenant_id=? LIMIT 1',[$t])) foreach (DEFAULT_SPECIES as $n) query('INSERT IGNORE INTO vt_species(tenant_id,name) VALUES (?,?)',[$t,$n]);
    return rows('SELECT id,name,active,vitals_json FROM vt_species WHERE tenant_id=?'.($activeOnly?' AND active=1':'').' ORDER BY name',[$t]);
}
function tutorInput(array $d): array {
    $email=strtolower(text($d,'email',0,254)); if ($email!=='' && !filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.','validation',['email'=>'Confira o e-mail.']);
    $phone=text($d,'phone',0,30); if ($phone!=='' && !preg_match('/^[\d\s()+.-]{8,30}$/D',$phone)) fail(422,'Telefone inválido.','validation',['phone'=>'Use apenas números, espaços e sinais.']);
    // Identificação só quando necessária: CPF é opcional.
    return ['name'=>text($d,'name',2,160),'phone'=>$phone,'email'=>$email,'cpf'=>cpfValue(text($d,'cpf',0,14)),
        'contact_preference'=>choice($d['contact_preference']??'whatsapp',['whatsapp','telefone','email','nenhum']),'notes'=>text($d,'notes',0,500)];
}
function patientInput(array $c,array $d): array {
    $birth=dateValue($d['birth_date']??null,true); if ($birth && $birth>today($c)) fail(422,'A data de nascimento não pode estar no futuro.');
    $species=(int)owned($c,'vt_species',$d['species_id']??0,'Espécie')['id'];
    $chip=preg_replace('/\s+/','',text($d,'microchip',0,30)); if ($chip!=='' && !preg_match('/^[A-Za-z0-9-]{6,30}$/',$chip)) fail(422,'Microchip inválido.','validation',['microchip'=>'Use letras, números e hífen.']);
    return ['name'=>text($d,'name',1,120),'species_id'=>$species,'breed'=>text($d,'breed',0,80),'sex'=>choice($d['sex']??'unknown',array_keys(SEXES)),'birth_date'=>$birth,
        'birth_estimated'=>flag($d,'birth_estimated')?1:0,'coat'=>text($d,'coat',0,80),'microchip'=>$chip===''?null:strtoupper($chip),
        'reproductive_status'=>choice($d['reproductive_status']??'unknown',array_keys(REPRO)),'notes'=>text($d,'notes',0,4000)];
}
/** Endereço do tutor: cifrado, lido só por quem cadastra ou atende, sob demanda e com auditoria. */
function addressPurpose(int $t,int $id): string { return "$t:vt_tutor_address:$id"; }
function canSeeAddress(array $c): bool { return can($c,'patients.write') || ($c['is_professional'] && can($c,'clinical.read')); }
function tutorLinks(array $c,int $patient): array {
    $rows=rows('SELECT pg.*,g.name,g.phone,g.email,g.cpf FROM vt_animal_tutors pg JOIN vt_tutors g ON g.tenant_id=pg.tenant_id AND g.id=pg.tutor_id WHERE pg.tenant_id=? AND pg.animal_id=? ORDER BY pg.revoked_at IS NOT NULL,pg.is_primary DESC,g.name',[$c['tenant_id'],$patient]);
    $today=today($c); foreach ($rows as &$r) { $r['scope']=json_decode($r['scope_json'],true)?:[]; $r['active']=!$r['revoked_at'] && $r['valid_from']<=$today && (!$r['valid_until'] || $r['valid_until']>=$today); }
    return $rows;
}
/** Vínculo ativo de um tutor com o animal, dentro do escopo pedido. */
function tutorActive(array $c,int $patient,int $tutor,?string $scope=null): ?array {
    foreach (tutorLinks($c,$patient) as $l) if ((int)$l['tutor_id']===$tutor && $l['active'] && ($scope===null || in_array($scope,$l['scope'],true))) return $l;
    return null;
}
/** Tutor financeiro ativo (para cobranças e orçamentos). */
function financialTutor(array $c,int $patient): ?int { foreach (tutorLinks($c,$patient) as $l) if ($l['active'] && $l['is_financial']) return (int)$l['tutor_id']; return null; }
/** Possíveis duplicidades no mesmo ambiente: mesmo microchip, ou mesmo nome e espécie com um tutor em comum. Nunca atendimento outros tenants. */
function duplicates(array $c,array $v,array $tutorIds=[],int $except=0): array {
    $t=$c['tenant_id']; $out=[];
    if (!empty($v['microchip'])) foreach (rows("SELECT id,name,status,'microchip' reason FROM vt_animals WHERE tenant_id=? AND id<>? AND microchip=?",[$t,$except,$v['microchip']]) as $r) $out[$r['id']]=$r;
    if ($tutorIds) { $in=implode(',',array_map('intval',$tutorIds));
        foreach (rows("SELECT DISTINCT a.id,a.name,a.status,'tutor' reason FROM vt_animals a JOIN vt_animal_tutors l ON l.tenant_id=a.tenant_id AND l.animal_id=a.id WHERE a.tenant_id=? AND a.id<>? AND a.name=? AND a.species_id=? AND l.tutor_id IN ($in) AND a.status<>'merged'",[$t,$except,$v['name'],$v['species_id']]) as $r) $out[$r['id']]??=$r; }
    return array_values(array_slice($out,0,5));
}
function weightRows(array $c,int $patient,int $limit=60): array {
    return rows("SELECT w.id,w.weight_kg,w.measured_at,w.encounter_id,u.name recorded_by FROM vt_weights w JOIN users u ON u.id=w.recorded_by WHERE w.tenant_id=? AND w.animal_id=? AND w.error_at IS NULL ORDER BY w.measured_at DESC LIMIT $limit",[$c['tenant_id'],$patient]);
}
function patientsRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    // ---------- Espécies ----------
    if ($route==='species' && $method==='GET') { if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $l=speciesList($c); return ['items'=>array_map(fn($s)=>$s+['vitals'=>json_decode($s['vitals_json'],true)?:[]],$l),'vitals'=>array_map(fn($v)=>['label'=>$v[0],'unit'=>$v[1]],VITALS)]; }
    if (($route==='species' || preg_match('#^species/(\d+)$#',$route,$m)) && $method==='POST') {
        $c=permit('services.manage'); $d=body(); $name=text($d,'name',2,60); $active=!array_key_exists('active',$d)||flag($d,'active');
        // Sinais vitais mostrados por padrão para a espécie (os demais continuam disponíveis). Nenhum campo é obrigatório por espécie.
        $vit=array_values(array_unique(array_map(fn($x)=>choice($x,array_keys(VITALS)),is_array($d['vitals']??null)?$d['vitals']:[])));
        return write($c,function() use($c,$t,$m,$name,$active,$vit) {
            if (scalar('SELECT 1 FROM vt_species WHERE tenant_id=? AND name=? AND id<>?',[$t,$name,(int)($m[1]??0)])) fail(409,'Espécie já cadastrada.');
            if (empty($m[1])) { $id=insert('vt_species',['tenant_id'=>$t,'name'=>$name,'active'=>$active?1:0,'vitals_json'=>json_encode($vit)]); trail($c,'species.created','vt_species',$id); return ['id'=>$id]; }
            $s=lockOwned($c,'vt_species',(int)$m[1],'Espécie'); query('UPDATE vt_species SET name=?,active=?,vitals_json=? WHERE tenant_id=? AND id=?',[$name,$active?1:0,json_encode($vit),$t,$s['id']]);
            trail($c,'species.updated','vt_species',(int)$s['id']); return ['id'=>(int)$s['id']];
        });
    }
    // ---------- Tutores ----------
    if ($route==='tutors' && $method==='GET') {
        $c=permit('patients.read'); [$p,$per,$off]=page($_GET); $q=text($_GET,'q',0,100); $w='g.tenant_id=?'; $a=[$t];
        if ($q!=='') { $digits=preg_replace('/\D/','',$q); $w.=' AND (g.name LIKE ? OR g.email LIKE ?'.($digits!==''?" OR REPLACE(REPLACE(REPLACE(REPLACE(g.phone,' ',''),'-',''),'(',''),')','') LIKE ? OR REPLACE(REPLACE(g.cpf,'.',''),'-','') LIKE ?":'').')'; array_push($a,"%$q%","%$q%"); if ($digits!=='') array_push($a,"%$digits%","$digits%"); }
        $total=(int)scalar("SELECT COUNT(*) FROM vt_tutors g WHERE $w",$a);
        return ['items'=>rows("SELECT g.id,g.name,g.phone,g.email,g.status,(SELECT COUNT(*) FROM vt_animal_tutors l WHERE l.tenant_id=g.tenant_id AND l.tutor_id=g.id AND l.revoked_at IS NULL) animals FROM vt_tutors g WHERE $w ORDER BY g.name LIMIT $per OFFSET $off",$a),'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    if ($route==='tutors' && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=tutorInput($d); $addr=text($d,'address',0,400);
        return write($c,function() use($c,$t,$v,$addr) { $id=insert('vt_tutors',$v+['tenant_id'=>$t,'created_by'=>$c['id']]); if ($addr!=='') query('UPDATE vt_tutors SET encrypted_address=? WHERE tenant_id=? AND id=?',[encrypt($addr,addressPurpose($t,$id)),$t,$id]);
            trail($c,'tutor.created','vt_tutor',$id); return ['id'=>$id]; });
    }
    if (preg_match('#^tutors/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $g=owned($c,'vt_tutors',$m[1],'Tutor');
        $links=rows('SELECT l.*,a.name animal_name,a.status animal_status,s.name species FROM vt_animal_tutors l JOIN vt_animals a ON a.tenant_id=l.tenant_id AND a.id=l.animal_id JOIN vt_species s ON s.tenant_id=a.tenant_id AND s.id=a.species_id WHERE l.tenant_id=? AND l.tutor_id=? ORDER BY l.revoked_at IS NOT NULL,a.name',[$t,$g['id']]);
        foreach ($links as &$l) $l['scope']=json_decode($l['scope_json'],true)?:[]; unset($l);
        return ['tutor'=>['has_address'=>$g['encrypted_address']!==null]+array_diff_key($g,['encrypted_address'=>1]),'links'=>$links,'can_see_address'=>canSeeAddress($c),'portal'=>row('SELECT id,email,status,last_login_at FROM vt_portal_accounts WHERE tenant_id=? AND tutor_id=?',[$t,$g['id']])];
    }
    if (preg_match('#^tutors/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=tutorInput($d); $version=integer($d['version']??0); $addr=array_key_exists('address',$d)?text($d,'address',0,400):null;
        return write($c,function() use($c,$t,$m,$v,$version,$addr) {
            $old=lockOwned($c,'vt_tutors',(int)$m[1],'Tutor'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            query('UPDATE vt_tutors SET '.implode(',',array_map(fn($k)=>"$k=?",array_keys($v))).',version=version+1,updated_at=? WHERE tenant_id=? AND id=?',array_merge(array_values($v),[now(),$t,$old['id']]));
            if ($addr!==null) { query('UPDATE vt_tutors SET encrypted_address=? WHERE tenant_id=? AND id=?',[$addr===''?null:encrypt($addr,addressPurpose($t,(int)$old['id'])),$t,$old['id']]); trail($c,'tutor.address_updated','vt_tutor',(int)$old['id']); }
            trail($c,'tutor.updated','vt_tutor',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    if (preg_match('#^tutors/(\d+)/address$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $g=owned($c,'vt_tutors',$m[1],'Tutor'); if (!canSeeAddress($c)) fail(403,'O endereço é visível apenas para cadastro e veterinários.','forbidden');
        write($c,fn()=>trail($c,'tutor.address_viewed','vt_tutor',(int)$g['id']));
        return ['address'=>$g['encrypted_address']?decrypt($g['encrypted_address'],addressPurpose($t,(int)$g['id'])):''];
    }
    // ---------- Animais ----------
    if ($route==='animals' && $method==='GET') {
        $c=permit('patients.read'); [$p,$per,$off]=page($_GET);
        $q=text($_GET,'q',0,100); $status=text($_GET,'status',0,20); if ($status!=='') choice($status,array_keys(ANIMAL_STATUS));
        $where='pt.tenant_id=?'; $args=[$t];
        if ($q!=='') {
            $digits=preg_replace('/\D/','',$q);
            $where.=' AND (pt.name LIKE ? OR pt.microchip LIKE ? OR EXISTS (SELECT 1 FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=pt.tenant_id AND l.animal_id=pt.id AND l.revoked_at IS NULL AND (g.name LIKE ?'.($digits!==''?" OR REPLACE(REPLACE(REPLACE(REPLACE(g.phone,' ',''),'-',''),'(',''),')','') LIKE ?":'').')))';
            array_push($args,'%'.$q.'%',strtoupper($q).'%','%'.$q.'%'); if ($digits!=='') $args[]='%'.$digits.'%';
        }
        if (($_GET['tutor_id']??'')!=='') { $where.=' AND EXISTS (SELECT 1 FROM vt_animal_tutors l WHERE l.tenant_id=pt.tenant_id AND l.animal_id=pt.id AND l.tutor_id=? AND l.revoked_at IS NULL)'; $args[]=integer($_GET['tutor_id']); }
        if (($_GET['species_id']??'')!=='') { $where.=' AND pt.species_id=?'; $args[]=integer($_GET['species_id']); }
        if ($status!=='') { $where.=' AND pt.status=?'; $args[]=$status; } else $where.=" AND pt.status<>'merged'";
        $total=(int)scalar("SELECT COUNT(*) FROM vt_animals pt WHERE $where",$args);
        $items=rows("SELECT pt.id,pt.name,pt.status,pt.birth_date,pt.birth_estimated,pt.breed,pt.sex,pt.microchip,s.name species,
            (SELECT GROUP_CONCAT(g.name ORDER BY l.is_primary DESC SEPARATOR ', ') FROM vt_animal_tutors l JOIN vt_tutors g ON g.tenant_id=l.tenant_id AND g.id=l.tutor_id WHERE l.tenant_id=pt.tenant_id AND l.animal_id=pt.id AND l.revoked_at IS NULL) tutors,
            (SELECT MIN(a.start_at) FROM vt_appointments a WHERE a.tenant_id=pt.tenant_id AND a.animal_id=pt.id AND a.start_at>=UTC_TIMESTAMP() AND a.status IN ('scheduled','confirmed')) next_visit,
            (SELECT COUNT(*) FROM vt_care_team ct WHERE ct.tenant_id=pt.tenant_id AND ct.animal_id=pt.id AND ct.professional_id=".(int)$c['id'].") in_my_care
            FROM vt_animals pt JOIN vt_species s ON s.tenant_id=pt.tenant_id AND s.id=pt.species_id WHERE $where ORDER BY pt.name LIMIT $per OFFSET $off",$args);
        return ['items'=>$items,'total'=>$total,'page'=>$p,'per_page'=>$per];
    }
    // Novo animal: sempre com ao menos um tutor (existente ou novo), vinculado como principal, financeiro e autorizado a receber informações.
    if ($route==='animals' && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d);
        $tid=idOrNull($d['tutor_id']??null); $tv=null; if ($tid) owned($c,'vt_tutors',$tid,'Tutor'); else { if (!is_array($d['tutor']??null)) fail(422,'Informe o tutor do animal.','validation',['tutor_id'=>'Obrigatório.']); $tv=tutorInput($d['tutor']); }
        $relation=text($d,'relation',0,60); $confirm=flag($d,'confirm_duplicate');
        return write($c,function() use($c,$t,$v,$tid,$tv,$relation,$confirm) {
            if ($v['microchip'] && scalar('SELECT 1 FROM vt_animals WHERE tenant_id=? AND microchip=?',[$t,$v['microchip']])) fail(409,'Já existe animal com este microchip neste ambiente.','duplicate_microchip');
            if (!$tid) { $tid=insert('vt_tutors',$tv+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'tutor.created','vt_tutor',$tid); }
            $dups=duplicates($c,$v,[$tid]); if ($dups && !$confirm) fail(409,'Este tutor já tem um animal com o mesmo nome e espécie. Confira antes de criar outro.','possible_duplicate',['items'=>$dups]);
            $id=insert('vt_animals',$v+['tenant_id'=>$t,'created_by'=>$c['id']]);
            insert('vt_animal_tutors',['tenant_id'=>$t,'animal_id'=>$id,'tutor_id'=>$tid,'relation'=>$relation,'is_primary'=>1,'is_financial'=>1,'can_receive_info'=>1,'scope_json'=>json_encode(array_keys(TUTOR_SCOPES)),'valid_from'=>today($c),'created_by'=>$c['id']]);
            if ($c['is_professional']) addCareTeam($c,$id,$c['id']);
            trail($c,'animal.created','vt_animal',$id,['tutor_id'=>$tid]); return ['id'=>$id,'tutor_id'=>$tid,'possible_duplicates'=>$dups];
        });
    }
    if (preg_match('#^animals/(\d+)$#',$route,$m) && $method==='GET') {
        $c=permit('patients.read'); $p=owned($c,'vt_animals',$m[1],'Animal'); $id=(int)$p['id'];
        $s=['completed'=>(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND animal_id=? AND status='completed'",[$t,$id]),
            'no_show'=>(int)scalar("SELECT COUNT(*) FROM vt_appointments WHERE tenant_id=? AND animal_id=? AND status='no_show'",[$t,$id]),
            'next'=>row("SELECT a.id,a.start_at,md.name service_name FROM vt_appointments a LEFT JOIN vt_services md ON md.tenant_id=a.tenant_id AND md.id=a.service_id WHERE a.tenant_id=? AND a.animal_id=? AND a.start_at>=? AND a.status IN ('scheduled','confirmed') ORDER BY a.start_at LIMIT 1",[$t,$id,now()]),
            'last'=>row("SELECT a.id,a.start_at FROM vt_appointments a WHERE a.tenant_id=? AND a.animal_id=? AND a.status='completed' ORDER BY a.start_at DESC LIMIT 1",[$t,$id]),
            'weight'=>row('SELECT weight_kg,measured_at FROM vt_weights WHERE tenant_id=? AND animal_id=? AND error_at IS NULL ORDER BY measured_at DESC LIMIT 1',[$t,$id]),
            'next_preventive'=>row("SELECT category,name,planned_on FROM vt_preventive_events WHERE tenant_id=? AND animal_id=? AND status='planned' ORDER BY planned_on LIMIT 1",[$t,$id]),
            'sessions_left'=>(int)scalar("SELECT COALESCE(SUM(total_sessions-used_sessions),0) FROM vt_animal_packages WHERE tenant_id=? AND animal_id=? AND status='active'",[$t,$id])];
        if (can($c,'finance.read')) $s['open_cents']=(int)array_sum(array_map(fn($r)=>max(0,dbCents($r['amount'])-dbCents($r['discount'])-dbCents($r['paid'])),rows('SELECT r.amount,r.discount,(SELECT COALESCE(SUM(p.amount),0) FROM vt_payments p WHERE p.tenant_id=r.tenant_id AND p.receivable_id=r.id AND p.reversed_at IS NULL) paid FROM vt_receivables r WHERE r.tenant_id=? AND r.animal_id=? AND r.canceled_at IS NULL',[$t,$id])));
        $clinical=false; try { clinicalAccess($c,$id); $clinical=true; } catch (\VC\ApiError) {}
        $team=rows('SELECT u.id,u.name FROM vt_care_team ct JOIN users u ON u.id=ct.professional_id WHERE ct.tenant_id=? AND ct.animal_id=? ORDER BY u.name',[$t,$id]);
        $p['species']=scalar('SELECT name FROM vt_species WHERE tenant_id=? AND id=?',[$t,$p['species_id']]);
        return ['patient'=>$p,'summary'=>$s,'clinical_access'=>$clinical,'assist_access'=>can($c,'clinical.assist'),'care_team'=>$team,'alerts'=>($clinical||can($c,'clinical.assist'))?patientAlerts($c,$id):null,
            'tutors'=>array_map(fn($g)=>array_intersect_key($g,array_flip(['id','tutor_id','name','phone','email','relation','is_primary','is_financial','can_receive_info','scope','valid_from','valid_until','revoked_at','revoke_reason','active'])),tutorLinks($c,$id)),
            'merged_into'=>$p['merged_into_id']?(int)$p['merged_into_id']:null,'sexes'=>SEXES,'reproductive'=>REPRO,'statuses'=>ANIMAL_STATUS,'scopes'=>TUTOR_SCOPES,
            'consents'=>rows('SELECT kind,granted,granted_at FROM vt_consents WHERE tenant_id=? AND animal_id=? AND revoked_at IS NULL ORDER BY id DESC',[$t,$id])];
    }
    if (preg_match('#^animals/(\d+)$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $v=patientInput($c,$d); $version=integer($d['version']??0);
        return write($c,function() use($c,$t,$m,$v,$version) {
            $old=lockOwned($c,'vt_animals',(int)$m[1],'Animal'); if ($old['status']==='merged') fail(422,'Cadastro unificado: edite o cadastro de destino.'); if ((int)$old['version']!==$version) fail(409,'O cadastro foi alterado por outra pessoa. Recarregue antes de salvar.','version_conflict');
            if ($v['microchip'] && scalar('SELECT 1 FROM vt_animals WHERE tenant_id=? AND microchip=? AND id<>?',[$t,$v['microchip'],$old['id']])) fail(409,'Já existe animal com este microchip neste ambiente.','duplicate_microchip');
            query('UPDATE vt_animals SET '.implode(',',array_map(fn($k)=>"$k=?",array_keys($v))).',version=version+1,updated_at=? WHERE tenant_id=? AND id=?',array_merge(array_values($v),[now(),$t,$old['id']]));
            trail($c,'animal.updated','vt_animal',(int)$old['id'],['fields'=>array_keys(array_filter($v,fn($val,$k)=>(string)$old[$k]!==(string)$val,ARRAY_FILTER_USE_BOTH))]); return ['updated'=>true];
        });
    }
    // Situação cadastral: arquivado, óbito ou transferido (com observação). Restaurar volta para ativo. Nada é apagado.
    if (preg_match('#^animals/(\d+)/status$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $status=choice($d['status']??'',['active','archived','deceased','transferred']); $note=text($d,'note',$status==='active'?0:3,300);
        return write($c,function() use($c,$t,$m,$status,$note) {
            $old=lockOwned($c,'vt_animals',(int)$m[1],'Animal'); if ($old['status']==='merged') fail(422,'Cadastro unificado.');
            if ($status!=='active' && scalar("SELECT 1 FROM vt_appointments WHERE tenant_id=? AND animal_id=? AND start_at>=? AND status IN ('scheduled','confirmed') LIMIT 1",[$t,$old['id'],now()])) fail(409,'Cancele ou conclua os horários futuros antes de mudar a situação.');
            query('UPDATE vt_animals SET status=?,status_note=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?',[$status,$note,now(),$t,$old['id']]);
            if ($status!=='active') query("UPDATE vt_preventive_events SET status='canceled',cancel_reason=?,version=version+1 WHERE tenant_id=? AND animal_id=? AND status='planned'",['Situação do cadastro: '.ANIMAL_STATUS[$status],$t,$old['id']]);
            trail($c,'animal.status','vt_animal',(int)$old['id'],['from'=>$old['status'],'to'=>$status,'note'=>$note]); return ['status'=>$status];
        });
    }
    if (preg_match('#^animals/(\d+)/history$#',$route,$m) && $method==='GET') {
        if (!can($c,'patients.read') || !can($c,'schedule.read')) fail(403,'Você não tem permissão para esta operação.','forbidden'); $p=owned($c,'vt_animals',$m[1],'Animal');
        return ['items'=>rows("SELECT a.id,a.start_at,a.end_at,a.status,a.price,md.name service_name,u.name professional_name FROM vt_appointments a LEFT JOIN vt_services md ON md.tenant_id=a.tenant_id AND md.id=a.service_id JOIN users u ON u.id=a.professional_id WHERE a.tenant_id=? AND a.animal_id=? AND a.kind='appointment' ORDER BY a.start_at DESC LIMIT 200",[$t,$p['id']])];
    }
    if ($route==='animals/duplicates' && $method==='POST') {
        $c=permit('patients.read'); $d=body(); $chip=strtoupper(preg_replace('/\s+/','',text($d,'microchip',0,30)));
        return ['items'=>duplicates($c,['name'=>text($d,'name',0,120),'species_id'=>integer($d['species_id']??0,0),'microchip'=>$chip],array_filter([integer($d['tutor_id']??0,0)]),integer($d['except']??0,0))];
    }
    // Fusão autorizada de duplicidade: nunca automática. Exige permissão própria, senha recente e motivo. Tudo é movido para o destino
    // na mesma transação, a origem fica "unificada" (não é apagada) e a operação fica na auditoria.
    if (preg_match('#^animals/(\d+)/merge$#',$route,$m) && $method==='POST') {
        $c=permit('patients.merge'); recentAuth($c); $d=body(); $reason=text($d,'reason',5,300); $target=integer($d['target_id']??0);
        if ($target===(int)$m[1]) fail(422,'Escolha outro cadastro como destino.');
        return write($c,function() use($c,$t,$m,$target,$reason) {
            $src=lockOwned($c,'vt_animals',(int)$m[1],'Animal de origem'); $dst=lockOwned($c,'vt_animals',$target,'Animal de destino');
            if ($src['status']==='merged' || $dst['status']==='merged') fail(422,'Um dos cadastros já foi unificado.');
            if ((int)$src['species_id']!==(int)$dst['species_id']) fail(422,'Os cadastros são de espécies diferentes: confira antes de unificar.');
            $moved=[];
            foreach (['vt_appointments','vt_receivables','vt_animal_packages','vt_records','vt_encounters','vt_allergies','vt_medications','vt_vitals','vt_weights','vt_exam_orders','vt_exam_results','vt_documents','vt_attachments','vt_consents','vt_waitlist','vt_return_requests','vt_exports','vt_preventive_events','vt_reminders','vt_quotes','vt_admissions','vt_stock_movements'] as $tb)
                $moved[$tb]=query("UPDATE $tb SET animal_id=? WHERE tenant_id=? AND animal_id=?",[$dst['id'],$t,$src['id']])->rowCount();
            // Vínculos de tutor: move os que o destino ainda não tem.
            $moved['vt_animal_tutors']=query('UPDATE vt_animal_tutors l SET animal_id=? WHERE l.tenant_id=? AND l.animal_id=? AND NOT EXISTS (SELECT 1 FROM (SELECT tutor_id FROM vt_animal_tutors WHERE tenant_id=? AND animal_id=? AND revoked_at IS NULL) x WHERE x.tutor_id=l.tutor_id)',[$dst['id'],$t,$src['id'],$t,$dst['id']])->rowCount();
            query("UPDATE vt_animal_tutors SET revoked_at=?,revoked_by=?,revoke_reason='Cadastro unificado' WHERE tenant_id=? AND animal_id=? AND revoked_at IS NULL",[now(),$c['id'],$t,$src['id']]);
            query('INSERT IGNORE INTO vt_care_team(tenant_id,animal_id,professional_id,added_by) SELECT tenant_id,?,professional_id,? FROM vt_care_team WHERE tenant_id=? AND animal_id=?',[$dst['id'],$c['id'],$t,$src['id']]);
            if ($src['microchip'] && !$dst['microchip']) { $chip=$src['microchip']; query('UPDATE vt_animals SET microchip=NULL WHERE tenant_id=? AND id=?',[$t,$src['id']]); query('UPDATE vt_animals SET microchip=? WHERE tenant_id=? AND id=?',[$chip,$t,$dst['id']]); }
            query("UPDATE vt_animals SET status='merged',merged_into_id=?,version=version+1,updated_at=? WHERE tenant_id=? AND id=?",[$dst['id'],now(),$t,$src['id']]);
            $id=insert('vt_animal_merges',['tenant_id'=>$t,'source_id'=>$src['id'],'target_id'=>$dst['id'],'reason'=>$reason,'moved_json'=>json_encode(array_filter($moved)),'actor_id'=>$c['id']]);
            trail($c,'animal.merged','vt_animal',(int)$dst['id'],['source_id'=>(int)$src['id'],'merge_id'=>$id,'reason'=>$reason,'moved'=>array_filter($moved)]);
            return ['merged'=>true,'target_id'=>(int)$dst['id'],'moved'=>array_filter($moved)];
        });
    }
    if (preg_match('#^animals/(\d+)/care-team$#',$route,$m) && $method==='POST') {
        $c=permit('team.manage'); $d=body(); $p=owned($c,'vt_animals',$m[1],'Animal'); $pro=assertProfessional($c,$d['professional_id']??0); $op=choice($d['op']??'add',['add','remove']);
        return write($c,function() use($c,$t,$p,$pro,$op) {
            if ($op==='add') addCareTeam($c,(int)$p['id'],$pro); else query('DELETE FROM vt_care_team WHERE tenant_id=? AND animal_id=? AND professional_id=?',[$t,$p['id'],$pro]);
            trail($c,'care_team.'.$op,'vt_animal',(int)$p['id'],['professional_id'=>$pro]); return ['ok'=>true];
        });
    }
    // Vínculo tutor-animal: principal, financeiro e autorizado a receber informações são papéis distintos, com escopo e vigência. Mudança = revogar e vincular de novo (histórico preservado).
    if (preg_match('#^animals/(\d+)/tutors$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $d=body(); $p=owned($c,'vt_animals',$m[1],'Animal'); if ($p['status']==='merged') fail(422,'Cadastro unificado.');
        $roles=['is_primary'=>flag($d,'is_primary')?1:0,'is_financial'=>flag($d,'is_financial')?1:0,'can_receive_info'=>flag($d,'can_receive_info')?1:0];
        if (!array_sum($roles)) fail(422,'Marque ao menos um papel: tutor principal, responsável financeiro ou autorizado a receber informações.');
        $scope=array_values(array_unique(array_map(fn($x)=>choice($x,array_keys(TUTOR_SCOPES)),is_array($d['scope']??null)?$d['scope']:[])));
        if ($scope && !$roles['can_receive_info'] && array_diff($scope,['financial'])) fail(422,'Acesso a agenda, vacinas e documentos exige marcar "autorizado a receber informações".');
        $from=dateValue($d['valid_from']??today($c)); $until=dateValue($d['valid_until']??null,true); if ($until && $until<$from) fail(422,'A vigência termina antes de começar.');
        $relation=text($d,'relation',0,60); $gid=idOrNull($d['tutor_id']??null); $gv=null;
        if (!$gid) $gv=tutorInput($d); else owned($c,'vt_tutors',$gid,'Tutor');
        return write($c,function() use($c,$t,$p,$roles,$scope,$from,$until,$relation,$gid,$gv) {
            if (!$gid) { $gid=insert('vt_tutors',$gv+['tenant_id'=>$t,'created_by'=>$c['id']]); trail($c,'tutor.created','vt_tutor',$gid); }
            if (scalar('SELECT 1 FROM vt_animal_tutors WHERE tenant_id=? AND animal_id=? AND tutor_id=? AND revoked_at IS NULL',[$t,$p['id'],$gid])) fail(409,'Este tutor já está vinculado. Revogue o vínculo atual para alterar papéis ou escopo.');
            $id=insert('vt_animal_tutors',$roles+['tenant_id'=>$t,'animal_id'=>$p['id'],'tutor_id'=>$gid,'relation'=>$relation,'scope_json'=>json_encode($scope),'valid_from'=>$from,'valid_until'=>$until,'created_by'=>$c['id']]);
            trail($c,'tutor.linked','vt_animal',(int)$p['id'],['tutor_id'=>$gid,'roles'=>array_keys(array_filter($roles)),'scope'=>$scope,'valid_until'=>$until]); return ['id'=>$id,'tutor_id'=>$gid];
        });
    }
    if (preg_match('#^tutor-links/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        $c=permit('patients.write'); $reason=text(body(),'reason',3,300);
        return write($c,function() use($c,$t,$m,$reason) {
            $l=lockOwned($c,'vt_animal_tutors',(int)$m[1],'Vínculo'); if ($l['revoked_at']) return ['already'=>true];
            $left=(int)scalar('SELECT COUNT(*) FROM vt_animal_tutors WHERE tenant_id=? AND animal_id=? AND revoked_at IS NULL AND id<>?',[$t,$l['animal_id'],$l['id']]);
            if (!$left) fail(422,'O animal precisa de ao menos um tutor vinculado. Vincule outro antes de revogar este.');
            query('UPDATE vt_animal_tutors SET revoked_at=?,revoked_by=?,revoke_reason=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$reason,$t,$l['id']]);
            trail($c,'tutor.revoked','vt_animal',(int)$l['animal_id'],['tutor_id'=>(int)$l['tutor_id'],'reason'=>$reason]); return ['revoked'=>true];
        });
    }
    // ---------- Pesos ----------
    if (preg_match('#^animals/(\d+)/weights$#',$route,$m) && $method==='GET') {
        $p=(int)owned($c,'vt_animals',$m[1],'Animal')['id']; if (!can($c,'clinical.assist') && !can($c,'clinical.read')) fail(403,'Sem permissão.','forbidden'); clinicalAccess($c,$p,can($c,'clinical.read')?'clinical.read':'clinical.assist');
        return ['items'=>weightRows($c,$p,200)];
    }
    if ($route==='weights' && $method==='POST') {
        $d=body(); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; clinicalAccess($c,$p,'clinical.assist');
        $kg=qty($d['weight_kg']??'','peso'); if ($kg<=0 || $kg>2000000) fail(422,'Peso fora do limite (até 2.000 kg).');
        $at=($d['measured_at']??'')!==''?localToUtc($c,$d['measured_at'],'data da pesagem'):now(); if ($at>now()) fail(422,'A pesagem não pode estar no futuro.');
        $enc=idOrNull($d['encounter_id']??null); if ($enc && (int)owned($c,'vt_encounters',$enc,'Atendimento')['animal_id']!==$p) fail(422,'O atendimento é de outro animal.');
        return write($c,function() use($c,$t,$p,$kg,$at,$enc) { $id=insert('vt_weights',['tenant_id'=>$t,'animal_id'=>$p,'weight_kg'=>decQty($kg),'measured_at'=>$at,'encounter_id'=>$enc,'recorded_by'=>$c['id']]); trail($c,'weight.recorded','vt_weight',$id,['animal_id'=>$p]); return ['id'=>$id]; });
    }
    if (preg_match('#^weights/(\d+)/error$#',$route,$m) && $method==='POST') {
        $reason=text(body(),'reason',5,300);
        return write($c,function() use($c,$t,$m,$reason) { $w=lockOwned($c,'vt_weights',(int)$m[1],'Pesagem'); clinicalAccess($c,(int)$w['animal_id'],'clinical.assist'); if ($w['error_at']) return ['already'=>true];
            query('UPDATE vt_weights SET error_at=?,error_reason=? WHERE tenant_id=? AND id=?',[now(),$reason,$t,$w['id']]); trail($c,'weight.marked_error','vt_weight',(int)$w['id'],['reason'=>$reason]); return ['error'=>true]; });
    }
    // ---------- Consentimentos (contato, tratamento de dados, imagem, portal, compartilhamento, lembretes) ----------
    if ($route==='consents' && $method==='GET') {
        if (!can($c,'patients.read')) fail(403,'Sem permissão.','forbidden'); $p=(int)owned($c,'vt_animals',$_GET['animal_id']??0,'Animal')['id'];
        return ['items'=>rows('SELECT k.id,k.kind,k.granted,k.notes,k.granted_at,k.revoked_at,u.name recorded_by_name FROM vt_consents k JOIN users u ON u.id=k.recorded_by WHERE k.tenant_id=? AND k.animal_id=? ORDER BY k.id DESC',[$t,$p])];
    }
    if ($route==='consents' && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        $d=body(); $kind=choice($d['kind']??'',CONSENT_KINDS); $p=(int)owned($c,'vt_animals',$d['animal_id']??0,'Animal')['id']; $granted=flag($d,'granted'); $notes=text($d,'notes',0,500);
        return write($c,function() use($c,$t,$p,$kind,$granted,$notes) {
            query('UPDATE vt_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND animal_id=? AND kind=? AND revoked_at IS NULL',[now(),$c['id'],$t,$p,$kind]);
            $id=insert('vt_consents',['tenant_id'=>$t,'animal_id'=>$p,'kind'=>$kind,'granted'=>$granted?1:0,'notes'=>$notes,'recorded_by'=>$c['id'],'granted_at'=>now()]);
            trail($c,'consent.recorded','vt_consent',$id,['kind'=>$kind,'granted'=>$granted]); return ['id'=>$id];
        });
    }
    if (preg_match('#^consents/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        if (!can($c,'patients.write') && !can($c,'documents')) fail(403,'Sem permissão.','forbidden');
        return write($c,function() use($c,$t,$m) { $k=lockOwned($c,'vt_consents',(int)$m[1],'Consentimento'); if (!$k['revoked_at']) query('UPDATE vt_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND id=?',[now(),$c['id'],$t,$k['id']]); trail($c,'consent.revoked','vt_consent',(int)$k['id'],['kind'=>$k['kind']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
