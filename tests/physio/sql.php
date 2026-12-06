<?php
declare(strict_types=1);
// Utilitário exclusivo de testes: executa SQL em banco descartável vortexis_v2_test_*. Recusa qualquer outro banco ou ambiente.
if (PHP_SAPI!=='cli') exit(1);
$root=dirname(__DIR__,2); $source=require $root.'/config/clinic.php';
if ($source['environment']!=='development') throw new RuntimeException('Somente desenvolvimento.');
$db=$argv[1]??''; $sql=$argv[2]??'';
if (!preg_match('/^vortexis_v2_test_[a-f0-9]+$/D',$db)) throw new RuntimeException('Banco de testes inválido.');
$admin=json_decode(file_get_contents($root.'/.tools/mysql-root.json'),true);
$pdo=new PDO('mysql:host=127.0.0.1;port='.$admin['port'].';dbname='.$db.';charset=utf8mb4','root',$admin['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$st=$pdo->query($sql); echo json_encode(preg_match('/^\s*SELECT/i',$sql)?$st->fetchAll():['affected'=>$st->rowCount()]);
