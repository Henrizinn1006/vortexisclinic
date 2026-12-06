<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__,2);$source=require $root.'/config/clinic.php';
if($source['environment']!=='development')throw new RuntimeException('Somente desenvolvimento.');
$action=$argv[1]??'';$dbName=$argv[2]??'';
if(!preg_match('/^vortexis_v2_test_[a-f0-9]+$/D',$dbName))throw new RuntimeException('Banco de testes inválido.');
$admin=json_decode(file_get_contents($root.'/.tools/mysql-root.json'),true);
$pdo=new PDO('mysql:host=127.0.0.1;port='.$admin['port'].';charset=utf8mb4','root',$admin['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if($action==='init'){
    $fixture=$argv[3];$port=(int)$argv[4];$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");$pdo->exec("GRANT ALL PRIVILEGES ON `$dbName`.* TO 'vortexis_dev'@'localhost'");
    $source['db']['name']=$dbName;$source['origin']='http://127.0.0.1:'.$port;$source['storage']=$fixture.'/var';
    file_put_contents($fixture.'/config/clinic.php','<?php return json_decode(base64_decode(\''.base64_encode(json_encode($source)).'\'),true);');
    echo "Fixture criada.\n";exit;
}
$pdo->exec("USE `$dbName`");
if($action==='admin'){
    $hash=password_hash('AdministradorTeste!2026',PASSWORD_DEFAULT);$st=$pdo->prepare("INSERT INTO users(name,email,password_hash,platform_role) VALUES ('Admin sintético','admin@example.test',?,'platform_admin')");$st->execute([$hash]);echo "Admin sintético criado.\n";
}
if($action==='clear-limits')$pdo->exec('DELETE FROM auth_limits');
if($action==='inspect'){
    $rows=$pdo->query('SELECT encrypted_payload FROM clinical_records UNION ALL SELECT encrypted_payload FROM restricted_records')->fetchAll(PDO::FETCH_COLUMN);
    $plain=implode('',$rows);$data=['encrypted'=>!str_contains($plain,'sigiloso-test'),'records'=>count($rows),'patients'=>(int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn(),'audit'=>(int)$pdo->query('SELECT COUNT(*) FROM audit_logs')->fetchColumn()];echo json_encode($data);
}
if($action==='expire-auth')$pdo->exec("UPDATE user_sessions SET reauthenticated_at='2000-01-01 00:00:00'");
if($action==='foreign-key'){
    $p=$pdo->query('SELECT * FROM patients ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);$other=$pdo->query('SELECT id FROM tenants WHERE id<>'.(int)$p['tenant_id'].' LIMIT 1')->fetchColumn();
    try{$st=$pdo->prepare("INSERT INTO invoices(tenant_id,patient_id,professional_id,description,amount_cents,due_date) VALUES (?,?,?,'FK test',100,'2026-01-01')");$st->execute([$other,$p['id'],$p['professional_id']]);throw new RuntimeException('FK não rejeitou');}catch(PDOException $e){if($e->getCode()!=='23000')throw $e;echo 'cross-tenant-fk-blocked';}
}
