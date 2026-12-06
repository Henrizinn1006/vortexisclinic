<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
// Diagnóstico: não cria tabelas, contas nem altera dados do cliente.
$args=getopt('', ['production', 'token-only']);
require dirname(__DIR__).'/server/app/Core.php';
$errors=[];
if (PHP_VERSION_ID<80200) $errors[]='PHP 8.2 ou superior é necessário.';
foreach (['pdo_mysql','mbstring','sodium','openssl','fileinfo','dom','gd'] as $extension) {
    if (!extension_loaded($extension)) $errors[]='Extensão ausente: '.$extension;
}
try {
    $c=VC\config();
    foreach (array_merge(array_values($c['keys']),[$c['audit_key'],$c['rate_limit_key']]) as $key) {
        if (strlen(base64_decode($key,true)?:'')!==32) $errors[]='Uma chave privada não tem 32 bytes.';
    }
    if (isset($args['production']) && $c['environment']!=='production') $errors[]='A entrega exige environment=production.';
    if ($c['environment']==='production') {
        $url=parse_url($c['origin']);
        if (!filter_var($c['origin'],FILTER_VALIDATE_URL) || ($url['scheme']??'')!=='https' || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment']) || !empty($url['path']) || str_contains($c['origin'],'DOMINIO-A-CONFIRMAR')) $errors[]='Configure a origem HTTPS exata do domínio, sem caminho.';
        if (strtolower($c['db']['user'])==='root') $errors[]='Use um usuário exclusivo do banco, sem root.';
    }
    if (!preg_match('#^(?:/[a-zA-Z0-9_-]+)*$#',$c['base_path']??'')) $errors[]='base_path inválido.';
    $storage=$c['storage'];
    if (!is_dir($storage) && !mkdir($storage,0700,true)) $errors[]='Não foi possível criar o armazenamento privado.';
    $public=realpath(dirname(__DIR__).'/public_html');$real=realpath($storage);
    if ($real && $public) {
        $normalized=strtolower(str_replace('\\','/',$real));$web=strtolower(str_replace('\\','/',$public));
        if ($normalized===$web || str_starts_with($normalized,$web.'/')) $errors[]='Armazenamento não pode ficar na pasta pública.';
    }
    $probe=$storage.'/.preflight-'.bin2hex(random_bytes(8));
    if (@file_put_contents($probe,'ok',LOCK_EX)!==2) $errors[]='Armazenamento sem permissão de escrita.';
    elseif (!unlink($probe)) $errors[]='Não foi possível remover o arquivo de diagnóstico.';
    $version=(string)VC\scalar('SELECT VERSION()');echo 'Servidor de banco: '.$version."\n";
    $base=preg_replace('/[^0-9.].*/','',$version);$maria=str_contains($version,'MariaDB');
    if (version_compare($base,$maria?'10.6':'8.0.16','<')) $errors[]='Versão de banco anterior ao mínimo com restrições verificadas.';
    $tables=VC\query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $applied=[];
    if (in_array('schema_migrations',$tables,true)) foreach (VC\rows('SELECT version,checksum FROM schema_migrations') as $item) $applied[$item['version']]=$item['checksum'];
    $expected=[];
    foreach (glob(dirname(__DIR__).'/migrations/*.sql') as $file) {
        $name=basename($file);$expected[]=$name;
        if (!isset($applied[$name])) $errors[]='Migration pendente: '.$name;
        elseif (!hash_equals(hash_file('sha256',$file),$applied[$name])) $errors[]='Migration divergente: '.$name;
        preg_match_all('/CREATE TABLE(?: IF NOT EXISTS)?\s+([a-z_]+)/i',file_get_contents($file),$matches);
        foreach ($matches[1] as $table) if (!in_array($table,$tables,true)) $errors[]='Tabela ausente: '.$table;
    }
    foreach (array_diff(array_keys($applied),$expected) as $name) $errors[]='O banco possui uma migration não incluída neste pacote: '.$name;
    if (in_array('platform_state',$tables,true) && !VC\scalar('SELECT id FROM platform_state WHERE id=1')) $errors[]='Registro de auditoria da plataforma ausente.';
    if (in_array('admin_controls',$tables,true) && !VC\scalar('SELECT id FROM admin_controls WHERE id=1')) $errors[]='Configurações administrativas ausentes.';
    if (in_array('managed_systems',$tables,true) && VC\scalar("SELECT status FROM managed_systems WHERE slug='clinic'")!=='active') $errors[]='Sistema Clinic ausente ou em manutenção.';
    if (isset($args['production']) && in_array('users',$tables,true) && !VC\scalar("SELECT id FROM users WHERE platform_role='platform_admin' AND active=1 LIMIT 1")) $errors[]='Crie o administrador da plataforma antes da entrega.';
    if (isset($args['token-only']) && in_array('admin_controls',$tables,true)) {
        require_once dirname(__DIR__).'/server/app/Billing.php';
        $billing=VC\billingConfig();
        if (!$billing['enforce_access']) $errors[]='Ative enforce_access para exigir token (inclusive nos controles do administrador).';
        if ($billing['payments_enabled']) $errors[]='Esta entrega exige payments_enabled=false.';
        if (!VC\platformRegistrationEnabled()) $errors[]='Ative o cadastro para o cliente criar sua conta e resgatar o token.';
    }
    if (!is_file(dirname(__DIR__).'/server/vendor/pdf-package/dompdf/autoload.inc.php')) $errors[]='Biblioteca PDF ausente.';
} catch (Throwable $e) { $errors[]='Configuração ou banco indisponível: '.get_class($e); }
foreach (array_unique($errors) as $error) fwrite(STDERR,$error."\n");
if ($errors) exit(1);
echo "Pré-verificação aprovada: conexão, tabelas, migrations, chaves e armazenamento.\n";
echo "Confirme também HTTPS, cadastro, login e resgate de token pelo domínio real.\n";
