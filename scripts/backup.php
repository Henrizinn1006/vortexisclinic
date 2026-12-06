<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
// Backup cifrado em fluxo. Não escreve SQL, chaves ou documentos em claro no disco.
if(isset($argv[4]))define('VC_CONFIG_PATH',realpath($argv[4])?:throw new RuntimeException('Configuração não encontrada.'));
require dirname(__DIR__).'/server/app/Core.php';
const MAGIC="VCBACKUP1\n";
function privatePath(string $path):string{
    $parent=realpath(dirname($path));if(!$parent)throw new RuntimeException('A pasta de destino deve existir.');
    $absolute=$parent.DIRECTORY_SEPARATOR.basename($path);$public=realpath(dirname(__DIR__).'/public_html');
    $normalized=strtolower(str_replace('\\','/',$absolute));$web=strtolower(str_replace('\\','/',$public));
    if($normalized===$web||str_starts_with($normalized,$web.'/'))throw new RuntimeException('Use um destino fora de public_html.');return $absolute;
}
function keyRead(string $path):string{$key=base64_decode(trim(file_get_contents(privatePath($path))),true);if($key===false||strlen($key)!==32)throw new RuntimeException('Chave de backup inválida.');return $key;}
function putChunk($out,string &$state,array $data,bool $final=false):void{
    $cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,VC\json($data),'VortexisClinic backup v1',$final?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:0);
    $packet=pack('N',strlen($cipher)).$cipher;if(fwrite($out,$packet)!==strlen($packet))throw new RuntimeException('Falha na escrita do backup.');
}
function exactRead($in,int $bytes):string{$value='';while(strlen($value)<$bytes&&!feof($in)){$part=fread($in,min(1048576,$bytes-strlen($value)));if($part===false)throw new RuntimeException('Falha na leitura.');$value.=$part;}if(strlen($value)!==$bytes)throw new RuntimeException('Backup truncado.');return $value;}
function readBackup(string $path,string $key,callable $consume):void{
    $in=fopen(privatePath($path),'rb');if(!$in)throw new RuntimeException('Backup indisponível.');
    try{if(exactRead($in,strlen(MAGIC))!==MAGIC)throw new RuntimeException('Formato inválido.');$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull(exactRead($in,24),$key);$finished=false;
        while(!$finished){$length=unpack('N',exactRead($in,4))[1];if($length<17||$length>40000000)throw new RuntimeException('Bloco inválido.');$result=sodium_crypto_secretstream_xchacha20poly1305_pull($state,exactRead($in,$length),'VortexisClinic backup v1');if($result===false)throw new RuntimeException('Autenticação do backup falhou.');[$plain,$tag]=$result;$data=json_decode($plain,true,32,JSON_THROW_ON_ERROR);$consume($data);$finished=$tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;}
        if(fread($in,1)!=='')throw new RuntimeException('Conteúdo inesperado após o fim.');
    }finally{fclose($in);}
}
function versions():array{$list=[];foreach(glob(dirname(__DIR__).'/migrations/*.sql')as$file)$list[basename($file)]=hash_file('sha256',$file);return $list;}
try{
    $command=$argv[1]??'';$file=$argv[2]??'';$keyFile=$argv[3]??'';
    if($command==='keygen'){$out=fopen(privatePath($file),'x');if(!$out)throw new RuntimeException('O destino já existe ou não permite escrita.');fwrite($out,base64_encode(random_bytes(32))."\n");fclose($out);chmod($file,0600);echo "Chave criada. Guarde uma cópia independente e protegida.\n";exit;}
    if(!in_array($command,['create','verify','restore'],true))exit("Uso: backup.php keygen CHAVE | create|verify ARQUIVO CHAVE [CONFIG] | restore ARQUIVO CHAVE CONFIG_VAZIA CHAVES_RECUPERADAS\n");
    $key=keyRead($keyFile);
    if($command==='create'){
        $file=privatePath($file);$out=fopen($file,'x');if(!$out)throw new RuntimeException('Backup existente ou destino inválido.');chmod($file,0600);
        try{
            [$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);fwrite($out,MAGIC.$header);
            VC\db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');VC\db()->beginTransaction();
            // Primeira leitura inicia o snapshot consistente InnoDB.
            $applied=VC\rows('SELECT * FROM schema_migrations ORDER BY version');$migrations=versions();
            foreach($applied as$item){if(($migrations[$item['version']]??'')!==$item['checksum'])throw new RuntimeException('Migration divergente.');}
            if(count($applied)!==count($migrations))throw new RuntimeException('Aplique as migrations antes do backup.');
            $tables=VC\query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$c=VC\config();
            putChunk($out,$state,['type'=>'manifest','version'=>1,'created_at'=>VC\now(),'migrations'=>$migrations,'tables'=>$tables]);
            putChunk($out,$state,['type'=>'keys','active_key'=>$c['active_key'],'keys'=>$c['keys'],'audit_key'=>$c['audit_key'],'rate_limit_key'=>$c['rate_limit_key']]);
            $count=0;$files=0;
            foreach($tables as$table){if(!preg_match('/^[a-z_]+$/',$table))throw new RuntimeException('Tabela inesperada.');if(in_array($table,['user_sessions','auth_limits']))continue;
                $stmt=VC\query("SELECT * FROM `$table`");while($row=$stmt->fetch()){putChunk($out,$state,['type'=>'row','table'=>$table,'data'=>$row]);$count++;
                    if($table==='documents'){$name=$row['storage_name'];if(!preg_match('/^[a-f0-9]{64}$/',$name))throw new RuntimeException('Nome de documento inválido.');$cipher=file_get_contents($c['storage'].'/documents/'.$name.'.vault');if($cipher===false||!hash_equals($row['ciphertext_hash'],hash('sha256',$cipher)))throw new RuntimeException('Documento ausente ou corrompido.');putChunk($out,$state,['type'=>'file','name'=>$name,'data'=>base64_encode($cipher)]);$files++;}
                    // Produtos integrados (Products.php): arquivos cifrados de cada produto ficam na própria pasta privada, inclusive os removidos da ficha, para retenção.
                    foreach(VC\SUITE_PRODUCTS as$p){if($table!==$p['files_table'])continue;$name=$row['storage_name'];if(!preg_match('/^[a-f0-9]{64}$/',$name))throw new RuntimeException('Nome de arquivo inválido.');$cipher=file_get_contents($c['storage'].'/'.$p['files'].'/'.$name.'.vault');if($cipher===false||!hash_equals($row['ciphertext_hash'],hash('sha256',$cipher)))throw new RuntimeException('Arquivo ausente ou corrompido: '.$p['files'].'.');putChunk($out,$state,['type'=>'file','dir'=>$p['files'],'name'=>$name,'data'=>base64_encode($cipher)]);$files++;}
                }
            }
            putChunk($out,$state,['type'=>'end','rows'=>$count,'files'=>$files],true);VC\db()->commit();
        }catch(Throwable $e){if(VC\db()->inTransaction())VC\db()->rollBack();fclose($out);unlink($file);throw $e;}
        fclose($out);echo "Backup cifrado criado: $count linhas, $files arquivos. Sessões excluídas.\n";exit;
    }
    $manifest=null;$keys=null;$counts=['rows'=>0,'files'=>0];$end=null;
    readBackup($file,$key,function($data)use(&$manifest,&$keys,&$counts,&$end){
        if($end!==null)throw new RuntimeException('Ordem inválida.');
        switch($data['type']??''){
            case 'manifest':if($manifest!==null||$data['version']!==1||$data['migrations']!==versions())throw new RuntimeException('Versão do backup incompatível.');$manifest=$data;break;
            case 'keys':if(!$manifest||$keys!==null)throw new RuntimeException('Chaves inválidas.');$keys=array_diff_key($data,['type'=>true]);break;
            case 'row':if(!$keys||!in_array($data['table'],$manifest['tables'],true)||!preg_match('/^[a-z_]+$/',$data['table']))throw new RuntimeException('Tabela inválida.');foreach(array_keys($data['data'])as$column)if(!preg_match('/^[a-z_]+$/',$column))throw new RuntimeException('Coluna inválida.');$counts['rows']++;break;
            case 'file':if(!preg_match('/^[a-f0-9]{64}$/',$data['name'])||base64_decode($data['data'],true)===false)throw new RuntimeException('Arquivo inválido.');$counts['files']++;break;
            case 'end':$end=$data;break;
            default:throw new RuntimeException('Tipo inválido.');
        }
    });
    if(!$keys||!$end||$end['rows']!==$counts['rows']||$end['files']!==$counts['files'])throw new RuntimeException('Backup incompleto.');
    if($command==='verify'){echo "Backup autenticado: {$counts['rows']} linhas, {$counts['files']} arquivos.\n";exit;}
    if(!defined('VC_CONFIG_PATH')||empty($argv[5]))throw new RuntimeException('Informe configuração do banco vazio e caminho para as chaves recuperadas.');
    $recovered=privatePath($argv[5]);if(file_exists($recovered))throw new RuntimeException('Arquivo de chaves já existe.');
    if(VC\query('SHOW TABLES')->fetchColumn()!==false)throw new RuntimeException('Restauração aceita somente um banco SEM TABELAS. Nenhum dado será sobrescrito.');
    $storage=VC\config()['storage'].'/documents';if(is_dir($storage)&&count(scandir($storage))>2)throw new RuntimeException('Pasta de documentos deve estar vazia.');
    // Toda a autenticação ocorre antes da primeira alteração no banco de destino.
    (static function(){require __DIR__.'/migrate.php';})();
    $tables=VC\query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);$expected=$manifest['tables'];sort($tables);sort($expected);if($tables!==$expected)throw new RuntimeException('Tabelas incompatíveis.');
    if(!is_dir($storage)&&!mkdir($storage,0700,true))throw new RuntimeException('Pasta privada indisponível.');
    VC\db()->exec('SET FOREIGN_KEY_CHECKS=0');VC\db()->beginTransaction();
    try{
        foreach($tables as$table)VC\db()->exec("DELETE FROM `$table`");
        readBackup($file,$key,function($data)use($storage){
            if($data['type']==='row'){
                if(in_array($data['table'],['user_sessions','auth_limits']))return;
                $columns=implode(',',array_map(fn($name)=>'`'.$name.'`',array_keys($data['data'])));$marks=implode(',',array_fill(0,count($data['data']),'?'));
                VC\query('INSERT INTO `'.$data['table']."` ($columns) VALUES ($marks)",array_values($data['data']));
            }elseif($data['type']==='file'){if(!preg_match('/^[a-f0-9]{64}$/D',(string)$data['name']))throw new RuntimeException('Arquivo inválido.');$dir=in_array($data['dir']??'',array_column(VC\SUITE_PRODUCTS,'files'),true)?dirname($storage).'/'.$data['dir']:$storage;if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Pasta privada indisponível.');$path=$dir.'/'.$data['name'].'.vault';$content=base64_decode($data['data'],true);if(file_put_contents($path,$content,LOCK_EX)!==strlen($content))throw new RuntimeException('Falha ao recuperar documento.');chmod($path,0600);}
        });
        $out=fopen($recovered,'x');if(!$out)throw new RuntimeException('Destino de chaves indisponível.');fwrite($out,"<?php\nreturn ".var_export($keys,true).";\n");fclose($out);chmod($recovered,0600);
        VC\db()->commit();
    }catch(Throwable $e){if(VC\db()->inTransaction())VC\db()->rollBack();throw $e;}finally{VC\db()->exec('SET FOREIGN_KEY_CHECKS=1');}
    echo "Restauração concluída. Mescle as chaves recuperadas à configuração privada antes de acessar. Sessões antigas não foram recuperadas.\n";
}catch(Throwable $error){fwrite(STDERR,"Falha: ".$error->getMessage()."\n");exit(1);}
