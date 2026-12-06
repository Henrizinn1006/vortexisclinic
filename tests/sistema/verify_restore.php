<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$source=require $argv[1];$target=require $argv[2];$recovered=require $argv[3];$target=array_replace($target,$recovered);
foreach([$source,$target]as$c)if($c['environment']!=='development'||!preg_match('/^vortexis_v2_test_[a-f0-9]+$/',$c['db']['name']))throw new RuntimeException('Somente testes.');
function connect(array $c):PDO{return new PDO("mysql:host={$c['db']['host']};port={$c['db']['port']};dbname={$c['db']['name']};charset=utf8mb4",$c['db']['user'],$c['db']['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);}
$a=connect($source);$b=connect($target);$count=0;
foreach($a->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN)as$table){
    $restored=$b->query("SELECT * FROM `$table`")->fetchAll();
    if(in_array($table,['user_sessions','auth_limits'])){if($restored)throw new RuntimeException('Sessões recuperadas indevidamente.');continue;}
    $before=$a->query("SELECT * FROM `$table`")->fetchAll();$normalize=fn($rows)=>array_map('json_encode',$rows);$one=$normalize($before);$two=$normalize($restored);sort($one);sort($two);if($one!==$two)throw new RuntimeException('Diferença em '.$table);$count+=count($before);
}
foreach($b->query('SELECT * FROM documents')->fetchAll()as$document){$name=$document['storage_name'].'.vault';$original=file_get_contents($source['storage'].'/documents/'.$name);$copy=file_get_contents($target['storage'].'/documents/'.$name);if($original!==$copy)throw new RuntimeException('Arquivo divergente.');}
// Confere capacidade de decifrar o conteúdo clínico após recuperar as chaves.
file_put_contents(dirname($argv[2]).'/verified.php','<?php return '.var_export($target,true).';');define('VC_CONFIG_PATH',dirname($argv[2]).'/verified.php');require dirname(__DIR__,2).'/server/app/Core.php';
foreach(VC\rows('SELECT * FROM clinical_records')as$r){$plain=VC\decrypt($r['encrypted_payload'],"{$r['tenant_id']}:clinical:{$r['id']}:v{$r['version']}");json_decode($plain,true,32,JSON_THROW_ON_ERROR);}
echo "Restaurado e conferido: $count linhas, documentos idênticos, conteúdo clínico decifrado e sessões invalidadas.\n";
