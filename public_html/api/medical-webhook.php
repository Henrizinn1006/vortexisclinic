<?php
declare(strict_types=1);
// Webhook de pagamentos de cobranças de pacientes do Vortexis Medical (contrato genérico de gateway). Diferente da assinatura SaaS.
// Assinatura: X-Vortexis-Signature: t=<unix>,v1=<hex HMAC-SHA256(segredo, "<t>.<corpo bruto>")>, janela de 5 minutos.
// Idempotente por (provider, id do evento); valor conferido no servidor contra o saldo da cobrança; estorno antes da confirmação => 409 sem gravar.
ini_set('display_errors','0'); date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
require dirname(__DIR__,2).'/server/medical/Core.php';
require dirname(__DIR__,2).'/server/medical/Domain.php';
use function VC\{fail,row,scalar,insert,query,now,json};
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') fail(405,'Método não permitido.');
    $tenant=(int)($_GET['tenant']??0); $raw=(string)file_get_contents('php://input',false,null,0,65537);
    if ($tenant<1 || strlen($raw)>65536) fail(400,'Requisição inválida.');
    $t=row("SELECT id,owner_user_id,timezone FROM tenants WHERE id=? AND product='medical' AND status='active'",[$tenant]);
    $cipher=$t?(VC\MD\tenantSettings($tenant)['webhook_secret']??null):null; if (!$cipher) fail(404,'Destino não encontrado.','not_found');
    $sig=[]; foreach (explode(',',(string)($_SERVER['HTTP_X_VORTEXIS_SIGNATURE']??'')) as $p) { [$k,$v]=array_pad(explode('=',trim($p),2),2,''); $sig[$k]=$v; }
    $ts=(int)($sig['t']??0); $expected=hash_hmac('sha256',$ts.'.'.$raw,VC\decrypt($cipher,'md_webhook:'.$tenant));
    if (!$ts || abs(time()-$ts)>300 || !hash_equals($expected,(string)($sig['v1']??''))) fail(401,'Assinatura inválida.','bad_signature');
    $e=json_decode($raw,true); if (!is_array($e)) fail(400,'JSON inválido.');
    $evId=(string)($e['id']??''); $provider=(string)($e['provider']??'generic'); $type=(string)($e['type']??''); $d=is_array($e['data']??null)?$e['data']:[];
    if (!preg_match('/^[A-Za-z0-9_.:-]{3,120}$/',$evId) || !preg_match('/^[a-z0-9_-]{2,30}$/',$provider) || !in_array($type,['payment.confirmed','payment.refunded'],true)) fail(422,'Evento inválido.');
    $occ=strtotime((string)($e['occurred_at']??'')); if (!$occ) fail(422,'occurred_at inválido.');
    $hash=hash('sha256',$raw); $actor=['id'=>(int)$t['owner_user_id'],'tenant_id'=>$tenant];
    $result=VC\tx($tenant,function() use($tenant,$t,$evId,$provider,$type,$d,$occ,$hash,$actor) {
        $old=row('SELECT * FROM md_webhook_events WHERE tenant_id=? AND provider=? AND event_id=? FOR UPDATE',[$tenant,$provider,$evId]);
        if ($old) { if (!hash_equals($old['payload_hash'],$hash)) fail(409,'Evento repetido com conteúdo diferente.','event_conflict'); return ['ok'=>true,'duplicate'=>true,'status'=>$old['status']]; }
        $log=function(string $status,string $detail,?int $rec=null,?int $pay=null) use($tenant,$provider,$evId,$type,$occ,$hash) { insert('md_webhook_events',['tenant_id'=>$tenant,'provider'=>$provider,'event_id'=>$evId,'kind'=>$type,'receivable_id'=>$rec,'payment_id'=>$pay,'occurred_at'=>gmdate('Y-m-d H:i:s',$occ),'payload_hash'=>$hash,'status'=>$status,'detail'=>$detail]); return ['ok'=>$status==='processed','status'=>$status,'detail'=>$detail]; };
        if ($type==='payment.confirmed') {
            $rid=(int)($d['receivable_id']??0); $r=row('SELECT * FROM md_receivables WHERE tenant_id=? AND id=? FOR UPDATE',[$tenant,$rid]);
            if (!$r) return $log('rejected','Cobrança inexistente neste ambiente.'); if ($r['canceled_at']) return $log('rejected','Cobrança cancelada.',$rid);
            $amt=VC\MD\cents($d['amount']??0,'valor',1); $c=['tenant_id'=>$tenant]; $bal=VC\MD\dbCents($r['amount'])-VC\MD\dbCents($r['discount'])-VC\MD\receivablePaid($c,$rid);
            if ($amt>$bal) return $log('rejected','Valor maior que o saldo em aberto ('.VC\MD\moneyLabel(max(0,$bal)).').',$rid);
            $paid=(new DateTimeImmutable('@'.$occ))->setTimezone(new DateTimeZone($t['timezone']))->format('Y-m-d');
            $pid=insert('md_payments',['tenant_id'=>$tenant,'receivable_id'=>$rid,'amount'=>VC\MD\dec($amt),'method'=>'outro','paid_on'=>$paid,'note'=>'Gateway '.$provider.' '.mb_substr((string)($d['reference']??$evId),0,120),'idempotency_key'=>'wh:'.$provider.':'.$evId,'source'=>'webhook','created_by'=>$t['owner_user_id']]);
            VC\MD\commissionOnPayment(['tenant_id'=>$tenant,'id'=>(int)$t['owner_user_id']],row('SELECT * FROM md_payments WHERE tenant_id=? AND id=?',[$tenant,$pid]),$r);
            VC\audit('md.finance.payment_webhook','md_payment',$pid,['amount'=>VC\MD\dec($amt),'receivable_id'=>$rid,'event'=>$evId],$actor);
            return $log('processed','Pagamento registrado.',$rid,$pid)+['payment_id'=>$pid];
        }
        $orig=row("SELECT * FROM md_webhook_events WHERE tenant_id=? AND provider=? AND event_id=? AND kind='payment.confirmed'",[$tenant,$provider,(string)($d['payment_event_id']??'')]);
        if (!$orig) fail(409,'Confirmação original ainda não recebida. Reenvie depois.','out_of_order');
        if ($orig['status']!=='processed') return $log('ignored','Confirmação original foi recusada; nada a estornar.');
        $p=row('SELECT * FROM md_payments WHERE tenant_id=? AND id=? FOR UPDATE',[$tenant,$orig['payment_id']]);
        if (!$p['reversed_at']) { query('UPDATE md_payments SET reversed_at=?,reversed_by=?,reversal_reason=? WHERE tenant_id=? AND id=?',[now(),$t['owner_user_id'],'Estorno informado pelo gateway ('.$evId.')',$tenant,$p['id']]);
            VC\MD\commissionCancel(['tenant_id'=>$tenant,'id'=>(int)$t['owner_user_id']],'payment_id',(int)$p['id']);
            VC\audit('md.finance.payment_reversed_webhook','md_payment',(int)$p['id'],['event'=>$evId],$actor); }
        return $log('processed',$p['reversed_at']?'Pagamento já estava estornado.':'Estorno registrado.',(int)$orig['receivable_id'],(int)$p['id']);
    });
    http_response_code(200); echo json($result);
} catch (VC\ApiError $e) { http_response_code($e->status); echo json(['ok'=>false,'code'=>$e->slug,'message'=>$e->getMessage()]); }
catch (Throwable $e) { error_log('VC medical webhook: '.get_class($e)); http_response_code(503); echo '{"ok":false}'; }
