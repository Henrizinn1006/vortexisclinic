<?php
declare(strict_types=1);
// Webhook de pagamentos do Vortexis Management (contrato genérico de gateway).
// Assinatura: cabeçalho X-Vortexis-Signature: t=<unix>,v1=<hex HMAC-SHA256(segredo, "<t>.<corpo bruto>")>, janela de 5 minutos.
// Idempotente por (provider, id do evento). Valor conferido no servidor contra o saldo do lançamento.
// Estorno que chega antes da confirmação responde 409 (o gateway reenvia depois) sem registrar nada.
ini_set('display_errors','0'); date_default_timezone_set('UTC');
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
require dirname(__DIR__,2).'/server/management/Notifications.php';
use function VC\{fail,row,scalar,insert,now,json,query};
try {
    if (($_SERVER['REQUEST_METHOD']??'')!=='POST') fail(405,'Método não permitido.');
    $tenant=(int)($_GET['tenant']??0); $raw=(string)file_get_contents('php://input',false,null,0,65537);
    if ($tenant<1 || strlen($raw)>65536) fail(400,'Requisição inválida.');
    $secretCipher=$tenant?(VC\MG\tenantSettings($tenant)['webhook_secret_hash']??null):null;
    if (!$secretCipher || !scalar("SELECT 1 FROM tenants WHERE id=? AND product='management' AND status='active'",[$tenant])) fail(404,'Destino não encontrado.','not_found');
    $sig=[]; foreach (explode(',',(string)($_SERVER['HTTP_X_VORTEXIS_SIGNATURE']??'')) as $p) { [$k,$v]=array_pad(explode('=',trim($p),2),2,''); $sig[$k]=$v; }
    $ts=(int)($sig['t']??0); $expected=hash_hmac('sha256',$ts.'.'.$raw,VC\decrypt($secretCipher,'mg_webhook:'.$tenant));
    if (!$ts || abs(time()-$ts)>300 || !hash_equals($expected,(string)($sig['v1']??''))) fail(401,'Assinatura inválida.','bad_signature');
    $e=json_decode($raw,true); if (!is_array($e)) fail(400,'JSON inválido.');
    $evId=(string)($e['id']??''); $provider=(string)($e['provider']??'generic'); $type=(string)($e['type']??''); $d=is_array($e['data']??null)?$e['data']:[];
    if (!preg_match('/^[A-Za-z0-9_.:-]{3,120}$/',$evId) || !preg_match('/^[a-z0-9_-]{2,30}$/',$provider) || !in_array($type,['payment.confirmed','payment.refunded'],true)) fail(422,'Evento inválido.');
    $occ=strtotime((string)($e['occurred_at']??'')); if (!$occ) fail(422,'occurred_at inválido.');
    $c=VC\MG\systemContext($tenant); $hash=hash('sha256',$raw);
    $result=VC\tx($tenant,function() use($c,$tenant,$evId,$provider,$type,$d,$occ,$hash) {
        $old=row('SELECT * FROM mg_webhook_events WHERE tenant_id=? AND provider=? AND event_id=? FOR UPDATE',[$tenant,$provider,$evId]);
        if ($old) { if (!hash_equals($old['payload_hash'],$hash) && $old['status']!=='rejected') fail(409,'Evento repetido com conteúdo diferente.','event_conflict'); return ['ok'=>true,'duplicate'=>true,'status'=>$old['status']]; }
        $log=function(string $status,string $detail,?int $entry=null,?int $payment=null) use($tenant,$provider,$evId,$type,$occ,$hash) { insert('mg_webhook_events',['tenant_id'=>$tenant,'provider'=>$provider,'event_id'=>$evId,'kind'=>$type,'entry_id'=>$entry,'occurred_at'=>gmdate('Y-m-d H:i:s',$occ),'payload_hash'=>$hash,'status'=>$status,'detail'=>$detail,'payment_id'=>$payment]); return ['ok'=>$status==='processed','status'=>$status,'detail'=>$detail]; };
        if ($type==='payment.confirmed') {
            $entry=(int)($d['entry_id']??0); $en=row('SELECT * FROM mg_billing_entries WHERE tenant_id=? AND id=? FOR UPDATE',[$tenant,$entry]);
            if (!$en) return $log('rejected','Lançamento inexistente neste ambiente.');
            if ($en['status']==='canceled') return $log('rejected','Lançamento cancelado.',$entry);
            $amt=VC\MG\cents($d['amount']??0,'valor',1); $left=VC\MG\dbCents($en['amount'])-VC\MG\entryReceived($tenant,$entry);
            if ($amt>$left) return $log('rejected','Valor ('.VC\MG\moneyLabel($amt).') maior que o saldo em aberto ('.VC\MG\moneyLabel(max(0,$left)).').',$entry);
            $tz=new DateTimeZone($c['tenant']['timezone']); $paid=(new DateTimeImmutable('@'.$occ))->setTimezone($tz)->format('Y-m-d');
            $method=in_array($d['method']??'',array_keys(VC\MG\METHODS),true)?$d['method']:'gateway';
            $p=VC\MG\registerPayment($c,['idempotency_key'=>'wh:'.$provider.':'.$evId,'method'=>$method,'paid_on'=>$paid,'fee'=>$d['fee']??0,'reference'=>mb_substr((string)($d['reference']??$evId),0,120),'allocations'=>[['entry_id'=>$entry,'amount'=>$d['amount']]]],'webhook');
            return $log('processed','Pagamento registrado.',$entry,$p['id']) + ['payment_id'=>$p['id']];
        }
        $orig=row("SELECT * FROM mg_webhook_events WHERE tenant_id=? AND provider=? AND event_id=? AND kind='payment.confirmed'",[$tenant,$provider,(string)($d['payment_event_id']??'')]);
        if (!$orig) fail(409,'Confirmação original ainda não recebida. Reenvie depois.','out_of_order');   // nada é gravado: a retentativa processa
        if ($orig['status']!=='processed') return $log('ignored','Confirmação original foi recusada; nada a estornar.',$orig['entry_id']?(int)$orig['entry_id']:null);
        $r=VC\MG\refundPayment($c,(int)$orig['payment_id'],'Estorno informado pelo gateway ('.$evId.')','webhook','wh:'.$provider.':'.$evId);
        return $log('processed',$r['replayed']?'Pagamento já estava estornado.':'Estorno registrado.',(int)$orig['entry_id'],$r['id']);
    });
    http_response_code(200); echo json($result);
} catch (VC\ApiError $e) { http_response_code($e->status); echo json(['ok'=>false,'code'=>$e->slug,'message'=>$e->getMessage()]); }
catch (Throwable $e) { error_log('VC management webhook: '.get_class($e).' '.$e->getMessage()); http_response_code(503); echo '{"ok":false}'; }
