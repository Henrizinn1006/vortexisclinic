<?php
declare(strict_types=1);
// Vortexis Occupational: núcleo do produto. Reutiliza sessão, CSRF, banco, criptografia e auditoria do Core central.
namespace VC\OC;

require_once dirname(__DIR__).'/app/Core.php';
require_once dirname(__DIR__).'/app/PlatformContent.php';
use function VC\{fail,config,query,row,rows,scalar,insert,now,json,text,integer,choice,dateValue,tx,audit};

const PRODUCT='occupational';
const ROLES=['manager'=>'Proprietário / gestor','professional'=>'Terapeuta ocupacional','reception'=>'Recepção','finance'=>'Financeiro'];
const PERMISSIONS=[
    'dashboard'=>'Painel','patients.read'=>'Consultar pacientes','patients.write'=>'Cadastrar e editar pacientes e responsáveis',
    'clinical.read'=>'Ler prontuário, avaliações, planos e sessões','clinical.write'=>'Registrar prontuário, avaliações, planos e sessões','attachments'=>'Imagens, vídeos e documentos anexados','documents'=>'Documentos, relatórios e compartilhamento autorizado',
    'portal.manage'=>'Portal do paciente e responsáveis',
    'activities.manage'=>'Biblioteca de atividades e instrumentos',
    'resources.manage'=>'Recursos, tecnologias assistivas, reservas e empréstimos',
    'schedule.read'=>'Consultar agenda','schedule.write'=>'Agendar e alterar horários','services.manage'=>'Gerenciar serviços',
    'packages.read'=>'Consultar pacotes de sessões','packages.write'=>'Vender pacotes',
    'finance.read'=>'Consultar financeiro','finance.write'=>'Lançar cobranças, pagamentos e despesas','commissions.manage'=>'Gerenciar repasses',
    'reports'=>'Relatórios','reports.export'=>'Exportar relatórios',
    'team.manage'=>'Gerenciar equipe e equipes de cuidado','settings.manage'=>'Configurações, salas e feriados','subscription.manage'=>'Assinatura',
];
const CLINICAL_PERMISSIONS=['clinical.read','clinical.write','attachments','documents','portal.manage'];
function roleDefaults(string $role): array {
    $all=array_keys(PERMISSIONS);
    return match($role) {
        // Gestor administra a clínica sem acesso clínico automático.
        'manager'=>array_values(array_diff($all,CLINICAL_PERMISSIONS)),
        // Recepção: cadastro, responsáveis, agenda e lista de espera, sem prontuário.
        'reception'=>['dashboard','patients.read','patients.write','schedule.read','schedule.write','packages.read','packages.write','resources.manage'],
        'professional'=>['dashboard','patients.read','clinical.read','clinical.write','attachments','documents','portal.manage','activities.manage','resources.manage','schedule.read','schedule.write','packages.read'],
        'finance'=>['dashboard','patients.read','packages.read','packages.write','finance.read','finance.write','commissions.manage','reports','reports.export'],
        default=>[],
    };
}
/** Áreas de ocupação (foco de episódios, metas e atividades). Configuráveis por anamnese, avaliação e plano. Nenhum protocolo é imposto. */
const AREAS=['avd'=>'Atividades de vida diária (AVD)','aivd'=>'Atividades instrumentais (AIVD)','educacao'=>'Educação e estudo','trabalho'=>'Trabalho','brincar'=>'Brincar','lazer'=>'Lazer','participacao_social'=>'Participação social','descanso_sono'=>'Descanso e sono','gestao_saude'=>'Gestão da saúde e da rotina','geral'=>'Geral'];
/** Domínios de avaliação: áreas de ocupação e habilidades/fatores observados conforme pertinência clínica. */
const DOMAINS=['avd'=>'AVD (alimentação, higiene, vestir-se, mobilidade cotidiana)','aivd'=>'AIVD (organização doméstica, compras, gestão de rotina)','educacao'=>'Participação: estudo','trabalho'=>'Participação: trabalho','brincar'=>'Participação: brincar','lazer'=>'Participação: lazer','participacao_social'=>'Participação: convívio social',
    'motora_fina'=>'Habilidades motoras finas','motora_grossa'=>'Habilidades motoras grossas','coordenacao_bilateral'=>'Coordenação bilateral','planejamento_motor'=>'Planejamento motor','processamento_sensorial'=>'Processamento sensorial','atencao_organizacao'=>'Atenção e organização',
    'ambiente'=>'Ambiente, barreiras e facilitadores','tecnologia_assistiva'=>'Tecnologia assistiva em uso','outro'=>'Outro'];
/** Contextos de atendimento e de desempenho ocupacional. */
const CONTEXTS=['clinico'=>'Clínico (consultório)','domiciliar'=>'Domiciliar','escolar'=>'Escolar','laboral'=>'Laboral','comunitario'=>'Comunitário'];
/** Origem da informação: relato não é observação. */
const SOURCES=['observation'=>'Observação clínica','patient_report'=>'Relato do paciente','caregiver_report'=>'Relato do cuidador / responsável'];
/** Níveis de apoio padrão (ordinais, editáveis em Configurações). Nunca tratados como medida contínua. */
const DEFAULT_SUPPORT_LEVELS=[['key'=>'independente','label'=>'Independente'],['key'=>'supervisao','label'=>'Supervisão'],['key'=>'auxilio_verbal','label'=>'Auxílio verbal / gestual'],['key'=>'auxilio_fisico_parcial','label'=>'Auxílio físico parcial'],['key'=>'auxilio_fisico_total','label'=>'Auxílio físico total']];
function effectivePermissions(array $member): array {
    if ($member['role']==='manager') { $p=roleDefaults('manager'); return (bool)$member['is_professional']?array_values(array_unique(array_merge($p,CLINICAL_PERMISSIONS))):$p; }
    if ($member['permissions_json']===null || $member['permissions_json']==='') return roleDefaults($member['role']);
    $custom=json_decode((string)$member['permissions_json'],true);
    return is_array($custom)?array_values(array_intersect(array_keys(PERMISSIONS),$custom)):roleDefaults($member['role']);
}

function settingsDefaults(): array { return ['reminder_hours'=>24,'reminder_template'=>'Olá, {nome}! Lembrete da sua sessão em {data} às {hora} com {ambiente}. Responda para confirmar.','package_cancellation_policy'=>'','default_return_days'=>30,'alert_days_packages'=>15,'alert_days_maintenance'=>7,'alert_days_review'=>7,'support_levels'=>DEFAULT_SUPPORT_LEVELS,'activity_categories'=>['Autonomia','Brincar','Coordenação','Rotina','Participação social'],'telehealth_enabled'=>false,'portal_enabled'=>false,'charge_no_show'=>false]; }
function tenantSettings(int $tenant): array {
    $raw=scalar('SELECT settings_json FROM oc_settings WHERE tenant_id=?',[$tenant]);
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
        if (!$u || !$u['active'] || strtotime($u['expires_at'].' UTC')<=time() || strtotime($u['last_seen_at'].' UTC')<time()-$idle) { unset($_SESSION['token'],$_SESSION['oc_tenant']); fail(401,'Sua sessão expirou. Entre novamente.','unauthenticated'); }
        query('UPDATE user_sessions SET last_seen_at=? WHERE id=?',[now(),$token]);
        $u['id']=(int)$u['id']; $user=$u;
    }
    if (!$allowPasswordChange && $user['must_change_password']) fail(428,'Defina sua senha pessoal antes de continuar.','password_change_required');
    return $user;
}
function membership(int $tenant,int $user): ?array {
    return row("SELECT m.*,t.name AS tenant_name,t.timezone,t.status AS tenant_status,t.owner_user_id FROM oc_memberships m JOIN tenants t ON t.id=m.tenant_id WHERE m.tenant_id=? AND m.user_id=? AND m.status='active' AND t.product='occupational'",[$tenant,$user]);
}
/** Contexto do produto: usuário + ambiente selecionado explicitamente + permissões efetivas. */
function ctx(bool $requireTenant=true,bool $allowPasswordChange=false): array {
    static $cache=[];
    $key=($requireTenant?'t':'u').($allowPasswordChange?'p':'');
    if (isset($cache[$key])) return $cache[$key];
    $u=sessionUser($allowPasswordChange);
    $c=['id'=>$u['id'],'name'=>$u['name'],'email'=>$u['email'],'platform_role'=>$u['platform_role'],'session_id'=>$u['session_id'],'reauthenticated_at'=>$u['reauthenticated_at'],'password_hash'=>$u['password_hash'],'must_change_password'=>(bool)$u['must_change_password'],'tenant_id'=>null,'tenant'=>null,'role'=>null,'is_professional'=>false,'permissions'=>[]];
    $selected=isset($_SESSION['oc_tenant'])?(int)$_SESSION['oc_tenant']:0;
    if ($selected) {
        $m=membership($selected,$u['id']);
        if (!$m || $m['tenant_status']!=='active') { unset($_SESSION['oc_tenant']); if ($requireTenant) fail(403,'O acesso a este ambiente está desativado ou foi removido.','tenant_required'); }
        else { $c['tenant_id']=$selected; $c['tenant']=$m; $c['role']=$m['role']; $c['is_professional']=$m['role']==='professional' || (bool)$m['is_professional']; $c['permissions']=effectivePermissions($m); }
    }
    if ($requireTenant && !$c['tenant_id']) fail(409,'Selecione o ambiente de trabalho para continuar.','tenant_required');
    return $cache[$key]=$c;
}
function can(array $c,string $permission): bool { return in_array($permission,$c['permissions'],true); }
function permit(string $permission): array { $c=ctx(); if (!can($c,$permission)) fail(403,'Você não tem permissão para esta operação.','forbidden'); return $c; }
function actor(array $c): array { return ['id'=>$c['id'],'tenant_id'=>$c['tenant_id']]; }
function trail(array $c,string $action,string $resource,?int $id,array $details=[]): void { audit('oc.'.$action,$resource,$id,$details,actor($c)); }
function write(array $c,callable $fn): mixed { return tx($c['tenant_id'],$fn); }
function recentAuth(array $c): void { if (strtotime($c['reauthenticated_at'].' UTC')<time()-600) fail(428,'Confirme sua senha para continuar.','reauth_required'); }
function isManager(array $c): bool { return $c['role']==='manager'; }

/** Escopo clínico: somente terapeutas ocupacionais da equipe de cuidado do paciente. Nenhum perfil tem acesso automático a todos os prontuários. */
function clinicalAccess(array $c,int $patient,string $permission='clinical.read'): void {
    if (!can($c,$permission)) fail(403,'Você não tem permissão para acessar informações clínicas.','forbidden');
    if (!$c['is_professional']) fail(403,'Somente terapeutas ocupacionais autorizados acessam o prontuário.','forbidden');
    if (!inCareTeam($c,$patient)) fail(403,'Você não faz parte da equipe de cuidado deste paciente.','forbidden');
}
function inCareTeam(array $c,int $patient): bool { return (bool)scalar('SELECT 1 FROM oc_care_team WHERE tenant_id=? AND patient_id=? AND professional_id=?',[$c['tenant_id'],$patient,$c['id']]); }
/** Inclui o terapeuta ocupacional na equipe de cuidado (agendamento atribuído ou cadastro feito por ele). Idempotente. */
function addCareTeam(array $c,int $patient,int $professional): void {
    query('INSERT IGNORE INTO oc_care_team(tenant_id,patient_id,professional_id,added_by) VALUES (?,?,?,?)',[$c['tenant_id'],$patient,$professional,$c['id']]);
}
function professionalIds(int $tenant): array { return array_map('intval',query("SELECT user_id FROM oc_memberships WHERE tenant_id=? AND status='active' AND (role='professional' OR is_professional=1)",[$tenant])->fetchAll(\PDO::FETCH_COLUMN)); }
function assertProfessional(array $c,mixed $id): int { $id=integer($id); if (!in_array($id,professionalIds($c['tenant_id']),true)) fail(422,'Terapeuta ocupacional inválido para este ambiente.'); return $id; }

/** Busca registro do tenant ativo. Tabela é sempre uma constante do código, nunca entrada do usuário. */
function owned(array $c,string $table,mixed $id,string $label='Registro'): array {
    if (!preg_match('/^oc_[a-z_]+$/D',$table)) throw new \LogicException('table');
    $found=row("SELECT * FROM $table WHERE tenant_id=? AND id=?",[$c['tenant_id'],integer($id)]);
    if (!$found) fail(404,"$label não encontrado.",'not_found'); return $found;
}
function lockOwned(array $c,string $table,int $id,string $label='Registro'): array {
    if (!preg_match('/^oc_[a-z_]+$/D',$table)) throw new \LogicException('table');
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
    return ['grace_days'=>max(0,min(60,(int)($p['oc_grace_days']??7))),'readonly_after_expiry'=>(bool)($p['oc_readonly_after_expiry']??true),
        'monthly_cents'=>isset($p['oc_monthly_cents'])?(int)$p['oc_monthly_cents']:null,'annual_cents'=>isset($p['oc_annual_cents'])?(int)$p['oc_annual_cents']:null];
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
    require_once dirname(__DIR__).'/app/Entitlements.php'; $plan=\VC\planEntitlement($tenant,'occupational');
    if ($plan && $plan['active']) return ['status'=>'active','label'=>'Ativo','until'=>$plan['until'],'read_only'=>false,'blocked'=>false,'source'=>'plan'];
    $grant=row("SELECT r.ends_at,k.duration FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=? AND k.product='occupational' AND k.revoked_at IS NULL AND r.starts_at<=? AND (r.ends_at IS NULL OR r.ends_at>?) ORDER BY r.ends_at IS NULL DESC,r.ends_at DESC LIMIT 1",[$tenant,$n,$n]);
    if ($grant) return ['status'=>'courtesy','label'=>'Cortesia','until'=>$grant['ends_at'],'duration'=>$grant['duration'],'read_only'=>false,'blocked'=>false,'source'=>'token'];
    $lastPaid=scalar("SELECT MAX(period_end) FROM billing_payments WHERE tenant_id=? AND status='approved'",[$tenant]);
    $lastToken=scalar("SELECT MAX(r.ends_at) FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=? AND k.product='occupational' AND k.revoked_at IS NULL AND r.ends_at IS NOT NULL AND r.ends_at<=?",[$tenant,$n]);
    $last=max((string)$lastPaid,(string)$lastToken,(string)($plan['until']??''));
    if ($last==='') return ['status'=>'pending','label'=>'Pendente','until'=>null,'read_only'=>true,'blocked'=>true,'source'=>'none'];
    $controls=productControls(); $grace=gmdate('Y-m-d H:i:s',strtotime($last.' UTC')+$controls['grace_days']*86400);
    if ($grace>$n) return ['status'=>'grace','label'=>'Em carência','until'=>$last,'grace_until'=>$grace,'read_only'=>false,'blocked'=>false,'source'=>'grace'];
    return ['status'=>'expired','label'=>'Expirado','until'=>$last,'read_only'=>$controls['readonly_after_expiry'],'blocked'=>!$controls['readonly_after_expiry'],'source'=>'none'];
}
/** Validação de entitlement no backend. Prontuários nunca são apagados por inadimplência: leitura pode continuar. */
function guard(array $c,string $method): void {
    $a=access($c['tenant_id']);
    if ($a['blocked']) fail(402,'A assinatura do Vortexis Occupational não está ativa. Resgate um token ou contrate um plano para continuar.','subscription_required');
    if ($a['read_only'] && $method!=='GET') fail(402,'A assinatura expirou: o ambiente está em modo somente leitura.','subscription_readonly');
}
function systemGuard(array $c): void {
    $s=row("SELECT status,maintenance_message FROM managed_systems WHERE slug='occupational'");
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
