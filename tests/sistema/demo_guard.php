<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);require dirname(__DIR__,2).'/server/app/Core.php';require dirname(__DIR__,2).'/server/app/Auth.php';
$c=VC\config();if($c['environment']!=='development'||$c['db']['name']!=='vortexis_v2_dev'||$c['origin']!=='http://127.0.0.1:4173')throw new RuntimeException('Demonstração permitida somente no banco local dedicado.');
if(($argv[1]??'')==='admin'&&!VC\row('SELECT id FROM users WHERE email=?',['admin@vortexis.test']))VC\tx(null,function(){$id=VC\insert('users',['name'=>'Administração · demonstração','email'=>'admin@vortexis.test','password_hash'=>VC\passwordHash('AdminLocal!2026'),'platform_role'=>'platform_admin']);VC\audit('demo.admin_created','user',$id,[],['id'=>null,'tenant_id'=>null]);});
echo 'development-only';
