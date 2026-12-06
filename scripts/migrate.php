<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/server/app/Core.php';
$pdo=VC\db();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL, applied_at DATETIME NOT NULL) ENGINE=InnoDB');
foreach (glob(dirname(__DIR__).'/migrations/*.sql') as $file) {
    $version=basename($file); $checksum=hash_file('sha256',$file);
    $existing=VC\row('SELECT * FROM schema_migrations WHERE version=?',[$version]);
    if ($existing) { if (!hash_equals($existing['checksum'],$checksum)) throw new RuntimeException('Migration aplicada foi alterada: '.$version); continue; }
    foreach (explode(';',file_get_contents($file)) as $statement) { if (trim($statement)!=='') $pdo->exec($statement); }
    VC\query('INSERT INTO schema_migrations VALUES (?,?,?)',[$version,$checksum,VC\now()]); echo $version." aplicada.\n";
}
echo "Banco atualizado.\n";
