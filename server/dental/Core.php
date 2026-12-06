<?php
declare(strict_types=1);
// Vortexis Dental: núcleo do produto. Reutiliza sessão, CSRF, banco, criptografia e auditoria do Core central.
namespace VC\DT;

require_once dirname(__DIR__).'/app/Core.php';
require_once dirname(__DIR__).'/app/PlatformContent.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,text,integer,choice,dateValue,tx,audit};

const PRODUCT='dental';
const ROLES=['manager'=>'Proprietário / gestor','dentist'=>'Dentista','reception'=>'Recepção','assistant'=>'Auxiliar autorizado','finance'=>'Financeiro','stock'=>'Estoque'];
const PERMISSIONS=[
    'dashboard'=>'Painel','patients.read'=>'Consultar pacientes','patients.write'=>'Cadastrar e editar pacientes',
    'clinical.read'=>'Ler prontuário, odontograma e avaliações','clinical.write'=>'Registrar prontuário, odontograma e avaliações','clinical.validate'=>'Validar (finalizar) registros clínicos',
    'attachments'=>'Radiografias, fotos intraorais e anexos','documents'=>'Documentos clínicos e termos','portal.manage'=>'Portal do paciente',
    'treatment.read'=>'Consultar planos de tratamento e orçamentos','treatment.write'=>'Elaborar planos de tratamento e executar procedimentos','quotes.manage'=>'Apresentar orçamentos e registrar aceite','discounts.authorize'=>'Autorizar descontos acima do limite',
    'procedures.manage'=>'Gerenciar catálogo de procedimentos',
    'schedule.read'=>'Consultar agenda','schedule.write'=>'Agendar e alterar horários',
    'insurance.manage'=>'Convênios, autorizações e repasses',
    'finance.read'=>'Consultar financeiro','finance.write'=>'Lançar cobranças, pagamentos e despesas','commissions.manage'=>'Gerenciar repasses e comissões',
    'inventory.read'=>'Consultar estoque','inventory.write'=>'Movimentar estoque','inventory.manage'=>'Cadastrar itens e autorizar saldo negativo',
    'reports'=>'Relatórios','reports.export'=>'Exportar relatórios',
    'team.manage'=>'Gerenciar equipe e equipes de cuidado','settings.manage'=>'Configurações, cadeiras e equipamentos','subscription.manage'=>'Assinatura',
];
const CLINICAL_PERMISSIONS=['clinical.read','clinical.write','clinical.validate','attachments','documents','portal.manage','treatment.write'];
function roleDefaults(string $role): array {
    $all=array_keys(PERMISSIONS);
    return match($role) {
        // Gestor administra a clínica sem acesso clínico automático.
        'manager'=>array_values(array_diff($all,CLINICAL_PERMISSIONS)),
        'dentist'=>['dashboard','patients.read','clinical.read','clinical.write','clinical.validate','attachments','documents','portal.manage','treatment.read','treatment.write','quotes.manage','schedule.read','schedule.write','inventory.read','inventory.write'],
        // Recepção: agenda, cadastro, orçamento e cobrança, sem prontuário.
        'reception'=>['dashboard','patients.read','patients.write','schedule.read','schedule.write','treatment.read','quotes.manage','insurance.manage','finance.read','finance.write'],
        // Auxiliar autorizado: apoio clínico na equipe de cuidado, sem validar registros.
        'assistant'=>['dashboard','patients.read','schedule.read','clinical.read','clinical.write','attachments','inventory.read','inventory.write'],
        'finance'=>['dashboard','patients.read','treatment.read','quotes.manage','insurance.manage','finance.read','finance.write','commissions.manage','reports','reports.export'],
        'stock'=>['dashboard','inventory.read','inventory.write','inventory.manage','reports'],
        default=>[],
    };
}
/** Permissões efetivas: padrão do perfil ou lista personalizada auditada. Gestores mantêm as administrativas e só recebem as clínicas se também atenderem. */
function effectivePermissions(array $member): array {
    if ($member['role']==='manager') { $p=roleDefaults('manager'); return (bool)$member['is_professional']?array_values(array_unique(array_merge($p,CLINICAL_PERMISSIONS))):$p; }
    if ($member['permissions_json']===null || $member['permissions_json']==='') return roleDefaults($member['role']);
    $custom=json_decode((string)$member['permissions_json'],true);
    return is_array($custom)?array_values(array_intersect(array_keys(PERMISSIONS),$custom)):roleDefaults($member['role']);
}

function settingsDefaults(): array { return ['reminder_hours'=>24,'reminder_template'=>'Olá, {nome}! Lembrete do seu horário em {data} às {hora} na {ambiente}. Responda para confirmar.','default_return_months'=>6,'quote_validity_days'=>30,'max_discount_percent'=>10,'alert_days_expiry'=>30,'alert_days_maintenance'=>7,'allow_negative_stock'=>false,'portal_enabled'=>false]; }
function tenantSettings(int $tenant): array {
    $raw=scalar('SELECT settings_json FROM dt_settings WHERE tenant_id=?',[$tenant]);
    $data=$raw?json_decode((string)$raw,true):[];
    return array_replace(settingsDefaults(),is_array($data)?$data:[]);
}

/** Sessão central (mesma de Therapy), sem depender de tenant_users. */
function sessionUser(bool $allowPasswordChange=false): array {
    static $user;
    if (!$user) {
        if (empty($_SESSION['token'])) fail(401,'Entre na sua conta para continuar.','unauthenticated');
        $token=hash('sha256',$_SESSION['token']);
        $u=row('SELECT u.*,s.id AS session_id,s.last_seen_at,s.reauthenticated_at,s.expires_at FROM user_sessions s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.revoked_at IS NULL',[$token]);
        $idle=(int)config()['idle_minutes']*60;
        if (!$u || !$u['active'] || strtotime($u['expires_at'].' UTC')<=time() || strtotime($u['last_seen_at'].' UTC')<time()-$idle) { unset($_SESSION['token'],$_SESSION['dt_tenant']); fail(401,'Sua sessão expirou. Entre novamente.','unauthenticated'); }
        query('UPDATE user_sessions SET last_seen_at=? WHERE id=?',[now(),$token]);
        $u['id']=(int)$u['id']; $user=$u;
    }
    if (!$allowPasswordChange && $user['must_change_password']) fail(428,'Defina sua senha pessoal antes de continuar.','password_change_required');
    return $user;
}
function membership(int $tenant,int $user): ?array {
    return row("SELECT m.*,t.name AS tenant_name,t.timezone,t.status AS tenant_status,t.owner_user_id FROM dt_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.tenant_id=? AND m.user_id=? AND m.status='active' AND t.product='dental'",[$tenant,$user]);
}
/** Contexto do produto: usuário + ambiente selecionado explicitamente + permissões efetivas. */
function ctx(bool $requireTenant=true,bool $allowPasswordChange=false): array {
    static $cache=[];
    $key=($requireTenant?'t':'u').($allowPasswordChange?'p':'');
    if (isset($cache[$key])) return $cache[$key];
    $u=sessionUser($allowPasswordChange);
    $c=['id'=>$u['id'],'name'=>$u['name'],'email'=>$u['email'],'platform_role'=>$u['platform_role'],'session_id'=>$u['session_id'],'reauthenticated_at'=>$u['reauthenticated_at'],'password_hash'=>$u['password_hash'],'must_change_password'=>(bool)$u['must_change_password'],'tenant_id'=>null,'tenant'=>null,'role'=>null,'is_professional'=>false,'permissions'=>[]];
    $selected=isset($_SESSION['dt_tenant'])?(int)$_SESSION['dt_tenant']:0;
    if ($selected) {
        $m=membership($selected,$u['id']);
        if (!$m || $m['tenant_status']!=='active') { unset($_SESSION['dt_tenant']); if ($requireTenant) fail(403,'O acesso a este ambiente está desativado ou foi removido.','tenant_required'); }
        else { $c['tenant_id']=$selected; $c['tenant']=$m; $c['role']=$m['role']; $c['is_professional']=$m['role']==='dentist' || (bool)$m['is_professional']; $c['permissions']=effectivePermissions($m); }
    }
    if ($requireTenant && !$c['tenant_id']) fail(409,'Selecione o ambiente de trabalho para continuar.','tenant_required');
    return $cache[$key]=$c;
}
function can(array $c,string $permission): bool { return in_array($permission,$c['permissions'],true); }
function permit(string $permission): array { $c=ctx(); if (!can($c,$permission)) fail(403,'Você não tem permissão para esta operação.','forbidden'); return $c; }
function actor(array $c): array { return ['id'=>$c['id'],'tenant_id'=>$c['tenant_id']]; }
function trail(array $c,string $action,string $resource,?int $id,array $details=[]): void { audit('dt.'.$action,$resource,$id,$details,actor($c)); }
function write(array $c,callable $fn): mixed { return tx($c['tenant_id'],$fn); }
function recentAuth(array $c): void { if (strtotime($c['reauthenticated_at'].' UTC')<time()-600) fail(428,'Confirme sua senha para continuar.','reauth_required'); }
function isManager(array $c): bool { return $c['role']==='manager'; }

/** Escopo clínico: somente dentistas e auxiliares autorizados da equipe de cuidado do paciente. Nenhum perfil acessa todos os prontuários automaticamente. */
function clinicalAccess(array $c,int $patient,string $permission='clinical.read'): void {
    if (!can($c,$permission)) fail(403,'Você não tem permissão para acessar informações clínicas.','forbidden');
    if (!$c['is_professional'] && $c['role']!=='assistant') fail(403,'Somente dentistas e auxiliares autorizados acessam o prontuário.','forbidden');
    if (!inCareTeam($c,$patient)) fail(403,'Você não faz parte da equipe de cuidado deste paciente.','forbidden');
}
/** Validar (finalizar) registro clínico: somente dentista da equipe de cuidado. */
function validateAccess(array $c,int $patient): void {
    clinicalAccess($c,$patient,'clinical.validate');
    if (!$c['is_professional']) fail(403,'Somente o dentista responsável valida registros clínicos.','forbidden');
}
function inCareTeam(array $c,int $patient): bool { return (bool)scalar('SELECT 1 FROM dt_care_team WHERE tenant_id=? AND patient_id=? AND professional_id=?',[$c['tenant_id'],$patient,$c['id']]); }
/** Inclui o profissional na equipe de cuidado (agendamento atribuído ou cadastro feito por ele). Idempotente. */
function addCareTeam(array $c,int $patient,int $professional): void {
    query('INSERT IGNORE INTO dt_care_team(tenant_id,patient_id,professional_id,added_by) VALUES (?,?,?,?)',[$c['tenant_id'],$patient,$professional,$c['id']]);
}
function professionalIds(int $tenant): array { return array_map('intval',query("SELECT user_id FROM dt_memberships WHERE tenant_id=? AND status='active' AND (role='dentist' OR is_professional=1)",[$tenant])->fetchAll(\PDO::FETCH_COLUMN)); }
function assertProfessional(array $c,mixed $id): int { $id=integer($id); if (!in_array($id,professionalIds($c['tenant_id']),true)) fail(422,'Dentista inválido para este ambiente.'); return $id; }
/** Membros que podem compor a equipe de cuidado: dentistas e auxiliares autorizados ativos. */
function assertCareMember(array $c,mixed $id): int {
    $id=integer($id);
    if (!scalar("SELECT 1 FROM dt_memberships WHERE tenant_id=? AND user_id=? AND status='active' AND (role IN ('dentist','assistant') OR is_professional=1)",[$c['tenant_id'],$id])) fail(422,'Somente dentistas e auxiliares autorizados entram na equipe de cuidado.');
    return $id;
}

/** Busca registro do tenant ativo. Tabela é sempre uma constante do código, nunca entrada do usuário. */
function owned(array $c,string $table,mixed $id,string $label='Registro'): array {
    if (!preg_match('/^dt_[a-z_]+$/D',$table)) throw new \LogicException('table');
    $found=row("SELECT * FROM $table WHERE tenant_id=? AND id=?",[$c['tenant_id'],integer($id)]);
    if (!$found) fail(404,"$label não encontrado.",'not_found'); return $found;
}
function lockOwned(array $c,string $table,int $id,string $label='Registro'): array {
    if (!preg_match('/^dt_[a-z_]+$/D',$table)) throw new \LogicException('table');
    $found=row("SELECT * FROM $table WHERE tenant_id=? AND id=? FOR UPDATE",[$c['tenant_id'],$id]);
    if (!$found) fail(404,"$label não encontrado.",'not_found'); return $found;
}

// Dinheiro: DECIMAL no banco, centavos inteiros no PHP. Nunca ponto flutuante.
function cents(mixed $value,string $field='valor',int $min=0,int $max=999999999999): int {
    if (is_int($value)) $value=(string)$value;
    if (!is_string($value)) fail(422,"Valor inválido: $field.",'validation',[$field=>'Informe um valor numérico.']);
    $v=str_replace(' ','',trim($value));
    if (preg_match('/^\d{1,3}(\.\d{3})+,\d{1,2}$/',$v)) $v=str_replace('.','',$v);
    $v=str_replace(',','.',$v);
    if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/D',$v,$m)) fail(422,"Revise o campo $field.",'validation',[$field=>'Use até duas casas decimais.']);
    $result=(int)$m[1]*100+(int)str_pad($m[2]??'',2,'0');
    if ($result<$min || $result>$max) fail(422,"Valor fora do limite: $field.",'validation',[$field=>'Valor fora do limite permitido.']);
    return $result;
}
function dbCents(mixed $decimal): int { $s=(string)$decimal; $neg=str_starts_with($s,'-'); [$i,$d]=array_pad(explode('.',ltrim($s,'-')),2,''); $v=(int)$i*100+(int)str_pad(substr($d,0,2),2,'0'); return $neg?-$v:$v; }
function dec(int $cents): string { $neg=$cents<0; $a=abs($cents); return ($neg?'-':'').intdiv($a,100).'.'.str_pad((string)($a%100),2,'0',STR_PAD_LEFT); }
// Quantidades em milésimos.
function qty(mixed $value,string $field='quantidade',bool $allowNegative=false): int {
    if (is_int($value)) $value=(string)$value;
    if (!is_string($value)) fail(422,"Quantidade inválida: $field.");
    $v=str_replace(',','.',trim($value)); $neg=false;
    if ($allowNegative && str_starts_with($v,'-')) { $neg=true; $v=substr($v,1); }
    if (!preg_match('/^(\d{1,8})(?:\.(\d{1,3}))?$/D',$v,$m)) fail(422,"Revise o campo $field.",'validation',[$field=>'Use até três casas decimais.']);
    $r=(int)$m[1]*1000+(int)str_pad($m[2]??'',3,'0'); if ($r===0) fail(422,"Informe uma quantidade diferente de zero: $field.");
    return $neg?-$r:$r;
}
function dbQty(mixed $decimal): int { $s=(string)$decimal; $neg=str_starts_with($s,'-'); [$i,$d]=array_pad(explode('.',ltrim($s,'-')),2,''); $v=(int)$i*1000+(int)str_pad(substr($d,0,3),3,'0'); return $neg?-$v:$v; }
function decQty(int $milli): string { $neg=$milli<0; $a=abs($milli); return ($neg?'-':'').intdiv($a,1000).'.'.str_pad((string)($a%1000),3,'0',STR_PAD_LEFT); }

// Datas: entrada e saída no fuso do ambiente, persistência em UTC.
function tz(array $c): \DateTimeZone { return new \DateTimeZone($c['tenant']['timezone']??config()['timezone']); }
function today(array $c): string { return (new \DateTimeImmutable('now',tz($c)))->format('Y-m-d'); }
function localToUtc(array $c,mixed $value,string $field='horário'): string {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D',$value)) fail(422,"Informe data e hora válidas: $field.");
    $d=\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,tz($c));
    if (!$d || $d->format('Y-m-d\TH:i')!==$value || $value<'2000-01-01' || $value>'2100-12-31') fail(422,"Informe data e hora válidas: $field.");
    return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function utcToLocal(array $c,string $utc): \DateTimeImmutable { return (new \DateTimeImmutable($utc,new \DateTimeZone('UTC')))->setTimezone(tz($c)); }
function dayBounds(array $c,string $from,string $to): array {
    $tz=tz($c); $utc=new \DateTimeZone('UTC');
    return [(new \DateTimeImmutable($from,$tz))->setTimezone($utc)->format('Y-m-d H:i:s'),(new \DateTimeImmutable($to,$tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
}
function period(array $c,array $input,int $maxDays=400): array {
    $today=today($c); $from=dateValue($input['from']??substr($today,0,8).'01'); $to=dateValue($input['to']??$today);
    if ($to<$from || (strtotime($to)-strtotime($from))/86400>$maxDays) fail(422,"Escolha um período válido de até $maxDays dias."); return [$from,$to];
}
function page(array $input,int $per=25): array { $p=integer($input['page']??1,1,100000); return [$p,$per,($p-1)*$per]; }
function flag(array $d,string $key): bool { $v=$d[$key]??false; return $v===true || $v==='1' || $v===1 || $v==='on' || $v==='true'; }
function optionalText(array $d,string $key,int $max): string { return text($d,$key,0,$max); }
function idOrNull(mixed $v): ?int { return ($v===null || $v==='' || $v===0 || $v==='0')?null:integer($v); }

/** Assinatura do produto: token do produto, pagamento confirmado, carência e somente leitura configuráveis. */
function productControls(): array {
    $p=\VC\platformControls();
    return ['grace_days'=>max(0,min(60,(int)($p['dt_grace_days']??7))),'readonly_after_expiry'=>(bool)($p['dt_readonly_after_expiry']??true),
        'monthly_cents'=>isset($p['dt_monthly_cents'])?(int)$p['dt_monthly_cents']:null,'annual_cents'=>isset($p['dt_annual_cents'])?(int)$p['dt_annual_cents']:null];
}
function access(int $tenant): array {
    $t=row('SELECT t.status,u.platform_role,u.active FROM tenants t JOIN users u ON u.id=t.owner_user_id WHERE t.id=?',[$tenant]);
    if (!$t) fail(404,'Ambiente não encontrado.');
    if ($t['status']!=='active') return ['status'=>'canceled','label'=>'Cancelado','until'=>null,'read_only'=>true,'blocked'=>true,'source'=>'none'];
    if ($t['platform_role']==='platform_admin' && $t['active']) return ['status'=>'active','label'=>'Ativo','until'=>null,'read_only'=>false,'blocked'=>false,'source'=>'administrator'];
    $n=now();
    $paid=row("SELECT period_end FROM billing_payments WHERE tenant_id=? AND status='approved' AND period_start<=? AND period_end>? ORDER BY period_end DESC LIMIT 1",[$tenant,$n,$n]);
    if ($paid) return ['status'=>'active','label'=>'Ativo','until'=>$paid['period_end'],'read_only'=>false,'blocked'=>false,'source'=>'payment'];
    // Plano personalizado (assinatura combinada): direito só deste produto, do titular do ambiente.
    require_once dirname(__DIR__).'/app/Entitlements.php'; $plan=\VC\planEntitlement($tenant,'dental');
    if ($plan && $plan['active']) return ['status'=>'active','label'=>'Ativo','until'=>$plan['until'],'read_only'=>false,'blocked'=>false,'source'=>'plan'];
    $grant=row("SELECT r.ends_at,k.duration FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=? AND k.product='dental' AND k.revoked_at IS NULL AND r.starts_at<=? AND (r.ends_at IS NULL OR r.ends_at>?) ORDER BY r.ends_at IS NULL DESC,r.ends_at DESC LIMIT 1",[$tenant,$n,$n]);
    if ($grant) return ['status'=>'courtesy','label'=>'Cortesia','until'=>$grant['ends_at'],'duration'=>$grant['duration'],'read_only'=>false,'blocked'=>false,'source'=>'token'];
    $lastPaid=scalar("SELECT MAX(period_end) FROM billing_payments WHERE tenant_id=? AND status='approved'",[$tenant]);
    $lastToken=scalar("SELECT MAX(r.ends_at) FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=? AND k.product='dental' AND k.revoked_at IS NULL AND r.ends_at IS NOT NULL AND r.ends_at<=?",[$tenant,$n]);
    $last=max((string)$lastPaid,(string)$lastToken,(string)($plan['until']??''));
    if ($last==='') return ['status'=>'pending','label'=>'Pendente','until'=>null,'read_only'=>true,'blocked'=>true,'source'=>'none'];
    $controls=productControls(); $grace=gmdate('Y-m-d H:i:s',strtotime($last.' UTC')+$controls['grace_days']*86400);
    if ($grace>$n) return ['status'=>'grace','label'=>'Em carência','until'=>$last,'grace_until'=>$grace,'read_only'=>false,'blocked'=>false,'source'=>'grace'];
    return ['status'=>'expired','label'=>'Expirado','until'=>$last,'read_only'=>$controls['readonly_after_expiry'],'blocked'=>!$controls['readonly_after_expiry'],'source'=>'none'];
}
/** Validação de entitlement no backend. Prontuários nunca são apagados por inadimplência: leitura pode continuar. */
function guard(array $c,string $method): void {
    $a=access($c['tenant_id']);
    if ($a['blocked']) fail(402,'A assinatura do Vortexis Dental não está ativa. Resgate um token ou contrate um plano para continuar.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'A assinatura expirou: o ambiente está em modo somente leitura.','subscription_readonly');
}
function systemGuard(array $c): void {
    $s=row("SELECT status,maintenance_message FROM managed_systems WHERE slug='dental'");
    if ($s && $s['status']==='maintenance' && $c['platform_role']!=='platform_admin') fail(503,$s['maintenance_message'],'maintenance');
}

function waLink(string $phone,string $message): string {
    $digits=preg_replace('/\D+/','',$phone);
    if ($digits==='') return '';
    if (strlen($digits)<=11) $digits='55'.$digits;
    return 'https://wa.me/'.$digits.'?text='.rawurlencode($message);
}
function esc(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function moneyLabel(int $cents): string { return 'R$ '.number_format($cents/100,2,',','.'); }
function brDate(?string $date): string { if (!$date) return '—'; $p=explode('-',substr($date,0,10)); return count($p)===3?"$p[2]/$p[1]/$p[0]":'—'; }
