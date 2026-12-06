<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/Billing.php';

// A URL da API é fixa. Nenhuma URL enviada pelo navegador ou webhook é requisitada.
function mpRequest(string $method,string $path,?array $payload=null,?string $key=null): array {
    $c=billingConfig();
    if (!billingReady()) fail(503,'Os pagamentos estão em preparação. Você já pode resgatar um token de acesso.','billing_not_configured');
    $headers=['Authorization: Bearer '.$c['access_token'],'Content-Type: application/json','Accept: application/json'];
    if ($key) $headers[]='X-Idempotency-Key: '.$key;
    $context=stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$headers),'content'=>$payload===null?'':json($payload),'timeout'=>15,'ignore_errors'=>true,'follow_location'=>0],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $http_response_header=[];
    $result=@file_get_contents('https://api.mercadopago.com'.$path,false,$context,0,2000000);
    $status=0; foreach ($http_response_header as $header) if (preg_match('#^HTTP/\S+ (\d+)#',$header,$match)) $status=(int)$match[1];
    if ($result===false || $status>=500 || !$status || $status===429) fail(503,'O Mercado Pago não confirmou a operação. Use Atualizar status antes de tentar novamente.','provider_unavailable');
    if ($status<200 || $status>=300) {
        error_log('VC billing: Mercado Pago HTTP '.$status); // Nunca registra credenciais, corpo, CPF ou cartão.
        fail(502,'O Mercado Pago não aceitou a solicitação. Confira a configuração ou os dados de pagamento.','provider_rejected');
    }
    try { $data=json_decode($result,true,32,JSON_THROW_ON_ERROR); } catch (\JsonException) { fail(502,'Resposta inválida do Mercado Pago.','provider_invalid'); }
    if (!is_array($data)) fail(502,'Resposta inválida do Mercado Pago.','provider_invalid');
    return $data;
}
function mpResourceId(mixed $id): string {
    if ((!is_string($id) && !is_int($id)) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',(string)$id)) fail(400,'Identificador inválido.');
    return (string)$id;
}
function mpCheckoutUrl(mixed $url): ?string {
    if (!is_string($url) || parse_url($url,PHP_URL_SCHEME)!=='https' || !in_array(strtolower((string)parse_url($url,PHP_URL_HOST)),['www.mercadopago.com.br','mercadopago.com.br'],true) || parse_url($url,PHP_URL_USER)) return null;
    return $url;
}
function billingPayload(array $o): array {
    $url=rtrim(billingConfig()['public_url'],'/');
    $common=['external_reference'=>$o['id'],'reason'=>'Vortexis Clinic · plano '.($o['plan']==='monthly'?'mensal':'anual')];
    if ($o['method']==='card') return $common+['payer_email'=>$o['payer_email'],'auto_recurring'=>['frequency'=>(int)$o['months'],'frequency_type'=>'months','transaction_amount'=>$o['amount_cents']/100,'currency_id'=>'BRL'],'back_url'=>$url.'/sistema/#assinatura','status'=>'pending'];
    return ['external_reference'=>$o['id'],'description'=>$common['reason'],'transaction_amount'=>$o['amount_cents']/100,'payment_method_id'=>'pix','payer'=>['email'=>$o['payer_email']],
        'date_of_expiration'=>(new \DateTimeImmutable($o['created_at'],new \DateTimeZone('UTC')))->modify('+24 hours')->format('Y-m-d\TH:i:s.000P'),
        'notification_url'=>$url.'/api/mercadopago-webhook.php','metadata'=>['billing_order'=>$o['id']]];
}
function billingCheckout(array $c,array $d,?callable $request=null): array {
    if (!billingReady()) fail(503,'Os pagamentos estão em preparação. Você já pode resgatar um token de acesso.','billing_not_configured');
    authLimit('billing-checkout',(string)$c['tenant_id'],10);
    $plan=billingPlan(choice($d['plan']??'',['monthly','annual'])); $method=choice($d['method']??'',['pix','card']);
    $email=strtolower(text($d,'payer_email',3,254)); if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe o e-mail do pagador.');
    if (($d['consent']??false)!==true) fail(422,'Confirme o valor e a forma de renovação antes de continuar.');
    $order=tx($c['tenant_id'],function() use($c,$plan,$method,$email) {
        $existing=row("SELECT * FROM billing_orders WHERE tenant_id=? AND (status IN ('creating','unknown') OR (method='card' AND status IN ('pending','authorized','paused')) OR (method='pix' AND status IN ('pending','in_process') AND (expires_at IS NULL OR expires_at>UTC_TIMESTAMP()))) ORDER BY created_at DESC LIMIT 1 FOR UPDATE",[$c['tenant_id']]);
        if ($existing) {
            if ((int)$existing['amount_cents']!==$plan['amount_cents'] || $existing['payer_email']!==$email) fail(409,'Os dados diferem da cobrança em andamento. Use os dados originais ou cancele a renovação antes de alterar.');
            if ($existing['plan']!==$plan['id'] || $existing['method']!==$method || $existing['status']==='authorized' || $existing['status']==='paused') fail(409,'Já existe uma cobrança ou assinatura em andamento. Atualize o status ou cancele a renovação antes de escolher outro plano.','billing_in_progress');
            return $existing;
        }
        if ($method==='card' && scalar("SELECT COUNT(*) FROM billing_payments WHERE tenant_id=? AND status='approved' AND period_end>UTC_TIMESTAMP()",[$c['tenant_id']])) fail(409,'Seu período pago ainda está ativo. A nova assinatura no cartão poderá começar ao final desse período.');
        $id=bin2hex(random_bytes(16));
        query('INSERT INTO billing_orders(id,tenant_id,plan,method,amount_cents,months,payer_email) VALUES (?,?,?,?,?,?,?)',[$id,$c['tenant_id'],$plan['id'],$method,$plan['amount_cents'],$plan['months'],$email]);
        audit('billing.checkout_requested','tenant',$c['tenant_id'],['plan'=>$plan['id'],'method'=>$method,'amount_cents'=>$plan['amount_cents']],$c);
        return row('SELECT * FROM billing_orders WHERE id=?',[$id])+['new'=>true];
    });
    // Uma criação inconclusiva é conciliada, nunca recriada cegamente.
    if (empty($order['new'])) {
        if (in_array($order['status'],['creating','unknown'],true)) fail(409,'Uma solicitação já foi enviada. Use Atualizar status para confirmar seu resultado.','billing_in_progress');
        return ['order_id'=>$order['id'],'checkout_url'=>$order['checkout_url']];
    }
    try {
        $remote=($request??__NAMESPACE__.'\\mpRequest')('POST',$method==='card'?'/preapproval':'/v1/payments',billingPayload($order),$order['id']);
        if ($method==='card') billingApplySubscription($remote); else billingApplyPayment($remote);
    } catch (\Throwable $e) {
        $status=$e instanceof ApiError && $e->slug==='provider_rejected'?'rejected':'unknown';
        query("UPDATE billing_orders SET status=?,updated_at=? WHERE id=? AND status='creating'",[$status,now(),$order['id']]); throw $e;
    }
    $fresh=row('SELECT * FROM billing_orders WHERE id=?',[$order['id']]);
    return ['order_id'=>$fresh['id'],'checkout_url'=>$fresh['checkout_url']];
}
function billingApplySubscription(array $remote): void {
    $o=row("SELECT * FROM billing_orders WHERE id=? AND method='card'",[(string)($remote['external_reference']??'')]);
    if (!$o) return;
    $id=mpResourceId($remote['id']??'');$a=$remote['auto_recurring']??[];
    if ((string)($remote['collector_id']??'')!==(string)billingConfig()['collector_id'] || ($o['provider_id'] && $o['provider_id']!==$id) ||
        ($a['currency_id']??'')!=='BRL' || (int)round((float)($a['transaction_amount']??0)*100)!==(int)$o['amount_cents'] || (int)($a['frequency']??0)!==(int)$o['months'] || ($a['frequency_type']??'')!=='months') fail(409,'Assinatura incompatível com a cobrança.','provider_mismatch');
    $status=choice($remote['status']??'',['pending','authorized','paused','cancelled']);$date=billingDate($remote['last_modified']??$remote['date_created']??null);
    tx((int)$o['tenant_id'],function() use($o,$id,$status,$date,$remote) {
        $current=row('SELECT * FROM billing_orders WHERE id=? FOR UPDATE',[$o['id']]);
        if ($current['provider_updated_at'] && $current['provider_updated_at']>$date) return;
        if ($current['status']==='cancelled' && $status!=='cancelled') return;
        query('UPDATE billing_orders SET provider_id=?,status=?,checkout_url=?,provider_updated_at=?,updated_at=? WHERE id=?',[$id,$status,mpCheckoutUrl($remote['init_point']??null),$date,now(),$o['id']]);
        if ($current['status']!==$status) audit('billing.subscription_updated','tenant',(int)$o['tenant_id'],['status'=>$status],['tenant_id'=>(int)$o['tenant_id'],'id'=>null]);
    });
}
function billingApplyPayment(array $p,?array $invoice=null): void {
    $id=mpResourceId($p['id']??''); $ref=(string)($p['external_reference']??'');
    $o=$invoice?row("SELECT * FROM billing_orders WHERE provider_id=? AND method='card'",[(string)($invoice['preapproval_id']??'')]):row('SELECT * FROM billing_orders WHERE id=?',[$ref]);
    if (!$o) return;
    if ($o['method']==='card' && !$invoice) {
        $found=mpRequest('GET','/authorized_payments/search?payment_id='.rawurlencode($id));
        foreach ($found['results']??[] as $item) if ((string)($item['payment']['id']??'')===$id && (string)($item['preapproval_id']??'')===$o['provider_id']) { billingApplyPayment($p,$item); return; }
        fail(503,'A fatura recorrente ainda não está disponível.','provider_unavailable');
    }
    if (($ref!=='' && $ref!==$o['id']) || ($p['currency_id']??'')!=='BRL' || (string)($p['collector_id']??'')!==(string)billingConfig()['collector_id'] ||
        !isset($p['live_mode']) || (bool)$p['live_mode']!==(bool)billingConfig()['live_mode'] || (int)round((float)($p['transaction_amount']??0)*100)!==(int)$o['amount_cents'] ||
        ($o['method']==='pix' && (($p['payment_method_id']??'')!=='pix' || ($o['provider_id'] && $o['provider_id']!==$id))) ||
        ($invoice && ((string)($invoice['payment']['id']??'')!==$id || (string)($invoice['preapproval_id']??'')!==$o['provider_id']))) fail(409,'Pagamento incompatível com a cobrança.','provider_mismatch');
    $status=choice($p['status']??'',['pending','approved','authorized','in_process','in_mediation','rejected','cancelled','refunded','charged_back']);
    // Qualquer reembolso suspende o direito vinculado a este pagamento, sem apagar o histórico.
    if ((float)($p['transaction_amount_refunded']??0)>0) $status='refunded';
    $modified=billingDate($p['date_last_updated']??$p['date_created']??null);
    tx((int)$o['tenant_id'],function() use($o,$p,$id,$invoice,$status,$modified) {
        $previous=row('SELECT * FROM billing_payments WHERE provider_id=? FOR UPDATE',[$id]);
        if ($previous && ($previous['order_id']!==$o['id'] || $previous['provider_updated_at']>$modified)) return;
        if ($previous && in_array($previous['status'],['refunded','charged_back'],true) && !in_array($status,['refunded','charged_back'],true)) return;
        $start=$previous['period_start']??null; $end=$previous['period_end']??null;
        if ($status==='approved' && !$start) {
            $start=billingDate($invoice?($invoice['debit_date']??null):($p['date_approved']??null));
            if ($o['method']==='pix') {
                $paid=scalar("SELECT MAX(period_end) FROM billing_payments WHERE tenant_id=? AND status='approved'",[$o['tenant_id']]);
                if ($paid && $paid>$start) $start=$paid;
            }
            $end=billingAddMonths($start,(int)$o['months']);
        }
        query('INSERT INTO billing_payments(provider_id,order_id,tenant_id,amount_cents,status,provider_updated_at,period_start,period_end) VALUES (?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),provider_updated_at=VALUES(provider_updated_at),period_start=VALUES(period_start),period_end=VALUES(period_end)',[$id,$o['id'],$o['tenant_id'],$o['amount_cents'],$status,$modified,$start,$end]);
        if ($o['method']==='pix') {
            $data=$p['point_of_interaction']['transaction_data']??[];
            $image=(string)($data['qr_code_base64']??''); if (strlen($image)>500000 || !preg_match('/^[A-Za-z0-9+\/=]*$/D',$image)) $image='';
            query('UPDATE billing_orders SET provider_id=?,status=?,pix_code=?,pix_image=?,expires_at=?,provider_updated_at=?,updated_at=? WHERE id=?',[$id,$status,(string)($data['qr_code']??''),$image,isset($p['date_of_expiration'])?billingDate($p['date_of_expiration']):null,$modified,now(),$o['id']]);
        }
        if (!$previous || $previous['status']!==$status) audit('billing.payment_updated','tenant',(int)$o['tenant_id'],['payment_id'=>$id,'status'=>$status,'amount_cents'=>(int)$o['amount_cents']],['tenant_id'=>(int)$o['tenant_id'],'id'=>null]);
    });
}
function billingSyncOrder(array $o): void {
    if (!$o['provider_id']) {
        $path=$o['method']==='card'?'/preapproval/search?external_reference=':'/v1/payments/search?external_reference=';
        $found=mpRequest('GET',$path.rawurlencode($o['id']));
        $matches=array_values(array_filter($found['results']??[],fn($item)=>(string)($item['external_reference']??'')===$o['id']));
        if (count($matches)>1) fail(409,'Foram encontradas cobranças duplicadas no provedor. Solicite revisão administrativa.','provider_conflict');
        if (!$matches) return; // Não repete criação que pode ter sido aceita pelo provedor.
        if ($o['method']==='card') billingApplySubscription($matches[0]); else billingApplyPayment($matches[0]);
        $o=row('SELECT * FROM billing_orders WHERE id=?',[$o['id']]);
    }
    if ($o['method']==='pix') { billingApplyPayment(mpRequest('GET','/v1/payments/'.rawurlencode($o['provider_id']))); return; }
    billingApplySubscription(mpRequest('GET','/preapproval/'.rawurlencode($o['provider_id'])));
    $invoices=mpRequest('GET','/authorized_payments/search?preapproval_id='.rawurlencode($o['provider_id']).'&limit=100');
    foreach ($invoices['results']??[] as $invoice) if (!empty($invoice['payment']['id'])) billingApplyPayment(mpRequest('GET','/v1/payments/'.rawurlencode(mpResourceId($invoice['payment']['id']))),$invoice);
}
function mpVerifySignature(string $id,string $signature,string $requestId,string $secret,?int $clock=null): bool {
    if (!$secret || !$id || !$requestId || strlen($requestId)>200) return false;
    $parts=[];foreach (explode(',',$signature) as $part) { $pair=explode('=',trim($part),2); if (count($pair)===2) $parts[$pair[0]]=$pair[1]; }
    $ts=$parts['ts']??''; $v1=$parts['v1']??'';
    if (!ctype_digit($ts) || !preg_match('/^[a-f0-9]{64}$/D',$v1)) return false;
    $seconds=strlen($ts)>10?(int)floor((float)$ts/1000):(int)$ts;
    if (abs(($clock??time())-$seconds)>600) return false;
    return hash_equals(hash_hmac('sha256','id:'.strtolower($id).';request-id:'.$requestId.';ts:'.$ts.';',$secret),$v1);
}
function billingWebhook(string $id,string $type): void {
    mpResourceId($id);
    if ($type==='payment') { billingApplyPayment(mpRequest('GET','/v1/payments/'.rawurlencode($id))); return; }
    if ($type==='subscription_preapproval') { billingApplySubscription(mpRequest('GET','/preapproval/'.rawurlencode($id))); return; }
    if ($type==='subscription_authorized_payment') {
        $invoice=mpRequest('GET','/authorized_payments/'.rawurlencode($id));
        if (!empty($invoice['payment']['id'])) billingApplyPayment(mpRequest('GET','/v1/payments/'.rawurlencode(mpResourceId($invoice['payment']['id']))),$invoice);
    }
}
