<?php
declare(strict_types=1);
// Portal do tutor (opcional): autenticação própria, convite temporário gerado pela equipe, uma conta por tutor.
// O tutor vê somente os animais com vínculo ativo (vigência e escopo verificados a cada requisição): agenda, carteira de vacinação e preventivos,
// documentos liberados explicitamente pelo veterinário e pedidos de retorno (a recepção agenda; nada é marcado sozinho).
// Prontuário, atendimentos, exames, internação e anexos nunca são publicados. Revogação do vínculo ou da conta vale na próxima requisição.
namespace VC\VT;

require_once __DIR__.'/Domain.php';
require_once __DIR__.'/Patients.php';
require_once dirname(__DIR__).'/app/Auth.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,body,text,integer,choice,dateValue,encrypt,decrypt,tx,audit,authLimit,passwordValue,passwordHash};

const PORTAL_IDLE=1800; const PORTAL_MAX=43200;
function portalAudit(array $p,string $action,?int $id=null,array $details=[]): void { audit('vt.portal.'.$action,'vt_portal_account',$id??$p['account_id'],$details,['id'=>null,'tenant_id'=>$p['tenant_id']]); }
/** Sessão do tutor: separada da sessão da equipe, com expiração por inatividade e revogação verificada a cada requisição. */
function portalSession(): array {
    $s=$_SESSION['vt_portal']??null;
    if (!is_array($s) || $s['last']<time()-PORTAL_IDLE || $s['started']<time()-PORTAL_MAX) { unset($_SESSION['vt_portal']); fail(401,'Entre no portal para continuar.','unauthenticated'); }
    $a=row("SELECT a.*,t.status tenant_status,t.name tenant_name,t.timezone,g.name tutor_name FROM vt_portal_accounts a JOIN tenants t ON t.id=a.tenant_id JOIN vt_tutors g ON g.tenant_id=a.tenant_id AND g.id=a.tutor_id WHERE a.id=? AND a.tenant_id=?",[$s['account_id'],$s['tenant_id']]);
    if (!$a || $a['status']!=='active' || $a['tenant_status']!=='active' || !tenantSettings((int)$a['tenant_id'])['portal_enabled']) { unset($_SESSION['vt_portal']); fail(401,'O acesso ao portal foi encerrado. Fale com a clínica.','unauthenticated'); }
    $_SESSION['vt_portal']['last']=time();
    $ctx=['tenant_id'=>(int)$a['tenant_id'],'tenant'=>['timezone'=>$a['timezone']]];
    // Animais visíveis: vínculo ativo, autorizado a receber informações, consentimento de portal registrado. Escopo por animal.
    $animals=[];
    foreach (rows("SELECT DISTINCT l.animal_id FROM vt_animal_tutors l JOIN vt_animals x ON x.tenant_id=l.tenant_id AND x.id=l.animal_id WHERE l.tenant_id=? AND l.tutor_id=? AND l.revoked_at IS NULL AND x.status IN ('active','archived','deceased')",[$a['tenant_id'],$a['tutor_id']]) as $r) {
        $link=tutorActive($ctx,(int)$r['animal_id'],(int)$a['tutor_id']); if (!$link || !$link['can_receive_info']) continue;
        if (!consentGranted($ctx,(int)$r['animal_id'],'portal')) continue;
        $animals[(int)$r['animal_id']]=array_values(array_intersect(['schedule','vaccines','documents','returns'],$link['scope']));
    }
    return ['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'tutor_id'=>(int)$a['tutor_id'],'tutor_name'=>$a['tutor_name'],'animals'=>$animals,'tenant'=>['tenant_name'=>$a['tenant_name'],'timezone'=>$a['timezone']],'id'=>null];
}
/** Confere animal e escopo no servidor; o id enviado pelo cliente nunca é confiado sozinho. */
function portalAnimal(array $p,mixed $id,string $scope): int {
    $id=integer($id); if (!isset($p['animals'][$id]) || !in_array($scope,$p['animals'][$id],true)) fail(403,'Este acesso não inclui este animal ou esta área. Fale com a clínica.','forbidden'); return $id;
}
function portalGuard(array $p,string $method): void {
    $a=access($p['tenant_id']); if ($a['blocked']) fail(402,'O portal desta clínica está indisponível no momento.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'O portal está em modo somente leitura.','subscription_readonly');
}
function portalLogin(array $a): void {
    unset($_SESSION['token'],$_SESSION['vt_tenant']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32));
    $_SESSION['vt_portal']=['account_id'=>(int)$a['id'],'tenant_id'=>(int)$a['tenant_id'],'started'=>time(),'last'=>time()];
    query('UPDATE vt_portal_accounts SET last_login_at=?,failed_logins=0,locked_until=NULL WHERE id=?',[now(),$a['id']]);
}
/** Rotas do tutor (sem sessão da equipe). */
function portalRoute(string $route,string $method): mixed {
    $m=[];
    if ($route==='portal/activate' && $method==='POST') {
        $d=body(); $token=text($d,'token',20,128); authLimit('vt-portal-activate',$_SERVER['REMOTE_ADDR']??'',10); $password=passwordValue($d);
        return tx(null,function() use($token,$password) {
            $a=row("SELECT * FROM vt_portal_accounts WHERE invite_hash=? FOR UPDATE",[hash('sha256',$token)]);
            if (!$a || $a['status']==='revoked' || !$a['invite_expires_at'] || $a['invite_expires_at']<now()) fail(422,'Convite inválido ou expirado. Peça um novo convite à clínica.','invalid_invite');
            query("UPDATE vt_portal_accounts SET password_hash=?,status='active',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE id=?",[passwordHash($password),now(),$a['id']]);
            portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'activated'); return ['active'=>true,'csrf'=>$_SESSION['csrf']];
        });
    }
    if ($route==='portal/login' && $method==='POST') {
        $d=body(); $email=strtolower(text($d,'email',3,254)); $password=(string)($d['password']??'');
        authLimit('vt-portal-login',$email.'|'.($_SERVER['REMOTE_ADDR']??''),8);
        $choice=idOrNull($d['account_id']??null); $match=[];
        foreach (rows("SELECT a.*,t.name tenant_name FROM vt_portal_accounts a JOIN tenants t ON t.id=a.tenant_id WHERE a.email=? AND a.status='active' AND t.status='active'",[$email]) as $a) {
            if ($a['locked_until'] && $a['locked_until']>now()) continue;
            if ($a['password_hash'] && password_verify($password,$a['password_hash'])) $match[]=$a;
            else query('UPDATE vt_portal_accounts SET failed_logins=failed_logins+1,locked_until=IF(failed_logins+1>=10,?,locked_until) WHERE id=?',[gmdate('Y-m-d H:i:s',time()+900),$a['id']]);
        }
        if (!$match) fail(401,'E-mail ou senha inválidos.','invalid_credentials');
        if (count($match)>1 && !$choice) return ['choose'=>array_map(fn($a)=>['account_id'=>(int)$a['id'],'clinic'=>$a['tenant_name']],$match)];
        $a=$choice?(array_values(array_filter($match,fn($x)=>(int)$x['id']===$choice))[0]??fail(401,'E-mail ou senha inválidos.','invalid_credentials')):$match[0];
        if (!tenantSettings((int)$a['tenant_id'])['portal_enabled']) fail(403,'O portal desta clínica está desativado.','portal_disabled');
        portalLogin($a); portalAudit(['tenant_id'=>(int)$a['tenant_id'],'account_id'=>(int)$a['id']],'login'); return ['logged_in'=>true,'csrf'=>$_SESSION['csrf']];
    }
    if ($route==='portal/logout' && $method==='POST') { unset($_SESSION['vt_portal']); session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['logged_out'=>true,'csrf'=>$_SESSION['csrf']]; }
    $p=portalSession(); portalGuard($p,$method); $t=$p['tenant_id'];
    if ($route==='portal/me' && $method==='GET') {
        $ids=array_keys($p['animals']); $list=$ids?rows('SELECT a.id,a.name,s.name species FROM vt_animals a JOIN vt_species s ON s.tenant_id=a.tenant_id AND s.id=a.species_id WHERE a.tenant_id=? AND a.id IN ('.implode(',',array_map('intval',$ids)).') ORDER BY a.name',[$t]):[];
        return ['tutor_name'=>$p['tutor_name'],'clinic'=>$p['tenant']['tenant_name'],'animals'=>array_map(fn($a)=>$a+['scope'=>$p['animals'][(int)$a['id']]],$list)];
    }
    if ($route==='portal/appointments' && $method==='GET') {
        $pid=portalAnimal($p,$_GET['animal_id']??0,'schedule');
        return ['items'=>rows("SELECT a.start_at,a.end_at,a.status,u.name professional_name,s.name service_name FROM vt_appointments a JOIN users u ON u.id=a.professional_id LEFT JOIN vt_services s ON s.tenant_id=a.tenant_id AND s.id=a.service_id WHERE a.tenant_id=? AND a.animal_id=? AND a.kind='appointment' AND a.status IN ('scheduled','confirmed','completed') AND a.start_at>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 DAY) ORDER BY a.start_at DESC LIMIT 50",[$t,$pid])];
    }
    // Carteira de vacinação e preventivos: aplicações registradas e previsões definidas pelo veterinário (identificadas como previsão).
    if ($route==='portal/vaccines' && $method==='GET') {
        $pid=portalAnimal($p,$_GET['animal_id']??0,'vaccines');
        return ['items'=>rows("SELECT category,name,status,planned_on,applied_on,manufacturer,lot,next_due_on FROM vt_preventive_events WHERE tenant_id=? AND animal_id=? AND status IN ('planned','applied') ORDER BY COALESCE(applied_on,planned_on) DESC",[$t,$pid])];
    }
    // Pedido de retorno: registra preferência; a clínica responde agendando ou recusando.
    if ($route==='portal/returns' && $method==='GET') { $pid=portalAnimal($p,$_GET['animal_id']??0,'returns'); return ['items'=>rows("SELECT r.id,r.preference,r.status,r.created_at,a.start_at FROM vt_return_requests r LEFT JOIN vt_appointments a ON a.tenant_id=r.tenant_id AND a.id=r.appointment_id WHERE r.tenant_id=? AND r.animal_id=? ORDER BY r.id DESC LIMIT 20",[$t,$pid])]; }
    if ($route==='portal/returns' && $method==='POST') {
        $d=body(); $pid=portalAnimal($p,$d['animal_id']??0,'returns'); $pref=text($d,'preference',3,300); authLimit('vt-portal-entry',(string)$p['account_id'],20);
        return tx($t,function() use($p,$t,$pid,$pref) {
            if (scalar("SELECT 1 FROM vt_return_requests WHERE tenant_id=? AND animal_id=? AND status='open'",[$t,$pid])) fail(409,'Já existe um pedido de retorno em aberto. A clínica entrará em contato.');
            $id=insert('vt_return_requests',['tenant_id'=>$t,'animal_id'=>$pid,'portal_account_id'=>$p['account_id'],'preference'=>$pref]); portalAudit($p,'return_requested',$id); return ['id'=>$id];
        });
    }
    if ($route==='portal/documents' && $method==='GET') { $pid=portalAnimal($p,$_GET['animal_id']??0,'documents'); return ['items'=>rows("SELECT id,title,kind,portal_released_at FROM vt_documents WHERE tenant_id=? AND animal_id=? AND portal_released_at IS NOT NULL AND voided_at IS NULL AND status='issued' ORDER BY portal_released_at DESC",[$t,$pid])]; }
    if (preg_match('#^portal/documents/(\d+)/pdf$#',$route,$m) && $method==='GET') {
        $doc=row("SELECT d.* FROM vt_documents d WHERE d.tenant_id=? AND d.id=? AND d.portal_released_at IS NOT NULL AND d.voided_at IS NULL AND d.status='issued'",[$t,integer($m[1])]);
        if (!$doc) fail(404,'Documento não encontrado.','not_found'); portalAnimal($p,$doc['animal_id'],'documents');
        $text=decrypt($doc['encrypted_body'],"$t:vt_document:".$doc['id'].':'.$doc['version']); portalAudit($p,'document_pdf',null,['document_id'=>(int)$doc['id']]);
        $pro=json_decode((string)$doc['professional_json'],true)?:[]; $an=row('SELECT name FROM vt_animals WHERE tenant_id=? AND id=?',[$t,$doc['animal_id']]);
        sendFile(pdfBytes('<h1>'.esc($doc['title']).'</h1><p class="muted">'.esc($p['tenant']['tenant_name']).' · Animal: '.esc($an['name']).' · Emitido em '.esc(brDate(substr((string)$doc['finalized_at'],0,10))).' · versão '.(int)$doc['version'].'</p><div style="white-space:pre-wrap">'.esc($text).'</div><p style="margin-top:20px">'.esc($pro['name']??'').(!empty($pro['crmv'])?' · CRMV '.esc($pro['crmv'].'/'.$pro['crmv_uf']):'').'</p><p class="muted">Código de verificação: '.esc(substr((string)$doc['content_hash'],0,32)).' · Documento sem assinatura digital certificada; depende de assinatura manuscrita. Sem garantia de validade jurídica.</p>'),'application/pdf','documento-'.$doc['id'].'.pdf');
    }
    fail(404,'Operação não encontrada.');
}
/** Rotas da equipe para o portal: uma conta por tutor, convite temporário e revogação. */
function portalStaffRoute(string $route,string $method): mixed {
    $m=[]; $c=ctx(); $t=$c['tenant_id'];
    if (!can($c,'portal.manage') && !in_array(explode('/',$route)[0],['portal-returns'],true)) fail(403,'Sem permissão para o portal.','forbidden');
    if (preg_match('#^tutors/(\d+)/portal$#',$route,$m) && $method==='GET') {
        $g=owned($c,'vt_tutors',$m[1],'Tutor');
        $links=rows('SELECT l.animal_id,a.name animal_name FROM vt_animal_tutors l JOIN vt_animals a ON a.tenant_id=l.tenant_id AND a.id=l.animal_id WHERE l.tenant_id=? AND l.tutor_id=? AND l.revoked_at IS NULL',[$t,$g['id']]);
        foreach ($links as &$l) { $x=tutorActive($c,(int)$l['animal_id'],(int)$g['id']); $l['active']=(bool)$x; $l['can_receive_info']=(bool)($x['can_receive_info']??false); $l['scope']=$x['scope']??[]; $l['consent']=consentGranted($c,(int)$l['animal_id'],'portal'); } unset($l);
        return ['account'=>row('SELECT id,email,status,last_login_at,invite_expires_at,created_at FROM vt_portal_accounts WHERE tenant_id=? AND tutor_id=?',[$t,$g['id']]),'enabled'=>(bool)tenantSettings($t)['portal_enabled'],'animals'=>$links];
    }
    if (preg_match('#^tutors/(\d+)/portal/invite$#',$route,$m) && $method==='POST') {
        // Convite ao portal é ato administrativo (sem conteúdo clínico): documentos só aparecem quando o veterinário libera.
        $g=owned($c,'vt_tutors',$m[1],'Tutor'); $d=body();
        if (!tenantSettings($t)['portal_enabled']) fail(422,'Ative o portal do tutor em Configurações.');
        $ok=false; foreach (rows('SELECT animal_id FROM vt_animal_tutors WHERE tenant_id=? AND tutor_id=? AND revoked_at IS NULL',[$t,$g['id']]) as $r) { $x=tutorActive($c,(int)$r['animal_id'],(int)$g['id']); if ($x && $x['can_receive_info'] && consentGranted($c,(int)$r['animal_id'],'portal')) $ok=true; }
        if (!$ok) fail(422,'O tutor precisa de vínculo vigente "autorizado a receber informações" e do consentimento de portal registrado em ao menos um animal.','consent_required');
        $email=strtolower(text($d,'email',3,254)?:$g['email']); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'E-mail inválido.');
        $hours=integer($d['valid_hours']??168,1,336); $token=bin2hex(random_bytes(24));
        return write($c,function() use($c,$t,$g,$email,$token,$hours) {
            if (scalar('SELECT 1 FROM vt_portal_accounts WHERE tenant_id=? AND email=? AND tutor_id<>?',[$t,$email,$g['id']])) fail(409,'Este e-mail já é usado por outro tutor no portal desta clínica.');
            $old=row('SELECT * FROM vt_portal_accounts WHERE tenant_id=? AND tutor_id=? FOR UPDATE',[$t,$g['id']]); $exp=gmdate('Y-m-d H:i:s',time()+$hours*3600);
            if ($old) query("UPDATE vt_portal_accounts SET email=?,invite_hash=?,invite_expires_at=?,status=IF(status='revoked','invited',status),password_hash=IF(status='revoked',NULL,password_hash),updated_at=? WHERE id=?",[$email,hash('sha256',$token),$exp,now(),$old['id']]);
            else insert('vt_portal_accounts',['tenant_id'=>$t,'tutor_id'=>$g['id'],'email'=>$email,'invite_hash'=>hash('sha256',$token),'invite_expires_at'=>$exp,'created_by'=>$c['id']]);
            trail($c,'portal.invited','vt_tutor',(int)$g['id'],['valid_hours'=>$hours]);
            return ['token'=>$token,'expires_at'=>$exp,'path'=>'vet/portal/#convite='.$token,'note'=>'Envie o link por um canal autorizado. Ele vale até a data indicada e só pode ser usado uma vez.'];
        });
    }
    // Pedidos de retorno do portal: a recepção vê só nome e preferência e responde agendando (vincula o horário) ou recusando.
    if ($route==='portal-returns' && $method==='GET') { if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden');
        return ['items'=>rows("SELECT r.id,r.animal_id,p.name animal_name,g.name tutor_name,g.phone,r.preference,r.status,r.created_at,r.appointment_id FROM vt_return_requests r JOIN vt_animals p ON p.tenant_id=r.tenant_id AND p.id=r.animal_id JOIN vt_portal_accounts pa ON pa.tenant_id=r.tenant_id AND pa.id=r.portal_account_id JOIN vt_tutors g ON g.tenant_id=pa.tenant_id AND g.id=pa.tutor_id WHERE r.tenant_id=? AND r.status=? ORDER BY r.id",[$t,choice($_GET['status']??'open',['open','scheduled','declined'])])]; }
    if (preg_match('#^portal-returns/(\d+)/(schedule|decline)$#',$route,$m) && $method==='POST') {
        if (!can($c,'schedule.write')) fail(403,'Sem permissão.','forbidden'); $d=body();
        return write($c,function() use($c,$t,$m,$d) { $r=lockOwned($c,'vt_return_requests',(int)$m[1],'Pedido'); if ($r['status']!=='open') fail(422,'Pedido já respondido.'); $appt=null;
            if ($m[2]==='schedule') { $a=owned($c,'vt_appointments',$d['appointment_id']??0,'Agendamento'); if ((int)$a['animal_id']!==(int)$r['animal_id']) fail(422,'O agendamento é de outro animal.'); $appt=(int)$a['id']; }
            query('UPDATE vt_return_requests SET status=?,appointment_id=?,handled_by=?,handled_at=? WHERE tenant_id=? AND id=?',[$m[2]==='schedule'?'scheduled':'declined',$appt,$c['id'],now(),$t,$r['id']]);
            trail($c,'portal.return_'.$m[2],'vt_return_request',(int)$r['id']); return ['status'=>$m[2]==='schedule'?'scheduled':'declined']; });
    }
    if (preg_match('#^portal-accounts/(\d+)/revoke$#',$route,$m) && $method==='POST') {
        return write($c,function() use($c,$t,$m) { $a=lockOwned($c,'vt_portal_accounts',(int)$m[1],'Acesso');
            query("UPDATE vt_portal_accounts SET status='revoked',invite_hash=NULL,invite_expires_at=NULL,updated_at=? WHERE tenant_id=? AND id=?",[now(),$t,$a['id']]); trail($c,'portal.revoked','vt_tutor',(int)$a['tutor_id'],['account_id'=>(int)$a['id']]); return ['revoked'=>true]; });
    }
    fail(404,'Operação não encontrada.');
}
