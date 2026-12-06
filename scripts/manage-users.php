<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/server/app/Core.php';require dirname(__DIR__).'/server/app/Auth.php';
$command=$argv[1]??'';if(!in_array($command,['create-admin','reset-password'],true))exit("Uso: php scripts/manage-users.php create-admin|reset-password < entrada-privada.json\n");
$d=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);$email=strtolower(VC\text($d,'email',3,254));
if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new RuntimeException('E-mail inválido.');$password=VC\passwordValue($d);
$user=VC\row('SELECT * FROM users WHERE email=?',[$email]);
if($command==='create-admin'){
    if($user)throw new RuntimeException('Usuário existente.');$name=VC\text($d,'name',2,100);
    VC\tx(null,function()use($name,$email,$password){$id=VC\insert('users',['name'=>$name,'email'=>$email,'password_hash'=>VC\passwordHash($password),'platform_role'=>'platform_admin','must_change_password'=>1]);VC\audit('operator.admin_created','user',$id,[],['id'=>null,'tenant_id'=>null]);});
}else{
    if(!$user)throw new RuntimeException('Usuário inexistente.');$reason=VC\text($d,'reason',10,300);$tenant=VC\scalar('SELECT tenant_id FROM tenant_users WHERE user_id=?',[$user['id']]);
    VC\tx($tenant?(int)$tenant:null,function()use($user,$password,$reason,$tenant){VC\query('UPDATE users SET password_hash=?,must_change_password=1,updated_at=? WHERE id=?',[VC\passwordHash($password),VC\now(),$user['id']]);VC\query('UPDATE user_sessions SET revoked_at=? WHERE user_id=?',[VC\now(),$user['id']]);VC\audit('operator.password_reset','user',(int)$user['id'],['reason'=>$reason],['id'=>null,'tenant_id'=>$tenant?(int)$tenant:null]);});
}
echo "Operação registrada. Troca de senha obrigatória no próximo acesso.\n";
