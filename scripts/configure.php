<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Entrada JSON por STDIN: evita senha na linha de comando/histórico.
$target=dirname(__DIR__).'/config/clinic.php';
if(is_file($target))throw new RuntimeException('Configuração existente: não será sobrescrita.');
$input=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
$config=require dirname(__DIR__).'/config/clinic.example.php';
$origin=rtrim((string)($input['origin']??''),'/');$url=parse_url($origin);
if(!filter_var($origin,FILTER_VALIDATE_URL)||($url['scheme']??'')!=='https'||empty($url['host'])||isset($url['path'])||isset($url['query'])||isset($url['fragment'])||isset($url['user']))throw new RuntimeException('origin deve ser https://seu-dominio sem caminho.');
$config['origin']=$origin;$config['base_path']=$input['base_path']??'';
foreach (['registration_enabled','token_only'] as $flag) if (isset($input[$flag]) && !is_bool($input[$flag])) throw new RuntimeException($flag.' deve ser booleano.');
$config['registration_enabled']=$input['registration_enabled']??false;
$tokenOnly=$input['token_only']??false;
$billingTarget=dirname(__DIR__).'/config/billing.php';
if ($tokenOnly && is_file($billingTarget)) throw new RuntimeException('Configuração de cobrança existente: não será sobrescrita.');
if(!preg_match('#^(?:/[a-zA-Z0-9_-]+)*$#',$config['base_path']))throw new RuntimeException('base_path inválido.');
foreach(['host','name','user','password'] as $key){if(!is_string($input['db'][$key]??null)||$input['db'][$key]==='')throw new RuntimeException('Preencha db.'.$key);$config['db'][$key]=$input['db'][$key];}
if(!preg_match('/^[a-zA-Z0-9_.-]+$/',$config['db']['host'])||!preg_match('/^[a-zA-Z0-9_]+$/',$config['db']['name']))throw new RuntimeException('Host ou banco inválido.');
$config['db']['port']=filter_var($input['db']['port']??3306,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]]);
if(!$config['db']['port'])throw new RuntimeException('Porta inválida.');
$config['keys']['k1']=base64_encode(random_bytes(32));foreach(['audit_key','rate_limit_key'] as $key)$config[$key]=base64_encode(random_bytes(32));
$handle=fopen($target,'x');if(!$handle)throw new RuntimeException('Não foi possível criar a configuração.');
$serialized=var_export($config,true);
// Mantém o armazenamento relativo à instalação, inclusive ao preparar o pacote em outro computador.
$serialized=str_replace("'storage' => ".var_export($config['storage'],true),"'storage' => __DIR__ . '/../var/clinic'",$serialized);
$written=fwrite($handle,"<?php\nreturn ".$serialized.";\n");fclose($handle);chmod($target,0600);
if ($written===false) throw new RuntimeException('Falha ao gravar configuração.');
if ($tokenOnly) {
    $billing=require dirname(__DIR__).'/config/billing.example.php';
    $billing['enforce_access']=true;$billing['payments_enabled']=false;
    $billing['public_url']=$origin.$config['base_path'];
    $handle=fopen($billingTarget,'x');if (!$handle) throw new RuntimeException('Não foi possível criar billing.php.');
    $written=fwrite($handle,"<?php\nreturn ".var_export($billing,true).";\n");fclose($handle);chmod($billingTarget,0600);
    if ($written===false) throw new RuntimeException('Falha ao gravar cobrança.');
}
echo 'Configuração de produção criada. Cadastro público '.($config['registration_enabled']?'ativado':'desativado').". Execute migrate.php.\n";
if ($tokenOnly) echo "Acesso por token ativado; pagamentos desativados.\n";
