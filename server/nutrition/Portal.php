<?php
declare(strict_types=1);
// Portal do paciente (opcional): autenticação própria, convite gerado pelo nutricionista e acesso somente a planos publicados,
// orientações e consultas do próprio paciente. Registros enviados pelo paciente ficam marcados como autorrelato.
// Notas internas do prontuário nunca são expostas.
namespace VC\NU;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/MealPlans.php';
require_once dirname(__DIR__).'/app/Auth.php';
use function VC\{fail,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt,tx,audit,authLimit,passwordValue,passwordHash};

const PORTAL_IDLE=1800; const PORTAL_MAX=43200;
function entryPurpose(int $t,int $id): string { return "$t:nu_portal_entry:$id"; }
function answerPurpose(int $t,int $id): string { return "$t:nu_portal_answer:$id"; }
function portalAudit(array $p,string $action,?int $id=null,array $details=[]): void { audit('nu.portal.'.$action,'nu_portal_account',$id??$p['account_id'],$details,['id'=>null,'tenant_id'=>$p['tenant_id']]); }
/** Sessão do paciente: separada da sessão da equipe, com expiração por inatividade e revogação verificada a cada requisição. */
function portalSession(): array {
    $s=$_SESSION['nu_portal']??null;
    if (!is_array($s) || $s['last']<time()-PORTAL_IDLE || $s['started']<time()-PORTAL_MAX) { unset($_SESSION['nu_portal']); fail(401,'Entre no portal para continuar.','unauthenticated'); }
    $a=row("SELECT a.*,t.status tenant_status,t.name tenant_name,t.timezone FROM nu_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.id=? AND a.tenant_id=? AND a.patient_id=?",[$s['account_id'],$s['tenant_id'],$s['patient_id']]);
    if (!$a || $a['status']!=='active' || $a['tenant_status']!=='active' || !tenantSettings((int)$a['tenant_id'])['portal_enabled']) { unset($_SESSION['nu_portal']); fail(401,'O acesso ao portal foi encerrado. Fale com a clínica.','unauthenticated'); }
    $_SESSION['nu_portal']['last']=time();
    return ['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'tenant'=>['tenant_name'=>$a['tenant_name'],'timezone'=>$a['timezone']],'id'=>null];
}
function portalGuard(array $p,string $method): void {
    $a=access($p['tenant_id']); if ($a['blocked']) fail(402,'O portal desta clínica está indisponível no momento.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'O portal está em modo somente leitura.','subscription_readonly');
}
function portalLogin(array $a): void {
    unset($_SESSION['token'],$_SESSION['nu_tenant']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32));
    $_SESSION['nu_portal']=['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'patient_id'=>(int)$a['patient_id'],'started'=>time(),'last'=>time()];
    query('UPDATE nu_portal_accounts SET last_login_at=?,failed_logins=0,locked_until=NULL WHERE id=?',[now(),$a['id']]);
}
function publishedForPatient(array $p): array {
    $out=[];
    foreach (rows("SELECT id,title,published_version FROM nu_meal_plans WHERE tenant_id=? AND patient_id=? AND status='published' AND published_version IS NOT NULL ORDER BY id DESC",[$p['tenant_id'],$p['patient_id']]) as $mp) {
        $v=row('SELECT published_at FROM nu_meal_plan_versions WHERE tenant_id=? AND plan_id=? AND version=?',[$p['tenant_id'],$mp['id'],$mp['published_version']]);
        $out[]=['id'=>(int)$mp['id'],'title'=>$mp['title'],'version'=>(int)$mp['published_version'],'published_at'=>$v['published_at']];
    }
    return $out;
}
/** Visão do paciente: somente o que vai para o plano entregue (sem alertas internos, fontes ou dados de auditoria). */
function patientView(array $snap): array {
    $item=fn($i)=>['name'=>$i['name'],'amount_label'=>$i['amount_label'],'preparation'=>$i['preparation'],'notes'=>$i['notes'],'substitutions'=>array_map(fn($s)=>['name'=>$s['name'],'amount_label'=>$s['amount_label']],$i['substitutions'])];
    return ['version'=>$snap['version'],'published_at'=>$snap['published_at'],'guidance'=>$snap['guidance'],'meals'=>array_map(fn($m)=>['name'=>$m['name'],'time'=>$m['time'],'notes'=>$m['notes'],'items'=>array_map($item,$m['items'])],$snap['meals'])];
}
function entryValue(string $kind,array $d): array {
    return match($kind) {
        'water'=>['ml'=>integer($d['ml']??0,1,20000)],
        'adherence'=>['level'=>choice($d['level']??'',['full','partial','none']),'note'=>text($d,'note',0,1000)],
        'question'=>['text'=>text($d,'text',3,2000)],
        'measure'=>['measure'=>choice($d['measure']??'weight_kg',['weight_kg','waist_cm']),'value'=>numberValue($d['value']??'',($d['measure']??'')==='waist_cm'?'Cintura':'Peso',1,500)??fail(422,'Informe o valor.'),'note'=>text($d,'note',0,300)],
    };
}
/** Rotas do paciente (sem sessão da equipe). */
function portalRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='portal/activate' && $method==='POST') {
        $d=body(); $token=text($d,'token',20,128); authLimit('nu-portal-activate',$_SERVER['REMOTE_ADDR']??'',10); $password=passwordValue($d);
        return tx(null,function() use($token,$password) {
            $a=row("SELECT * FROM nu_portal_accounts WHERE invite_hash=? FOR UPDATE",[hash('sha256',$token)]);
            if (!$a || $a['status']==='revoked' || !$a['invite_expires_at'] || $a['invite_expires_at']<now()) fail(422,'Convite inválido ou expirado. Peça um novo convite à clínica.','invalid_invite');
            query("UPDATE nu_portal_accounts SET password_hash=?,status='active',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE id=?",[passwordHash($password),now(),$a['id']]);
            portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'activated'); return ['active'=>true,'csrf'=>$_SESSION['csrf']];
        });
    }
    if ($route==='portal/login' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); $password=(string)($d['password']??'');
        authLimit('nu-portal-login',$email.'|'.($_SERVER['REMOTE_ADDR']??''),8);
        $choice=idOrNull($d['account_id']??null); $match=[];
        foreach (rows("SELECT a.*,t.name tenant_name FROM nu_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.email=? AND a.status='active' AND t.status='active'",[$email]) as $a) {
            if ($a['locked_until'] && $a['locked_until']>now()) continue;
            if ($a['password_hash'] && password_verify($password,$a['password_hash'])) $match[]=$a;
            else query('UPDATE nu_portal_accounts SET failed_logins=failed_logins+1,locked_until=IF(failed_logins+1>=10,?,locked_until) WHERE id=?',[gmdate('Y-m-d H:i:s',time()+900),$a['id']]);
        }
        if (!$match) fail(401,'E-mail ou senha inválidos.','invalid_credentials');
        if (count($match)>1 && !$choice) return ['choose'=>array_map(fn($a)=>['account_id'=>(int)$a['id'],'clinic'=>$a['tenant_name']],$match)];
        $a=$choice?(array_values(array_filter($match,fn($x)=>(int)$x['id']===$choice))[0]??fail(401,'E-mail ou senha inválidos.','invalid_credentials')):$match[0];
        if (!tenantSettings((int)$a['tenant_id'])['portal_enabled']) fail(403,'O portal desta clínica está desativado.','portal_disabled');
        portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'login'); return ['logged_in'=>true,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='portal/logout' && $method==='POST') { unset($_SESSION['nu_portal']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['logged_out'=>true,'csrf'=>$_SESSION['csrf']]; }
    $p=portalSession(); portalGuard($p,$method); $t=$p['tenant_id']; $pid=$p['patient_id'];
    if ($route==='portal/me' && $method==='GET') {
        $pt=row('SELECT name FROM nu_patients WHERE tenant_id=? AND id=?',[$t,$pid]);
        return ['name'=>$pt['name'],'clinic'=>$p['tenant']['tenant_name'],'plans'=>publishedForPatient($p)];
    }
    if (preg_match('#^portal/plans/(\d+)(/pdf)?$#',$route,$m) && $method==='GET') {
        $plan=row("SELECT * FROM nu_meal_plans WHERE tenant_id=? AND id=? AND patient_id=? AND status='published' AND published_version IS NOT NULL",[$t,integer($m[1]),$pid]);
        if (!$plan) fail(404,'Plano não encontrado.','not_found');
        $snap=snapshot($p,(int)$plan['id'],(int)$plan['published_version']);
        portalAudit($p,empty($m[2])?'plan_viewed':'plan_pdf',null,['plan_id'=>(int)$plan['id']]);
        if (!empty($m[2])) sendFile(pdfBytes(planPdf($p,$plan,$snap)),'application/pdf','plano-alimentar.pdf');
        return ['id'=>(int)$plan['id'],'title'=>$plan['title']]+patientView($snap);
    }
    if ($route==='portal/appointments' && $method==='GET') {
        $items=rows("SELECT a.start_at,a.end_at,a.status,a.mode,a.meeting_url,u.name professional_name,s.name service_name FROM nu_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN nu_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE a.tenant_id=? AND a.patient_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','completed') AND a.start_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 180 DAY) ORDER BY a.start_at DESC LIMIT 30",[$t,$pid]);
        foreach ($items as &$i) if ($i['start_at']<now() || $i['status']==='completed') $i['meeting_url']='';
        return ['items'=>$items];
    }
    if ($route==='portal/entries' && $method==='GET') {
        return ['items'=>array_map(fn($e)=>['id'=>(int)$e['id'],'kind'=>$e['kind'],'entry_on'=>$e['entry_on'],'created_at'=>$e['created_at'],'content'=>json_decode(decrypt($e['encrypted_payload'],entryPurpose($t,(int)$e['id'])),true),'answer'=>$e['encrypted_answer']?decrypt($e['encrypted_answer'],answerPurpose($t,(int)$e['id'])):null,'answered_at'=>$e['answered_at']],
            rows('SELECT * FROM nu_portal_entries WHERE tenant_id=? AND patient_id=? ORDER BY id DESC LIMIT 100',[$t,$pid]))];
    }
    if ($route==='portal/entries' && $method==='POST') {
        $d=body(); $kind=choice($d['kind']??'',['water','adherence','question','measure','diary']); authLimit('nu-portal-entry',(string)$p['account_id'],120);
        $tz=new \DateTimeZone($p['tenant']['timezone']); $today=(new \DateTimeImmutable('now',$tz))->format('Y-m-d'); $on=dateValue($d['entry_on']??$today); if ($on>$today) fail(422,'Data futura.');
        if ($kind==='diary') {
            $content=foodRecordContent($p,'diary',$d);
            return tx($t,function() use($p,$t,$pid,$on,$content) { $id=insert('nu_food_records',['tenant_id'=>$t,'patient_id'=>$pid,'kind'=>'diary','record_on'=>$on,'source'=>'portal','portal_account_id'=>$p['account_id'],'encrypted_payload'=>'pending']); query('UPDATE nu_food_records SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),foodRecordPurpose($t,$id)),$t,$id]); portalAudit($p,'diary_sent',null,['record_id'=>$id]); return ['id'=>$id,'self_report'=>true]; });
        }
        $content=entryValue($kind,$d);
        return tx($t,function() use($p,$t,$pid,$kind,$on,$content) { $id=insert('nu_portal_entries',['tenant_id'=>$t,'patient_id'=>$pid,'account_id'=>$p['account_id'],'kind'=>$kind,'entry_on'=>$on,'encrypted_payload'=>'pending']); query('UPDATE nu_portal_entries SET encrypted_payload=? WHERE tenant_id=? AND id=?',[encrypt(json($content),entryPurpose($t,$id)),$t,$id]); portalAudit($p,'entry_sent',null,['kind'=>$kind]); return ['id'=>$id,'self_report'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
/** Rotas da equipe para o portal: convite, revogação, leitura de autorrelatos e resposta a dúvidas. */
function portalStaffRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (preg_match('#^patients/(\d+)/portal$#',$route,$m) && $method==='GET') {
        $p=(int)owned($c,'nu_patients',$m[1],'Paciente')['id']; clinicalAccess($c,$p);
        $entries=array_map(fn($e)=>['id'=>(int)$e['id'],'kind'=>$e['kind'],'entry_on'=>$e['entry_on'],'created_at'=>$e['created_at'],'self_report'=>true,'content'=>json_decode(decrypt($e['encrypted_payload'],entryPurpose($t,(int)$e['id'])),true),'answer'=>$e['encrypted_answer']?decrypt($e['encrypted_answer'],answerPurpose($t,(int)$e['id'])):null,'answered_at'=>$e['answered_at'],'answered_by_name'=>$e['answered_by_name']],
            rows('SELECT e.*,u.name answered_by_name FROM nu_portal_entries e LEFT JOIN users u ON u.id=e.answered_by WHERE e.tenant_id=? AND e.patient_id=? ORDER BY e.id DESC LIMIT 200',[$t,$p]));
        return ['account'=>row('SELECT id,email,status,last_login_at,invite_expires_at,created_at FROM nu_portal_accounts WHERE tenant_id=? AND patient_id=?',[$t,$p]),'entries'=>$entries,'enabled'=>(bool)tenantSettings($t)['portal_enabled'],
            'consent'=>(bool)scalar("SELECT granted FROM nu_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$p])];
    }
    if (preg_match('#^patients/(\d+)/portal/(invite|revoke)$#',$route,$m) && $method==='POST') {
        $patient=owned($c,'nu_patients',$m[1],'Paciente'); clinicalAccess($c,(int)$patient['id'],'portal.manage'); $d=body();
        if ($m[2]==='invite') {
            if (!tenantSettings($t)['portal_enabled']) fail(422,'Ative o portal do paciente em Configurações.');
            if (!scalar("SELECT granted FROM nu_consents WHERE tenant_id=? AND patient_id=? AND kind='portal' AND revoked_at IS NULL ORDER BY id DESC LIMIT 1",[$t,$patient['id']])) fail(422,'Registre o consentimento do paciente para uso do portal antes do convite.','consent_required');
            $email=strtolower(text($d,'email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
            $token=bin2hex(random_bytes(24));
            return write($c,function() use($c,$t,$patient,$email,$token) {
                $old=row('SELECT * FROM nu_portal_accounts WHERE tenant_id=? AND patient_id=? FOR UPDATE',[$t,$patient['id']]);
                $exp=gmdate('Y-m-d H:i:s',time()+7*86400);
                if ($old) query("UPDATE nu_portal_accounts SET email=?,invite_hash=?,invite_expires_at=?,status=IF(status='revoked','invited',status),password_hash=IF(status='revoked',NULL,password_hash),updated_at=? WHERE id=?",[$email,hash('sha256',$token),$exp,now(),$old['id']]);
                else insert('nu_portal_accounts',['tenant_id'=>$t,'patient_id'=>$patient['id'],'email'=>$email,'invite_hash'=>hash('sha256',$token),'invite_expires_at'=>$exp,'created_by'=>$c['id']]);
                trail($c,'portal.invited','nu_patient',(int)$patient['id']);
                return ['token'=>$token,'expires_at'=>$exp,'path'=>'nutrition/portal/#convite='.$token,'note'=>'Envie o link ao paciente por um canal autorizado. Ele vale por 7 dias e só pode ser usado uma vez.'];
            });
        }
        return write($c,function() use($c,$t,$patient) { query("UPDATE nu_portal_accounts SET status='revoked',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE tenant_id=? AND patient_id=?",[now(),$t,$patient['id']]); trail($c,'portal.revoked','nu_patient',(int)$patient['id']); return ['revoked'=>true]; });
    }
    if (preg_match('#^portal-entries/(\d+)/answer$#',$route,$m) && $method==='POST') {
        $d=body(); $answer=text($d,'answer',2,2000);
        return write($c,function() use($c,$t,$m,$answer) {
            $e=lockOwned($c,'nu_portal_entries',(int)$m[1],'Mensagem'); clinicalAccess($c,(int)$e['patient_id'],'portal.manage');
            if ($e['kind']!=='question') fail(422,'Somente dúvidas recebem resposta.'); if ($e['answered_at']) fail(409,'Esta dúvida já foi respondida.');
            query('UPDATE nu_portal_entries SET encrypted_answer=?,answered_at=?,answered_by=? WHERE tenant_id=? AND id=?',[encrypt($answer,answerPurpose($t,(int)$e['id'])),now(),$c['id'],$t,$e['id']]);
            trail($c,'portal.answered','nu_portal_entry',(int)$e['id']); return ['answered'=>true];
        });
    }
    fail(404,'Operação não encontrada.');
}
