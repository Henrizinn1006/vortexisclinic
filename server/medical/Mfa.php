<?php
declare(strict_types=1);
// Segundo fator (TOTP, RFC 6238) do Vortexis Medical. Obrigatório para gestores, médicos e auditores antes de qualquer dado do ambiente.
// O segredo fica cifrado, o código não pode ser reutilizado (último passo guardado) e há códigos de recuperação de uso único (só o hash).
// A confirmação vale para a sessão atual; sair ou trocar de dispositivo exige de novo.
namespace VC\MD;

require_once __DIR__.'/Core.php';
use function VC\{fail,query,row,scalar,now,json,body,text,encrypt,decrypt,authLimit};

function base32Encode(string $raw): string { $a='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits=''; foreach (str_split($raw) as $ch) $bits.=str_pad(decbin(ord($ch)),8,'0',STR_PAD_LEFT); $out=''; foreach (str_split($bits,5) as $chunk) $out.=$a[bindec(str_pad($chunk,5,'0'))]; return $out; }
function base32Decode(string $b32): string { $a='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits=''; foreach (str_split(strtoupper($b32)) as $ch) { $i=strpos($a,$ch); if ($i===false) continue; $bits.=str_pad(decbin($i),5,'0',STR_PAD_LEFT); } $out=''; foreach (str_split($bits,8) as $byte) if (strlen($byte)===8) $out.=chr(bindec($byte)); return $out; }
function totpAt(string $secret,int $step): string {
    $h=hash_hmac('sha1',pack('N2',0,$step),$secret,true); $o=ord($h[19])&0xf;
    $n=((ord($h[$o])&0x7f)<<24)|(ord($h[$o+1])<<16)|(ord($h[$o+2])<<8)|ord($h[$o+3]);
    return str_pad((string)($n%1000000),6,'0',STR_PAD_LEFT);
}
/** Confere o código (janela de ±1 passo de 30 s) e devolve o passo aceito, rejeitando reutilização. */
function totpCheck(string $secret,string $code,int $lastStep): ?int {
    if (!preg_match('/^\d{6}$/D',$code)) return null; $now=intdiv(time(),30);
    for ($s=$now-1;$s<=$now+1;$s++) if ($s>$lastStep && hash_equals(totpAt($secret,$s),$code)) return $s;
    return null;
}
function mfaPurpose(int $user): string { return "md_mfa:$user"; }
function markSession(array $u): void { $_SESSION['md_mfa']=hash('sha256',$u['session_id'].'|mfa'); }

function mfaRoute(string $route,string $method): mixed {
    $u=sessionUser(); $id=(int)$u['id'];
    $f=row('SELECT * FROM md_mfa WHERE user_id=?',[$id]);
    if ($route==='account/mfa' && $method==='GET') return ['enrolled'=>(bool)($f['confirmed_at']??null),'session_ok'=>(($_SESSION['md_mfa']??'')!=='' && hash_equals((string)$_SESSION['md_mfa'],hash('sha256',$u['session_id'].'|mfa')))];
    // Cadastro: gera segredo novo enquanto não confirmado. Depois de confirmado, só a gestão redefine (team/{id}/mfa-reset).
    if ($route==='account/mfa/setup' && $method==='POST') {
        if ($f && $f['confirmed_at']) fail(409,'O segundo fator já está ativo. Para trocar de aparelho, peça à gestão para redefinir.','mfa_enrolled');
        authLimit('md-mfa-setup',(string)$id,10);
        $secret=random_bytes(20); $cipher=encrypt(base32Encode($secret),mfaPurpose($id));
        \VC\tx(null,fn()=>query('INSERT INTO md_mfa(user_id,encrypted_secret,recovery_json) VALUES (?,?,?) ON DUPLICATE KEY UPDATE encrypted_secret=VALUES(encrypted_secret),last_step=0',[$id,$cipher,'[]']));
        $b32=base32Encode($secret);
        return ['secret'=>$b32,'otpauth'=>'otpauth://totp/'.rawurlencode('Vortexis Medical:'.$u['email']).'?secret='.$b32.'&issuer='.rawurlencode('Vortexis Medical').'&algorithm=SHA1&digits=6&period=30'];
    }
    if ($route==='account/mfa/confirm' && $method==='POST') {
        if (!$f || $f['confirmed_at']) fail(409,'Inicie o cadastro do segundo fator.'); authLimit('md-mfa',(string)$id,8);
        $step=totpCheck(base32Decode(decrypt($f['encrypted_secret'],mfaPurpose($id))),text(body(),'code',6,6),(int)$f['last_step']); if ($step===null) fail(422,'Código inválido. Confira o horário do aparelho.','mfa_invalid');
        $codes=[]; $hashes=[]; for ($i=0;$i<8;$i++) { $c=strtoupper(bin2hex(random_bytes(5))); $codes[]=$c; $hashes[]=hash('sha256',$c); }
        \VC\tx(null,function() use($id,$step,$hashes) { query('UPDATE md_mfa SET confirmed_at=?,last_step=?,recovery_json=? WHERE user_id=?',[now(),$step,json($hashes),$id]); \VC\audit('md.mfa.enrolled','user',$id,[],['id'=>$id,'tenant_id'=>null]); });
        markSession($u); return ['enrolled'=>true,'recovery_codes'=>$codes];
    }
    if ($route==='account/mfa/verify' && $method==='POST') {
        if (!$f || !$f['confirmed_at']) fail(409,'Cadastre o segundo fator primeiro.','mfa_not_enrolled'); authLimit('md-mfa',(string)$id,8);
        $d=body(); $code=strtoupper(trim((string)($d['code']??'')));
        return \VC\tx(null,function() use($u,$id,$code) {
            $f=row('SELECT * FROM md_mfa WHERE user_id=? FOR UPDATE',[$id]);
            $step=totpCheck(base32Decode(decrypt($f['encrypted_secret'],mfaPurpose($id))),$code,(int)$f['last_step']);
            if ($step!==null) { query('UPDATE md_mfa SET last_step=? WHERE user_id=?',[$step,$id]); markSession($u); return ['verified'=>true]; }
            $codes=json_decode($f['recovery_json'],true)?:[]; $i=array_search(hash('sha256',$code),$codes,true);
            if ($i===false) fail(422,'Código inválido.','mfa_invalid');
            unset($codes[$i]); query('UPDATE md_mfa SET recovery_json=? WHERE user_id=?',[json(array_values($codes)),$id]);
            \VC\audit('md.mfa.recovery_used','user',$id,['remaining'=>count($codes)],['id'=>$id,'tenant_id'=>null]); markSession($u);
            return ['verified'=>true,'recovery_remaining'=>count($codes)];
        });
    }
    fail(404,'Operação não encontrada.');
}
/** Gestão redefine o segundo fator de alguém da equipe (troca de aparelho). Exige senha recente da própria gestão; fica auditado. */
function mfaReset(array $c,int $user): array {
    recentAuth($c); if (!scalar('SELECT 1 FROM md_memberships WHERE tenant_id=? AND user_id=?',[$c['tenant_id'],$user])) fail(404,'Pessoa não encontrada.');
    if ($user===$c['id']) fail(422,'Peça a outra pessoa da gestão para redefinir o seu segundo fator.');
    return write($c,function() use($c,$user) { query('DELETE FROM md_mfa WHERE user_id=?',[$user]); trail($c,'mfa.reset','user',$user); return ['reset'=>true]; });
}
