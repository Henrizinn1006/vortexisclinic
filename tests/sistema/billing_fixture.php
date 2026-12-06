<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$root=$argv[1]??'';
define('VC_CONFIG_PATH',$root.'/config/clinic.php');
require $root.'/server/app/Core.php';
require $root.'/server/app/MercadoPago.php';
$c=VC\config();
if($c['environment']!=='development'||!preg_match('/^vortexis_v2_test_[a-f0-9]+$/D',$c['db']['name']))throw new RuntimeException('Somente banco de teste isolado.');
$action=$argv[2]??'';$input=json_decode(base64_decode($argv[3]??'e30='),true,32,JSON_THROW_ON_ERROR);
if($action==='order') {
    $tenant=(int)VC\scalar('SELECT id FROM tenants WHERE owner_user_id=(SELECT id FROM users WHERE email=?)',[$input['email']]);
    VC\query('INSERT INTO billing_orders(id,tenant_id,plan,method,amount_cents,months,payer_email,provider_id,status) VALUES (?,?,?,?,?,?,?,?,?)',[$input['id'],$tenant,$input['plan']??'monthly',$input['method']??'pix',$input['amount_cents']??4500,$input['months']??1,$input['email'],$input['provider_id']??null,$input['status']??'creating']);
    echo VC\json(['tenant'=>$tenant]);
}
if($action==='payment') {
    try { VC\billingApplyPayment($input['payment'],$input['invoice']??null);echo '{"ok":true}'; }
    catch(VC\ApiError $e){echo VC\json(['ok'=>false,'code'=>$e->slug]);}
}
if($action==='subscription') {
    try { VC\billingApplySubscription($input);echo '{"ok":true}'; }
    catch(VC\ApiError $e){echo VC\json(['ok'=>false,'code'=>$e->slug]);}
}
if($action==='expire-token')VC\query("UPDATE billing_redemptions SET starts_at='2000-01-01',ends_at='2000-02-01' WHERE token_id=?",[$input['id']]);
if($action==='inspect')echo VC\json(['tokens'=>VC\rows('SELECT token_hash,prefix FROM billing_tokens'),'payments'=>VC\rows('SELECT * FROM billing_payments'),'redemptions'=>VC\rows('SELECT * FROM billing_redemptions')]);
if($action==='checkout') {
    $u=VC\row('SELECT u.id,t.id tenant_id FROM users u JOIN tenants t ON t.owner_user_id=u.id WHERE u.email=?',[$input['email']]);
    $u['id']=(int)$u['id'];$u['tenant_id']=(int)$u['tenant_id'];$calls=[];
    try {
        $result=VC\billingCheckout($u,$input['body'],function($method,$path,$payload,$key)use(&$calls,$input){
            $calls[]=compact('method','path','payload','key');
            if(!empty($input['timeout']))VC\fail(503,'Falha sintética.','provider_unavailable');
            $stamp=gmdate('Y-m-d\TH:i:s').'.123000+00:00';
            if($path==='/preapproval')return ['id'=>'sub-'.$key,'collector_id'=>42,'status'=>'pending','last_modified'=>$stamp,'external_reference'=>$key,'auto_recurring'=>$payload['auto_recurring'],'init_point'=>'https://www.mercadopago.com.br/subscriptions/checkout?preapproval_id=sub-'.$key];
            return ['id'=>'pix-'.$key,'collector_id'=>42,'live_mode'=>false,'currency_id'=>'BRL','transaction_amount'=>$payload['transaction_amount'],'payment_method_id'=>'pix','status'=>'pending','external_reference'=>$key,'date_created'=>$stamp,'date_last_updated'=>$stamp,'date_of_expiration'=>$payload['date_of_expiration'],'point_of_interaction'=>['transaction_data'=>['qr_code'=>'PIX-SINTETICO','qr_code_base64'=>'']]];
        });
        echo VC\json(['ok'=>true,'result'=>$result,'calls'=>$calls]);
    }catch(VC\ApiError $e){echo VC\json(['ok'=>false,'code'=>$e->slug,'calls'=>$calls]);}
}
if($action==='pure') {
    $ts=(string)time();$key='synthetic-secret';$id='ABC123';$request='test-request';
    $signature='ts='.$ts.',v1='.hash_hmac('sha256','id:abc123;request-id:'.$request.';ts:'.$ts.';',$key);
    echo VC\json(['jan31'=>VC\billingAddMonths('2026-01-31 12:00:00',1),'leap'=>VC\billingAddMonths('2024-02-29 12:00:00',12),
        'valid'=>VC\mpVerifySignature($id,$signature,$request,$key),'tampered'=>VC\mpVerifySignature('OTHER',$signature,$request,$key),
        'expired'=>VC\mpVerifySignature($id,$signature,$request,$key,time()+601),'evil_url'=>VC\mpCheckoutUrl('https://www.mercadopago.com.br.evil.test/x'),
        'payload'=>VC\billingPayload(['id'=>str_repeat('a',32),'method'=>'card','plan'=>'annual','amount_cents'=>40000,'months'=>12,'payer_email'=>'payer@example.test'])]);
}
