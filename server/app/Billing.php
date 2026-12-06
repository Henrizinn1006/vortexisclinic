<?php
declare(strict_types=1);
namespace VC;
require_once __DIR__.'/Auth.php';

function billingConfig(): array {
    static $value;
    if ($value !== null) return $value;
    $file=dirname(__DIR__,2).'/config/billing.php';
    $defaults=['enforce_access'=>false,'payments_enabled'=>false,'monthly_cents'=>4500,'annual_cents'=>40000,'access_token'=>'','webhook_secret'=>'','collector_id'=>'','live_mode'=>false,'public_url'=>''];
    return $value=array_replace($defaults,is_file($file)?require $file:[],array_intersect_key(platformControls(),array_flip(['monthly_cents','annual_cents','enforce_access'])));
}
function billingReady(): bool {
    $c=billingConfig();
    return $c['payments_enabled'] && $c['access_token']!=='' && $c['webhook_secret']!=='' && ctype_digit((string)$c['collector_id']) &&
        filter_var($c['public_url'],FILTER_VALIDATE_URL) && parse_url($c['public_url'],PHP_URL_SCHEME)==='https' &&
        (!($c['live_mode']) || config()['environment']==='production');
}
function billingPlan(string $id): array {
    choice($id,['monthly','annual']); $amount=integer(billingConfig()[$id.'_cents'],1,100000000);
    return ['id'=>$id,'label'=>$id==='monthly'?'Mensal':'Anual','amount_cents'=>$amount,'months'=>$id==='monthly'?1:12];
}
function billingAddMonths(string $date,int $months): string {
    $d=new \DateTimeImmutable($date,new \DateTimeZone('UTC'));
    $month=$d->modify('first day of this month')->modify('+'.$months.' months');
    return $month->setDate((int)$month->format('Y'),(int)$month->format('m'),min((int)$d->format('d'),(int)$month->format('t')))->format('Y-m-d H:i:s');
}
function billingDate(mixed $value): string {
    if (!is_string($value) || !$value || !preg_match('/^\d{4}-\d{2}-\d{2}T/', $value)) fail(502,'Data de pagamento inválida.','provider_invalid');
    try { return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
    catch (\Exception) { fail(502,'Data de pagamento inválida.','provider_invalid'); }
}
function billingOwner(): array {
    $c=context();
    if (!$c['tenant_id'] || (int)$c['tenant']['owner_user_id']!==$c['id']) fail(403,'Somente o responsável pela conta pode gerenciar a assinatura.','forbidden');
    return $c;
}
function billingAccess(int $tenant): array {
    if (scalar("SELECT t.id FROM tenants t JOIN users u ON u.id=t.owner_user_id WHERE t.id=? AND u.platform_role='platform_admin' AND u.active=1",[$tenant])) return ['active'=>true,'source'=>'administrator','until'=>null,'duration'=>'lifetime','enforced'=>(bool)billingConfig()['enforce_access']];
    $grant=row('SELECT r.ends_at,t.duration FROM billing_redemptions r JOIN billing_tokens t ON t.id=r.token_id WHERE r.tenant_id=? AND t.revoked_at IS NULL AND r.starts_at<=? AND (r.ends_at IS NULL OR r.ends_at>?) ORDER BY r.ends_at IS NULL DESC,r.ends_at DESC LIMIT 1',[$tenant,now(),now()]);
    $paid=row("SELECT period_end FROM billing_payments WHERE tenant_id=? AND status='approved' AND period_start<=? AND period_end>? ORDER BY period_end DESC LIMIT 1",[$tenant,now(),now()]);
    if ($grant && (!$paid || $grant['ends_at']===null || $grant['ends_at']>=$paid['period_end'])) return ['active'=>true,'source'=>'token','until'=>$grant['ends_at'],'duration'=>$grant['duration'],'enforced'=>(bool)billingConfig()['enforce_access']];
    if ($paid) return ['active'=>true,'source'=>'payment','until'=>$paid['period_end'],'enforced'=>(bool)billingConfig()['enforce_access']];
    require_once __DIR__.'/Entitlements.php'; $plan=planEntitlement($tenant,'therapy');
    if ($plan && $plan['active']) return ['active'=>true,'source'=>'plan','until'=>$plan['until'],'enforced'=>(bool)billingConfig()['enforce_access']];
    return ['active'=>false,'source'=>'none','until'=>null,'enforced'=>(bool)billingConfig()['enforce_access']];
}
function billingGuard(): void {
    if (!billingConfig()['enforce_access']) return;
    $c=context(); if ($c['role']==='platform_admin') return;
    if (!billingAccess($c['tenant_id'])['active']) fail(402,'Escolha um plano ou resgate um token de acesso para continuar.','subscription_required');
}
function billingStatus(): array {
    $c=context(); if (!$c['tenant_id']) fail(403,'Esta assinatura pertence a uma conta clínica.');
    $owner=(int)$c['tenant']['owner_user_id']===$c['id'];
    return ['access'=>billingAccess($c['tenant_id']),'is_owner'=>$owner,'checkout_available'=>billingReady(),
        'plans'=>[billingPlan('monthly'),billingPlan('annual')],
        'orders'=>$owner?rows('SELECT id,plan,method,amount_cents,status,checkout_url,pix_code,pix_image,expires_at,created_at FROM billing_orders WHERE tenant_id=? ORDER BY created_at DESC LIMIT 20',[$c['tenant_id']]):[],
        'payments'=>$owner?rows('SELECT p.provider_id,p.status,p.amount_cents,p.period_start,p.period_end,p.created_at,o.plan,o.method FROM billing_payments p JOIN billing_orders o ON o.id=p.order_id WHERE p.tenant_id=? ORDER BY p.created_at DESC LIMIT 30',[$c['tenant_id']]):[]];
}
function billingRedeem(array $c,string $token): array {
    authLimit('billing-token-user',(string)$c['id'],8); authLimit('billing-token-ip',$_SERVER['REMOTE_ADDR']??'',20);
    $hash=hash('sha256',strtoupper(trim($token)));
    return tx($c['tenant_id'],function() use($c,$hash) {
        $t=row('SELECT * FROM billing_tokens WHERE token_hash=? FOR UPDATE',[$hash]);
        if (!$t || ($t['product']??'therapy')!=='therapy' || $t['revoked_at'] || ($t['redeem_until'] && $t['redeem_until']<=now())) fail(422,'Token inválido, expirado ou revogado.','invalid_token');
        if (scalar('SELECT id FROM billing_redemptions WHERE token_id=? AND tenant_id=?',[$t['id'],$c['tenant_id']])) return ['redeemed'=>true,'already_redeemed'=>true];
        if ($t['uses']>=$t['max_uses']) fail(422,'Token inválido, expirado ou revogado.','invalid_token');
        $end=$t['duration']==='lifetime'?null:billingAddMonths(now(),$t['duration']==='monthly'?1:12);
        insert('billing_redemptions',['token_id'=>$t['id'],'tenant_id'=>$c['tenant_id'],'user_id'=>$c['id'],'starts_at'=>now(),'ends_at'=>$end]);
        query('UPDATE billing_tokens SET uses=uses+1 WHERE id=?',[$t['id']]);
        audit('billing.token_redeemed','billing_token',(int)$t['id'],['duration'=>$t['duration']],$c);
        return ['redeemed'=>true,'until'=>$end];
    });
}
function billingTokenCreate(array $c,array $d): array {
    $duration=choice($d['duration']??'',['monthly','annual','lifetime']);$label=text($d,'label',2,100);$uses=integer($d['max_uses']??1,1,10000);$product=choice($d['product']??'therapy',productSlugs());
    $expiry=dateValue($d['redeem_until']??null,true); if ($expiry && $expiry<gmdate('Y-m-d')) fail(422,'Escolha uma validade futura.');
    $token=(suiteProduct($product)['token']??'VC-').strtoupper(bin2hex(random_bytes(24)));
    return tx(null,function() use($c,$duration,$label,$uses,$expiry,$token,$product) {
        $id=insert('billing_tokens',['token_hash'=>hash('sha256',$token),'prefix'=>substr($token,0,11),'label'=>$label,'duration'=>$duration,'max_uses'=>$uses,'redeem_until'=>$expiry?$expiry.' 23:59:59':null,'created_by'=>$c['id'],'product'=>$product]);
        audit('billing.token_created','billing_token',$id,['duration'=>$duration,'max_uses'=>$uses,'product'=>$product],$c);
        return ['id'=>$id,'token'=>$token];
    });
}
function billingRoute(string $route,string $method): mixed {
    if ($route==='billing/status' && $method==='GET') return billingStatus();
    if (str_starts_with($route,'billing/admin')) {
        $c=permit('platform');
        if ($route==='billing/admin' && $method==='GET') return ['payments_ready'=>billingReady(),'enforced'=>(bool)billingConfig()['enforce_access'],
            'tokens'=>rows('SELECT id,prefix,label,duration,max_uses,uses,redeem_until,revoked_at,created_at,product FROM billing_tokens ORDER BY id DESC LIMIT 200'),
            'accounts'=>rows("SELECT t.id,t.name,t.product,(SELECT MAX(period_end) FROM billing_payments p WHERE p.tenant_id=t.id AND p.status='approved') paid_until,(SELECT COUNT(*) FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id WHERE r.tenant_id=t.id AND k.revoked_at IS NULL AND (r.ends_at IS NULL OR r.ends_at>UTC_TIMESTAMP())) tokens_active FROM tenants t ORDER BY t.id DESC LIMIT 200")];
        if ($route==='billing/admin/tokens' && $method==='POST') return billingTokenCreate($c,body());
        if (preg_match('#^billing/admin/tokens/(\d+)/revoke$#',$route,$m) && $method==='POST') return tx(null,function() use($c,$m) {
            if (!row('SELECT id FROM billing_tokens WHERE id=? FOR UPDATE',[$m[1]])) fail(404,'Token não encontrado.');
            query('UPDATE billing_tokens SET revoked_at=COALESCE(revoked_at,?) WHERE id=?',[now(),$m[1]]);
            audit('billing.token_revoked','billing_token',(int)$m[1],[],$c); return ['revoked'=>true];
        });
        fail(404,'Operação não encontrada.');
    }
    $c=billingOwner();
    if ($route==='billing/redeem' && $method==='POST') return billingRedeem($c,text(body(),'token',1,120));
    require_once __DIR__.'/MercadoPago.php';
    if ($route==='billing/checkout' && $method==='POST') return billingCheckout($c,body());
    if ($route==='billing/sync' && $method==='POST') {
        authLimit('billing-sync',(string)$c['tenant_id'],30);
        foreach (rows("SELECT * FROM billing_orders WHERE tenant_id=? AND status NOT IN ('cancelled','rejected','refunded','charged_back') ORDER BY created_at DESC LIMIT 5",[$c['tenant_id']]) as $order) billingSyncOrder($order);
        return billingStatus();
    }
    if (preg_match('#^billing/orders/([a-f0-9]{32})/cancel$#',$route,$m) && $method==='POST') {
        $order=row('SELECT * FROM billing_orders WHERE id=? AND tenant_id=?',[$m[1],$c['tenant_id']]);
        if (!$order || $order['method']!=='card') fail(404,'Assinatura não encontrada.');
        if (!$order['provider_id']) fail(409,'A criação está sendo conciliada. Atualize o status antes de cancelar.');
        $remote=mpRequest('PUT','/preapproval/'.rawurlencode($order['provider_id']),['status'=>'cancelled']);
        billingApplySubscription($remote);
        return ['cancelled'=>true];
    }
    fail(404,'Operação não encontrada.');
}
