<?php
declare(strict_types=1);
namespace VC;

require_once __DIR__.'/Products.php';

final class ApiError extends \RuntimeException {
    public function __construct(public int $status, public string $slug, string $message, public array $fields = []) { parent::__construct($message); }
}
function fail(int $status, string $message, string $slug = 'validation', array $fields = []): never { throw new ApiError($status, $slug, $message, $fields); }
function config(): array {
    static $config;
    if ($config !== null) return $config;
    $path = PHP_SAPI === 'cli' && defined('VC_CONFIG_PATH') ? VC_CONFIG_PATH : dirname(__DIR__, 2) . '/config/clinic.php';
    if (!is_file($path)) fail(503, 'O ambiente do sistema ainda não foi configurado.', 'not_configured');
    $config = require $path;
    if (!is_array($config) || empty($config['keys'][$config['active_key'] ?? '']) || empty($config['db']['name'])) fail(503, 'Configuração do sistema incompleta.', 'not_configured');
    return $config;
}
function db(): \PDO {
    static $pdo;
    if ($pdo) return $pdo;
    $c = config()['db'];
    $pdo = new \PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['password'], [\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE=>\PDO::FETCH_ASSOC, \PDO::ATTR_EMULATE_PREPARES=>false]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}
function query(string $sql, array $args = []): \PDOStatement { $st = db()->prepare($sql); $st->execute($args); return $st; }
function row(string $sql, array $args = []): ?array { return query($sql,$args)->fetch() ?: null; }
function rows(string $sql, array $args = []): array { return query($sql,$args)->fetchAll(); }
function scalar(string $sql, array $args = []): mixed { return query($sql,$args)->fetchColumn(); }
function insert(string $table, array $values): int {
    $columns = implode(',', array_keys($values)); $marks = implode(',',array_fill(0,count($values),'?'));
    query("INSERT INTO $table ($columns) VALUES ($marks)",array_values($values)); return (int)db()->lastInsertId();
}
function now(): string { return gmdate('Y-m-d H:i:s'); }
function json(array $data): string { return json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
function body(): array {
    if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')) fail(415,'Use JSON para esta operação.');
    if ((int)($_SERVER['CONTENT_LENGTH']??0)>100000) fail(413,'O conteúdo excede o limite.');
    $raw=file_get_contents('php://input',false,null,0,100001);
    if ($raw===false || strlen($raw)>100000) fail(413,'O conteúdo excede o limite.');
    try { $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR); } catch (\JsonException) { fail(400,'JSON inválido.'); }
    if (!is_array($data) || (array_is_list($data) && $data!==[])) fail(400,'Objeto JSON esperado.'); return $data;
}
function text(array $input, string $key, int $min=0, int $max=255): string {
    $value=$input[$key]??''; if (!is_string($value)) fail(422,"Campo inválido: $key."); $value=trim($value);
    if (mb_strlen($value)<$min || mb_strlen($value)>$max || str_contains($value,"\0")) fail(422,"Revise o campo $key.",'validation',[$key=>"Use entre $min e $max caracteres."]); return $value;
}
function integer(mixed $value, int $min=1, int $max=2147483647): int {
    if (filter_var($value,FILTER_VALIDATE_INT)===false || (int)$value<$min || (int)$value>$max) fail(422,'Valor numérico inválido.'); return (int)$value;
}
function choice(mixed $value,array $options): string { if (!is_string($value) || !in_array($value,$options,true)) fail(422,'Opção inválida.'); return $value; }
function dateValue(mixed $value,bool $nullable=false): ?string {
    if ($nullable && ($value===null || $value==='')) return null;
    if (!is_string($value)) fail(422,'Data inválida.'); $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    if (!$date || $date->format('Y-m-d')!==$value || $value<'1900-01-01' || $value>'2100-12-31') fail(422,'Informe uma data válida.'); return $value;
}
function tx(?int $tenant, callable $action): mixed {
    db()->beginTransaction();
    try { if ($tenant) query('SELECT id FROM tenants WHERE id=? FOR UPDATE',[$tenant]); $result=$action(); db()->commit(); return $result; }
    catch (\Throwable $error) { if (db()->inTransaction()) db()->rollBack(); throw $error; }
}
function sessionInit(): void {
    $c=config(); $https=!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off';
    if (!$https && (($c['environment']??'production')!=='development' || !in_array($_SERVER['REMOTE_ADDR']??'', ['127.0.0.1','::1'],true))) fail(403,'HTTPS é obrigatório para acessar o sistema.','https_required');
    $sessionPath=$c['storage'].'/sessions';if(!is_dir($sessionPath)&&!mkdir($sessionPath,0700,true))throw new \RuntimeException('session-storage');session_save_path($sessionPath);
    session_name('vortexis_clinic');
    session_start(['use_strict_mode'=>true,'use_only_cookies'=>true,'cookie_secure'=>$https,'cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>($c['base_path']??'').'/','gc_maxlifetime'=>max(3600,(int)$c['session_hours']*3600)]);
    if (empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
}
function csrf(): void {
    if (($_SERVER['HTTP_ORIGIN']??'')!==rtrim(config()['origin'],'/')) fail(403,'Origem da requisição não autorizada.','origin');
    $value=$_SERVER['HTTP_X_CSRF_TOKEN']??'';
    if (!is_string($value) || !hash_equals($_SESSION['csrf'],$value)) fail(403,'Sua sessão mudou. Recarregue a página.','csrf');
}
function context(bool $allowPasswordChange=false): array {
    static $ctx;
    if (!$ctx) {
        if (empty($_SESSION['token'])) fail(401,'Entre na sua conta para continuar.','unauthenticated');
        $token=hash('sha256',$_SESSION['token']);
        $user=row('SELECT u.*,s.id AS session_id,s.tenant_id,s.last_seen_at,s.created_at AS session_created,s.reauthenticated_at,s.expires_at FROM user_sessions s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.revoked_at IS NULL',[$token]);
        $idle=(int)config()['idle_minutes']*60;
        if (!$user || !$user['active'] || strtotime($user['expires_at'].' UTC')<=time() || strtotime($user['last_seen_at'].' UTC')<time()-$idle) { unset($_SESSION['token']); fail(401,'Sua sessão expirou. Entre novamente.','unauthenticated'); }
        query('UPDATE user_sessions SET last_seen_at=? WHERE id=?',[now(),$token]);
        $user['id']=(int)$user['id']; $user['tenant_id']=$user['tenant_id']?(int)$user['tenant_id']:null;
        // A área seleciona apenas o ambiente do próprio administrador; nunca uma conta de cliente.
        // Não altera a sessão compartilhada: central e consultório podem ficar abertos em abas distintas.
        $area=$_SERVER['HTTP_X_CLINIC_AREA']??'';
        if ($user['platform_role']==='platform_admin' && in_array($area,['admin','clinic'],true)) {
            $owned=$area==='clinic'?scalar("SELECT t.id FROM tenants t JOIN tenant_users tu ON tu.tenant_id=t.id AND tu.user_id=t.owner_user_id WHERE t.owner_user_id=? AND tu.active=1 AND tu.role_id='therapist' ORDER BY t.id LIMIT 1",[$user['id']]):false;
            $user['tenant_id']=$owned?(int)$owned:null;
        }
        if ($user['platform_role']==='platform_admin' && $user['tenant_id']===null) { $user['role']='platform_admin'; $user['scope']=[]; $user['tenant']=null; }
        else {
            $member=row('SELECT tu.role_id,t.* FROM tenant_users tu JOIN tenants t ON t.id=tu.tenant_id WHERE tu.tenant_id=? AND tu.user_id=? AND tu.active=1',[$user['tenant_id'],$user['id']]);
            if (!$member && !$user['tenant_id'] && hasSuiteMembership((int)$user['id'])) fail(403,'Sua conta não possui acesso ao Vortexis Therapy. Use o sistema contratado ('.suiteProductNames().') ou fale com a Vortexis Clinic.','product_not_enabled');
            if (!$member || $member['status']!=='active') fail(403,'O acesso a esta conta está desativado.','account_inactive');
            $user['role']=$member['role_id']; $user['tenant']=$member;
            $user['scope']=$user['role']==='therapist'?[$user['id']]:array_map('intval',query('SELECT s.professional_id FROM assistant_scopes s JOIN tenant_users tu ON tu.tenant_id=s.tenant_id AND tu.user_id=s.professional_id WHERE s.tenant_id=? AND s.assistant_id=? AND tu.active=1',[$user['tenant_id'],$user['id']])->fetchAll(\PDO::FETCH_COLUMN));
        }
        $user['permissions']=query('SELECT permission_id FROM role_permissions WHERE role_id=?',[$user['role']])->fetchAll(\PDO::FETCH_COLUMN);
        $ctx=$user;
    }
    if (!$allowPasswordChange && $ctx['must_change_password']) fail(428,'Defina sua senha pessoal antes de continuar.','password_change_required');
    return $ctx;
}
function permit(string $permission): array { $c=context(); if (!in_array($permission,$c['permissions'],true)) fail(403,'Você não tem permissão para esta operação.','forbidden'); return $c; }
function scope(string $alias=''): array {
    $c=context(); if (!$c['tenant_id'] || !$c['scope']) fail(403,'Nenhum profissional autorizado para este acesso.','forbidden');
    $prefix=$alias?$alias.'.':''; return ["{$prefix}tenant_id=? AND {$prefix}professional_id IN (".implode(',',array_fill(0,count($c['scope']),'?')).')',array_merge([$c['tenant_id']],$c['scope'])];
}
function owned(string $table,int $id,bool $clinical=false): array {
    if ($clinical) permit('clinical'); [$where,$args]=scope(); $found=row("SELECT * FROM $table WHERE id=? AND $where",array_merge([$id],$args));
    if (!$found) fail(404,'Registro não encontrado.','not_found'); return $found;
}
function professional(int $id): void { $c=context(); if (!in_array($id,$c['scope'],true)) fail(403,'Profissional não autorizado.','forbidden'); }
function recentAuth(): void { $c=context(); if (strtotime($c['reauthenticated_at'].' UTC')<time()-600) fail(428,'Confirme sua senha para exportar estes dados.','reauth_required'); }
function audit(string $action,string $resource,?int $id,array $details=[],?array $actor=null): void {
    $c=$actor??context(true); $tenant=$c['tenant_id']??null;
    $previous=(string)($tenant?scalar('SELECT last_audit_hash FROM tenants WHERE id=? FOR UPDATE',[$tenant]):scalar('SELECT last_audit_hash FROM platform_state WHERE id=1 FOR UPDATE'));
    $timestamp=now(); $payload=['tenant_id'=>$tenant,'actor_id'=>$c['id']??null,'action'=>$action,'resource_type'=>$resource,'resource_id'=>$id,'details'=>json($details),'previous_hash'=>$previous,'created_at'=>$timestamp];
    $hash=hash_hmac('sha256',json($payload),base64_decode(config()['audit_key'],true));
    insert('audit_logs',array_merge($payload,['entry_hash'=>$hash]));
    if ($tenant) query('UPDATE tenants SET last_audit_hash=? WHERE id=?',[$hash,$tenant]); else query('UPDATE platform_state SET last_audit_hash=? WHERE id=1',[$hash]);
}
function encrypt(string $plain,string $purpose): string {
    $c=config(); $key=base64_decode($c['keys'][$c['active_key']],true);
    if (strlen($key)!==32) throw new \RuntimeException('invalid-key');
    $nonce=random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    return $c['active_key'].'.'.base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain,$purpose,$nonce,$key));
}
function decrypt(string $cipher,string $purpose): string {
    [$keyId,$encoded]=array_pad(explode('.',$cipher,2),2,''); $raw=base64_decode($encoded,true); $key=base64_decode(config()['keys'][$keyId]??'',true);
    if ($raw===false || strlen($raw)<40 || strlen($key)!==32) throw new \RuntimeException('invalid-cipher');
    $result=sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($raw,24),$purpose,substr($raw,0,24),$key);
    if ($result===false) throw new \RuntimeException('cipher-authentication'); return $result;
}
function localToday(): string { $c=context(); return (new \DateTimeImmutable('now',new \DateTimeZone($c['tenant']['timezone']??config()['timezone'])))->format('Y-m-d'); }
function period(array $input,int $maxDays=366): array {
    $today=localToday(); $from=dateValue($input['from']??substr($today,0,8).'01'); $to=dateValue($input['to']??$today);
    if ($to<$from || (strtotime($to)-strtotime($from))/86400>$maxDays) fail(422,'Escolha um período válido de até '.$maxDays.' dias.'); return [$from,$to];
}
function utcBounds(string $from,string $to): array { $tz=new \DateTimeZone(context()['tenant']['timezone']); return [(new \DateTimeImmutable($from,$tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),(new \DateTimeImmutable($to,$tz))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]; }
