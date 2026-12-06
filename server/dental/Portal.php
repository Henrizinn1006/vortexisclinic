<?php
declare(strict_types=1);
// Portal do paciente (opcional): autenticação própria, convite de uso único, titular ou representante autorizado (escopo do paciente, revogável).
// Mostra apenas próximos horários, documentos liberados pela clínica e orçamentos apresentados com visibilidade no portal.
// Prontuário, odontograma e anotações internas nunca são expostos.
namespace VC\DT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Treatment.php';
require_once __DIR__.'/Schedule.php';
require_once dirname(__DIR__).'/app/Auth.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt,tx,audit,authLimit,passwordValue,passwordHash};

const PORTAL_IDLE=1800; const PORTAL_MAX=43200;
function portalAudit(array $p,string $action,?int $id=null,array $details=[]): void { audit('dt.portal.'.$action,'dt_portal_account',$id??$p['account_id'],$details,['id'=>null,'tenant_id'=>$p['tenant_id']]); }
/** Sessão do paciente: separada da sessão da equipe, com expiração por inatividade e revogação verificada a cada requisição. */
function portalSession(): array {
    $s=$_SESSION['dt_portal']??null;
    if (!is_array($s) || $s['last']<time()-PORTAL_IDLE || $s['started']<time()-PORTAL_MAX) { unset($_SESSION['dt_portal']); fail(401,'Entre no portal para continuar.','unauthenticated'); }
    $a=row("SELECT a.*,t.status tenant_status,t.name tenant_name,t.timezone FROM dt_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.id=? AND a.tenant_id=? AND a.patient_id=?",[$s['account_id'],$s['tenant_id'],$s['patient_id']]);
    if (!$a || $a['status']!=='active' || $a['tenant_status']!=='active' || !tenantSettings((int)$a['tenant_id'])['portal_enabled']) { unset($_SESSION['dt_portal']); fail(401,'O acesso ao portal foi encerrado. Fale com a clínica.','unauthenticated'); }
    $_SESSION['dt_portal']['last']=time();
    return ['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'holder'=>$a['holder'],'representative_name'=>$a['representative_name'],'relation'=>$a['relation'],'tenant'=>['tenant_name'=>$a['tenant_name'],'timezone'=>$a['timezone']],'id'=>null,'name'=>$a['holder']==='patient'?'Paciente (portal)':'Representante (portal)'];
}
function portalGuard(array $p,string $method): void {
    $a=access($p['tenant_id']); if ($a['blocked']) fail(402,'O portal desta clínica está indisponível no momento.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'O portal está em modo somente leitura.','subscription_readonly');
}
function portalLogin(array $a): void {
    unset($_SESSION['token'],$_SESSION['dt_tenant']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32));
    $_SESSION['dt_portal']=['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'started'=>time(),'last'=>time()];
    query('UPDATE dt_portal_accounts SET last_login_at=?,failed_logins=0,locked_until=NULL WHERE id=?',[now(),$a['id']]);
}
/** Rotas do paciente (sem sessão da equipe). */
function portalRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='portal/activate' && $method==='POST') {
        $d=body(); $token=text($d,'token',20,128); authLimit('dt-portal-activate',$_SERVER['REMOTE_ADDR']??'',10); $password=passwordValue($d);
        return tx(null,function() use($token,$password) {
            $a=row("SELECT * FROM dt_portal_accounts WHERE invite_hash=? FOR UPDATE",[hash('sha256',$token)]);
            if (!$a || $a['status']==='revoked' || !$a['invite_expires_at'] || $a['invite_expires_at']<now()) fail(422,'Convite inválido ou expirado. Peça um novo convite à clínica.','invalid_invite');
            query("UPDATE dt_portal_accounts SET password_hash=?,status='active',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE id=?",[passwordHash($password),now(),$a['id']]);
            portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'activated'); return ['active'=>true,'csrf'=>$_SESSION['csrf']];
        });
    }
    if ($route==='portal/login' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); $password=(string)($d['password']??'');
        authLimit('dt-portal-login',$email.'|'.($_SERVER['REMOTE_ADDR']??''),8);
        $choice=idOrNull($d['account_id']??null); $match=[];
        foreach (rows("SELECT a.*,t.name tenant_name FROM dt_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.email=? AND a.status='active' AND t.status='active'",[$email]) as $a) {
            if ($a['locked_until'] && $a['locked_until']>now()) continue;
            if ($a['password_hash'] && password_verify($password,$a['password_hash'])) $match[]=$a;
            else query('UPDATE dt_portal_accounts SET failed_logins=failed_logins+1,locked_until=IF(failed_logins+1>=10,?,locked_until) WHERE id=?',[gmdate('Y-m-d H:i:s',time()+900),$a['id']]);
        }
        if (!$match) fail(401,'E-mail ou senha inválidos.','invalid_credentials');
        if (count($match)>1 && !$choice) return ['choose'=>array_map(fn($a)=>['account_id'=>(int)$a['id'],'clinic'=>$a['tenant_name']],$match)];
        $a=$choice?(array_values(array_filter($match,fn($x)=>(int)$x['id']===$choice))[0]??fail(401,'E-mail ou senha inválidos.','invalid_credentials')):$match[0];
        if (!tenantSettings((int)$a['tenant_id'])['portal_enabled']) fail(403,'O portal desta clínica está desativado.','portal_disabled');
        portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'login'); return ['logged_in'=>true,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='portal/logout' && $method==='POST') { unset($_SESSION['dt_portal']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['logged_out'=>true,'csrf'=>$_SESSION['csrf']]; }
    $p=portalSession(); portalGuard($p,$method); $t=$p['tenant_id']; $pid=$p['patient_id'];
    if ($route==='portal/me' && $method==='GET') {
        $pt=row('SELECT name FROM dt_patients WHERE tenant_id=? AND id=?',[$t,$pid]);
        return ['name'=>$pt['name'],'clinic'=>$p['tenant']['tenant_name'],'holder'=>$p['holder'],'representative_name'=>$p['representative_name'],'relation'=>$p['relation']];
    }
    if ($route==='portal/appointments' && $method==='GET') {
        return ['items'=>rows("SELECT a.start_at,a.end_at,a.status,a.purpose,u.name professional_name,s.name procedure_name FROM dt_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN dt_procedures s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE a.tenant_id=? AND a.patient_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','completed') AND a.start_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 DAY) ORDER BY a.start_at DESC LIMIT 50",[$t,$pid]),'purposes'=>PURPOSES];
    }
    if ($route==='portal/documents' && $method==='GET') {
        return ['items'=>rows("SELECT id,title,kind,created_at,portal_released_at FROM dt_documents WHERE tenant_id=? AND patient_id=? AND portal_released_at IS NOT NULL AND voided_at IS NULL AND status='issued' ORDER BY portal_released_at DESC",[$t,$pid])];
    }
    if (preg_match('#^portal/documents/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        $doc=row("SELECT * FROM dt_documents WHERE tenant_id=? AND id=? AND patient_id=? AND portal_released_at IS NOT NULL AND voided_at IS NULL AND status='issued'",[$t,integer($m[1]),$pid]); if (!$doc) fail(404,'Documento não encontrado.','not_found');
        $body=decrypt($doc['encrypted_body'],"$t:dt_document:".$doc['id'].':'.$doc['version']);
        portalAudit($p,'document_pdf',null,['document_id'=>(int)$doc['id']]);
        sendFile(pdfBytes('<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($p['tenant']['tenant_name']).'</p><div class="box">'.nl2br(esc($body)).'</div>'),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    if ($route==='portal/quotes' && $method==='GET') {
        return ['items'=>array_map(fn($q)=>['id'=>(int)$q['id'],'number'=>(int)$q['number'],'title'=>$q['title'],'status'=>$q['status'],'status_label'=>QUOTE_STATUS[$q['status']],'valid_until'=>$q['valid_until'],'subtotal'=>$q['subtotal'],'discount'=>$q['discount'],'accepted_total'=>$q['accepted_total'],'payment_terms'=>$q['payment_terms'],'installments'=>(int)$q['installments'],
            'items'=>array_map(fn($i)=>['description'=>$i['description'],'tooth'=>$i['tooth'],'surfaces'=>$i['surfaces'],'quantity'=>(int)$i['quantity'],'line_total'=>dec(lineCents($i)),'accepted'=>$i['accepted']===null?null:(bool)$i['accepted']],quoteItems($p,(int)$q['id']))],
            rows("SELECT * FROM dt_quotes WHERE tenant_id=? AND patient_id=? AND portal_visible=1 AND status IN ('presented','accepted','partially_accepted','expired') ORDER BY id DESC",[$t,$pid]))];
    }
    if (preg_match('#^portal/quotes/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        $q=row("SELECT * FROM dt_quotes WHERE tenant_id=? AND id=? AND patient_id=? AND portal_visible=1 AND status IN ('presented','accepted','partially_accepted','expired')",[$t,integer($m[1]),$pid]); if (!$q) fail(404,'Orçamento não encontrado.','not_found');
        portalAudit($p,'quote_pdf',null,['quote_id'=>(int)$q['id']]); sendFile(pdfBytes(quotePdf($p,$q)),'application/pdf','orcamento-'.$q['number'].'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
/** Rotas da equipe: contas do portal (titular e representantes), convite e revogação. */
function portalStaffRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (preg_match('#^patients/(\d+)/portal$#',$route,$m) && $method==='GET') {
        $p=owned($c,'dt_patients',$m[1],'Paciente'); clinicalAccess($c,(int)$p['id'],'portal.manage');
        return ['accounts'=>rows('SELECT id,email,holder,representative_name,relation,status,last_login_at,invite_expires_at,created_at FROM dt_portal_accounts WHERE tenant_id=? AND patient_id=? ORDER BY id',[$t,$p['id']]),'enabled'=>(bool)tenantSettings($t)['portal_enabled'],
            'consent'=>(bool)scalar("SELECT granted FROM dt_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$p['id']]),'minor'=>$p['birth_date'] && $p['birth_date']>(new \DateTimeImmutable(today($c)))->modify('-18 years')->format('Y-m-d'),
            'released_documents'=>(int)scalar('SELECT COUNT(*) FROM dt_documents WHERE tenant_id=? AND patient_id=? AND portal_released_at IS NOT NULL AND voided_at IS NULL',[$t,$p['id']])];
    }
    if (preg_match('#^patients/(\d+)/portal/invite$#',$route,$m) && $method==='POST') {
        $patient=owned($c,'dt_patients',$m[1],'Paciente'); clinicalAccess($c,(int)$patient['id'],'portal.manage'); $d=body();
        if (!tenantSettings($t)['portal_enabled']) fail(422,'Ative o portal do paciente em Configurações.');
        if (!scalar("SELECT granted FROM dt_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$patient['id']])) fail(422,'Registre o consentimento para uso do portal antes do convite.','consent_required');
        $email=strtolower(text($d,'email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
        $holder=choice($d['holder']??'patient',['patient','representative']); $rep=$holder==='representative'?text($d,'representative_name',2,160):''; $rel=$holder==='representative'?text($d,'relation',2,80):'';
        $minor=$patient['birth_date'] && $patient['birth_date']>(new \DateTimeImmutable(today($c)))->modify('-18 years')->format('Y-m-d');
        if ($minor && $holder==='patient') fail(422,'Paciente menor de idade: o acesso ao portal é dado ao representante legal.','representative_required');
        $token=bin2hex(random_bytes(24));
        return write($c,function() use($c,$t,$patient,$email,$token,$holder,$rep,$rel) {
            $old=row('SELECT * FROM dt_portal_accounts WHERE tenant_id=? AND patient_id=? AND email=? FOR UPDATE',[$t,$patient['id'],$email]); $exp=gmdate('Y-m-d H:i:s',time()+7*86400);
            if ($old) query("UPDATE dt_portal_accounts SET holder=?,representative_name=?,relation=?,invite_hash=?,invite_expires_at=?,status=IF(status='revoked','invited',status),password_hash=IF(status='revoked',NULL,password_hash),updated_at=? WHERE id=?",[$holder,$rep,$rel,hash('sha256',$token),$exp,now(),$old['id']]);
            else insert('dt_portal_accounts',['tenant_id'=>$t,'patient_id'=>$patient['id'],'email'=>$email,'holder'=>$holder,'representative_name'=>$rep,'relation'=>$rel,'invite_hash'=>hash('sha256',$token),'invite_expires_at'=>$exp,'created_by'=>$c['id']]);
            trail($c,'portal.invited','dt_patient',(int)$patient['id'],['holder'=>$holder]);
            return ['token'=>$token,'expires_at'=>$exp,'path'=>'dental/portal/#convite='.$token,'note'=>'Envie o link por um canal autorizado. Ele vale por 7 dias e só pode ser usado uma vez.'];
        });
    }
    if (preg_match('#^portal-accounts/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        return write($c,function() use($c,$t,$m) {
            $a=lockOwned($c,'dt_portal_accounts',(int)$m[1],'Acesso'); clinicalAccess($c,(int)$a['patient_id'],'portal.manage');
            query("UPDATE dt_portal_accounts SET status='revoked',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$a['id']]); trail($c,'portal.revoked','dt_portal_account',(int)$a['id']); return ['revoked'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
