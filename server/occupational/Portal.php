<?php
declare(strict_types=1);
// Portal do paciente e de responsáveis (opcional): autenticação própria, convite gerado pela equipe e acesso só ao que foi liberado:
// horários, atividades domiciliares marcadas para o portal, documentos liberados e registro de adesão (autorrelato).
// Responsáveis acessam somente pacientes vinculados, dentro do escopo e da vigência; a revogação vale na próxima requisição.
// Prontuário, avaliações, sessões e gravações nunca são expostos.
namespace VC\OC;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Activities.php';
require_once __DIR__.'/Patients.php';
require_once dirname(__DIR__).'/app/Auth.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt,tx,audit,authLimit,passwordValue,passwordHash};

const PORTAL_IDLE=1800; const PORTAL_MAX=43200;
function portalAudit(array $p,string $action,?int $id=null,array $details=[]): void { audit('oc.portal.'.$action,'oc_portal_account',$id??$p['account_id'],$details,['id'=>null,'tenant_id'=>$p['tenant_id']]); }
/** Sessão do paciente: separada da sessão da equipe, com expiração por inatividade e revogação verificada a cada requisição. */
function portalSession(): array {
    $s=$_SESSION['oc_portal']??null;
    if (!is_array($s) || $s['last']<time()-PORTAL_IDLE || $s['started']<time()-PORTAL_MAX) { unset($_SESSION['oc_portal']); fail(401,'Entre no portal para continuar.','unauthenticated'); }
    $a=row("SELECT a.*,t.status tenant_status,t.name tenant_name,t.timezone FROM oc_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.id=? AND a.tenant_id=? AND a.patient_id=?",[$s['account_id'],$s['tenant_id'],$s['patient_id']]);
    if (!$a || $a['status']!=='active' || $a['tenant_status']!=='active' || !tenantSettings((int)$a['tenant_id'])['portal_enabled']) { unset($_SESSION['oc_portal']); fail(401,'O acesso ao portal foi encerrado. Fale com a clínica.','unauthenticated'); }
    $scope=['schedule','activities','documents']; $holder=$a['holder'];
    if ($holder==='guardian') {
        $ctx=['tenant_id'=>(int)$a['tenant_id'],'tenant'=>['timezone'=>$a['timezone']]]; $link=guardianActive($ctx,(int)$a['patient_id'],(int)$a['guardian_id']);
        if (!$link) { unset($_SESSION['oc_portal']); fail(401,'O vínculo de responsável foi encerrado ou está fora da vigência. Fale com a clínica.','unauthenticated'); }
        $scope=array_values(array_intersect($scope,$link['scope']));
    }
    $_SESSION['oc_portal']['last']=time();
    return ['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'holder'=>$holder,'guardian_id'=>$a['guardian_id']?(int)$a['guardian_id']:null,'scope'=>$scope,'tenant'=>['tenant_name'=>$a['tenant_name'],'timezone'=>$a['timezone']],'id'=>null];
}
function portalScope(array $p,string $scope): void { if (!in_array($scope,$p['scope'],true)) fail(403,'Este acesso não inclui esta área. Fale com a clínica.','forbidden'); }
function portalGuard(array $p,string $method): void {
    $a=access($p['tenant_id']); if ($a['blocked']) fail(402,'O portal desta clínica está indisponível no momento.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'O portal está em modo somente leitura.','subscription_readonly');
}
function portalLogin(array $a): void {
    unset($_SESSION['token'],$_SESSION['oc_tenant']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32));
    $_SESSION['oc_portal']=['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'started'=>time(),'last'=>time()];
    query('UPDATE oc_portal_accounts SET last_login_at=?,failed_logins=0,locked_until=NULL WHERE id=?',[now(),$a['id']]);
}
/** Rotas do paciente (sem sessão da equipe). */
function portalRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='portal/activate' && $method==='POST') {
        $d=body(); $token=text($d,'token',20,128); authLimit('oc-portal-activate',$_SERVER['REMOTE_ADDR']??'',10); $password=passwordValue($d);
        return tx(null,function() use($token,$password) {
            $a=row("SELECT * FROM oc_portal_accounts WHERE invite_hash=? FOR UPDATE",[hash('sha256',$token)]);
            if (!$a || $a['status']==='revoked' || !$a['invite_expires_at'] || $a['invite_expires_at']<now()) fail(422,'Convite inválido ou expirado. Peça um novo convite à clínica.','invalid_invite');
            query("UPDATE oc_portal_accounts SET password_hash=?,status='active',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE id=?",[passwordHash($password),now(),$a['id']]);
            portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'activated'); return ['active'=>true,'csrf'=>$_SESSION['csrf']];
        });
    }
    if ($route==='portal/login' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); $password=(string)($d['password']??'');
        authLimit('oc-portal-login',$email.'|'.($_SERVER['REMOTE_ADDR']??''),8);
        $choice=idOrNull($d['account_id']??null); $match=[];
        foreach (rows("SELECT a.*,t.name tenant_name FROM oc_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.email=? AND a.status='active' AND t.status='active'",[$email]) as $a) {
            if ($a['locked_until'] && $a['locked_until']>now()) continue;
            if ($a['password_hash'] && password_verify($password,$a['password_hash'])) $match[]=$a;
            else query('UPDATE oc_portal_accounts SET failed_logins=failed_logins+1,locked_until=IF(failed_logins+1>=10,?,locked_until) WHERE id=?',[gmdate('Y-m-d H:i:s',time()+900),$a['id']]);
        }
        if (!$match) fail(401,'E-mail ou senha inválidos.','invalid_credentials');
        if (count($match)>1 && !$choice) return ['choose'=>array_map(fn($a)=>['account_id'=>(int)$a['id'],'clinic'=>$a['tenant_name']],$match)];
        $a=$choice?(array_values(array_filter($match,fn($x)=>(int)$x['id']===$choice))[0]??fail(401,'E-mail ou senha inválidos.','invalid_credentials')):$match[0];
        if (!tenantSettings((int)$a['tenant_id'])['portal_enabled']) fail(403,'O portal desta clínica está desativado.','portal_disabled');
        portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'login'); return ['logged_in'=>true,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='portal/logout' && $method==='POST') { unset($_SESSION['oc_portal']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['logged_out'=>true,'csrf'=>$_SESSION['csrf']]; }
    $p=portalSession(); portalGuard($p,$method); $t=$p['tenant_id']; $pid=$p['patient_id'];
    if ($route==='portal/me' && $method==='GET') {
        $pt=row('SELECT name FROM oc_patients WHERE tenant_id=? AND id=?',[$t,$pid]); $g=$p['guardian_id']?row('SELECT name FROM oc_guardians WHERE tenant_id=? AND id=?',[$t,$p['guardian_id']]):null;
        return ['name'=>$pt['name'],'clinic'=>$p['tenant']['tenant_name'],'holder'=>$p['holder'],'guardian_name'=>$g['name']??null,'scope'=>$p['scope']];
    }
    if ($route==='portal/appointments' && $method==='GET') {
        portalScope($p,'schedule');
        $items=rows("SELECT a.start_at,a.end_at,a.status,a.mode,a.meeting_url,a.location,u.name professional_name,s.name service_name FROM oc_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN oc_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE a.tenant_id=? AND a.patient_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','completed') AND a.start_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 DAY) ORDER BY a.start_at DESC LIMIT 50",[$t,$pid]);
        foreach ($items as &$i) if ($i['start_at']<now() || $i['status']==='completed') $i['meeting_url']='';
        return ['items'=>$items];
    }
    if ($route==='portal/assignments' && $method==='GET') { portalScope($p,'activities'); portalAudit($p,'assignments_viewed'); return ['items'=>assignmentRows($p+['tenant_id'=>$t],$pid,true),'adherence_labels'=>ADHERENCE]; }
    if (preg_match('#^portal/assignments/(\d+)/adherence$#',$route,$m) && $method==='POST') {
        portalScope($p,'activities'); $d=body(); authLimit('oc-portal-entry',(string)$p['account_id'],120);
        return tx($t,function() use($p,$t,$pid,$m,$d) {
            $s=row("SELECT * FROM oc_assignments WHERE tenant_id=? AND id=? AND patient_id=? AND portal_visible=1 FOR UPDATE",[$t,integer($m[1]),$pid]); if (!$s) fail(404,'Atividade não encontrada.','not_found');
            $id=adherenceSave($p,$s,$d,'portal',$p['account_id']); portalAudit($p,'adherence_recorded',null,['assignment_id'=>(int)$s['id']]); return ['id'=>$id];
        });
    }
    if (preg_match('#^portal/files/(\d+)$#',$route,$m) && $method==='GET') {
        portalScope($p,'activities');
        $x=row("SELECT f.* FROM oc_attachments f WHERE f.tenant_id=? AND f.id=? AND f.patient_id IS NULL AND f.deleted_at IS NULL AND EXISTS (SELECT 1 FROM oc_assignments s WHERE s.tenant_id=f.tenant_id AND s.activity_id=f.activity_id AND s.patient_id=? AND s.portal_visible=1 AND s.status='active')",[$t,integer($m[1]),$pid]);
        if (!$x) fail(404,'Arquivo não encontrado.','not_found');
        $cipher=file_get_contents(config()['storage'].'/oc-files/'.$x['storage_name'].'.vault'); if ($cipher===false || !hash_equals($x['ciphertext_hash'],hash('sha256',$cipher))) throw new \RuntimeException('file-integrity');
        portalAudit($p,'file_viewed',null,['attachment_id'=>(int)$x['id']]); header("Content-Security-Policy: default-src 'none'; sandbox");
        sendFile(decrypt($cipher,"$t:oc_attachment:".$x['id']),$x['mime'],'material-'.$x['id'].'.'.(['application/pdf'=>'pdf','image/jpeg'=>'jpg'][$x['mime']]??'bin'),true);
    }
    if ($route==='portal/documents' && $method==='GET') { portalScope($p,'documents'); return ['items'=>rows("SELECT id,title,kind,portal_released_at FROM oc_documents WHERE tenant_id=? AND patient_id=? AND portal_released_at IS NOT NULL AND voided_at IS NULL AND status='issued' ORDER BY portal_released_at DESC",[$t,$pid])]; }
    if (preg_match('#^portal/documents/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        portalScope($p,'documents');
        $doc=row("SELECT d.*,u.name author_name,mm.professional_registration reg FROM oc_documents d JOIN users u ON u.id=d.author_id LEFT JOIN oc_memberships mm ON mm.tenant_id=d.tenant_id AND mm.user_id=d.author_id WHERE d.tenant_id=? AND d.id=? AND d.patient_id=? AND d.portal_released_at IS NOT NULL AND d.voided_at IS NULL AND d.status='issued'",[$t,integer($m[1]),$pid]);
        if (!$doc) fail(404,'Documento não encontrado.','not_found');
        $text=decrypt($doc['encrypted_body'],"$t:oc_document:".$doc['id'].':'.$doc['version']); portalAudit($p,'document_pdf',null,['document_id'=>(int)$doc['id']]);
        sendFile(pdfBytes('<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($p['tenant']['tenant_name']).'</p><div style="white-space:pre-wrap">'.esc($text).'</div><p style="margin-top:20px">'.esc($doc['author_name']).($doc['reg']?' · '.esc($doc['reg']):'').'</p><p class="muted">Documento sem assinatura digital qualificada.</p>'),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
/** Rotas da equipe para o portal: contas por paciente (paciente ou responsável vinculado), convite e revogação. */
function portalStaffRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (preg_match('#^patients/(\d+)/portal$#',$route,$m) && $method==='GET') {
        $pt=owned($c,'oc_patients',$m[1],'Paciente'); $p=(int)$pt['id']; clinicalAccess($c,$p,'portal.manage');
        return ['accounts'=>rows('SELECT a.id,a.email,a.holder,a.guardian_id,g.name guardian_name,a.status,a.last_login_at,a.invite_expires_at,a.created_at FROM oc_portal_accounts a LEFT JOIN oc_guardians g ON g.tenant_id=a.tenant_id AND g.id=a.guardian_id WHERE a.tenant_id=? AND a.patient_id=? ORDER BY a.id',[$t,$p]),'enabled'=>(bool)tenantSettings($t)['portal_enabled'],
            'consent'=>(bool)scalar("SELECT granted FROM oc_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$p]),'minor'=>$pt['birth_date'] && $pt['birth_date']>(new \DateTimeImmutable(today($c)))->modify('-18 years')->format('Y-m-d'),
            'guardians'=>array_values(array_filter(guardianLinks($c,$p),fn($g)=>$g['active']))];
    }
    if (preg_match('#^patients/(\d+)/portal/invite$#',$route,$m) && $method==='POST') {
        $patient=owned($c,'oc_patients',$m[1],'Paciente'); clinicalAccess($c,(int)$patient['id'],'portal.manage'); $d=body();
        if (!tenantSettings($t)['portal_enabled']) fail(422,'Ative o portal do paciente em Configurações.');
        if (!scalar("SELECT granted FROM oc_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$patient['id']])) fail(422,'Registre o consentimento para uso do portal antes do convite.','consent_required');
        $holder=choice($d['holder']??'patient',['patient','guardian']); $guardian=null;
        $minor=$patient['birth_date'] && $patient['birth_date']>(new \DateTimeImmutable(today($c)))->modify('-18 years')->format('Y-m-d');
        if ($holder==='patient' && $minor) fail(422,'Paciente menor de idade: o acesso é do responsável vinculado.','guardian_required');
        if ($holder==='guardian') { $guardian=integer($d['guardian_id']??0); if (!guardianActive($c,(int)$patient['id'],$guardian)) fail(422,'Escolha um responsável com vínculo vigente.','guardian_required'); }
        $email=strtolower(text($d,'email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
        $token=bin2hex(random_bytes(24));
        return write($c,function() use($c,$t,$patient,$email,$token,$holder,$guardian) {
            $old=row('SELECT * FROM oc_portal_accounts WHERE tenant_id=? AND patient_id=? AND email=? FOR UPDATE',[$t,$patient['id'],$email]); $exp=gmdate('Y-m-d H:i:s',time()+7*86400);
            if ($old) query("UPDATE oc_portal_accounts SET holder=?,guardian_id=?,invite_hash=?,invite_expires_at=?,status=IF(status='revoked','invited',status),password_hash=IF(status='revoked',NULL,password_hash),updated_at=? WHERE id=?",[$holder,$guardian,hash('sha256',$token),$exp,now(),$old['id']]);
            else insert('oc_portal_accounts',['tenant_id'=>$t,'patient_id'=>$patient['id'],'email'=>$email,'holder'=>$holder,'guardian_id'=>$guardian,'invite_hash'=>hash('sha256',$token),'invite_expires_at'=>$exp,'created_by'=>$c['id']]);
            trail($c,'portal.invited','oc_patient',(int)$patient['id'],['holder'=>$holder,'guardian_id'=>$guardian]);
            return ['token'=>$token,'expires_at'=>$exp,'path'=>'occupational/portal/#convite='.$token,'note'=>'Envie o link por um canal autorizado. Ele vale por 7 dias e só pode ser usado uma vez.'];
        });
    }
    if (preg_match('#^portal-accounts/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        return write($c,function() use($c,$t,$m) { $a=lockOwned($c,'oc_portal_accounts',(int)$m[1],'Acesso'); clinicalAccess($c,(int)$a['patient_id'],'portal.manage');
            query("UPDATE oc_portal_accounts SET status='revoked',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$a['id']]); trail($c,'portal.revoked','oc_patient',(int)$a['patient_id'],['account_id'=>(int)$a['id']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
