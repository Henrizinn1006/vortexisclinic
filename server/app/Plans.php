<?php
declare(strict_types=1);
// Planos personalizados ("Monte seu plano"): catálogo com preços versionados, motor de descontos, orçamentos com
// validade, assinatura combinada com faturas, direitos de acesso por produto e painel comercial.
// Todo valor é calculado no servidor em centavos inteiros (arredondamento comercial, meio para cima).
namespace VC;
require_once __DIR__.'/Auth.php';
require_once __DIR__.'/Billing.php';
require_once __DIR__.'/Entitlements.php';

const PLAN_TERMS_VERSION='2026-12';
/** Ordem e textos comerciais dos dez produtos. Preço NÃO fica aqui: vem de plan_prices (painel). */
const PLAN_PRODUCTS=[
    'therapy'=>['name'=>'Vortexis Therapy','audience'=>'Psicólogos e terapeutas','features'=>['Agenda e prontuário','Documentos e financeiro','Portal do paciente'],'launch'=>'sistema/','landing'=>'sistema-para-terapeutas/'],
    'aesthetics'=>['name'=>'Vortexis Aesthetics','audience'=>'Clínicas de estética','features'=>['Procedimentos e fotos','Pacotes e estoque','Agenda e financeiro'],'launch'=>'aesthetics/','landing'=>'vortexis-aesthetics/'],
    'physio'=>['name'=>'Vortexis Physio','audience'=>'Fisioterapeutas','features'=>['Avaliações e evolução','Exercícios e sessões','Agenda e pacotes'],'launch'=>'physio/','landing'=>'vortexis-physio/'],
    'nutrition'=>['name'=>'Vortexis Nutrition','audience'=>'Nutricionistas','features'=>['Antropometria','Planos alimentares','Portal do paciente'],'launch'=>'nutrition/','landing'=>'vortexis-nutrition/'],
    'dental'=>['name'=>'Vortexis Dental','audience'=>'Dentistas e clínicas odontológicas','features'=>['Odontograma','Planos de tratamento','Agenda e financeiro'],'launch'=>'dental/','landing'=>'vortexis-dental/'],
    'speech'=>['name'=>'Vortexis Speech','audience'=>'Fonoaudiólogos','features'=>['Avaliações e metas','Sessões e evolução','Agenda e documentos'],'launch'=>'speech/','landing'=>'vortexis-speech/'],
    'occupational'=>['name'=>'Vortexis Occupational','audience'=>'Terapeutas ocupacionais','features'=>['Avaliação funcional','Planos e sessões','Agenda e financeiro'],'launch'=>'occupational/','landing'=>'vortexis-occupational/'],
    'management'=>['name'=>'Vortexis Management','audience'=>'Gestão de clínicas multiespecialidade','features'=>['Agenda unificada','Financeiro e repasses','Sem prontuário'],'launch'=>'management/','landing'=>'vortexis-management/'],
    'medical'=>['name'=>'Vortexis Medical','audience'=>'Consultórios e clínicas médicas','features'=>['Prontuário e exames','Documentos verificáveis','Portal do paciente'],'launch'=>'medical/','landing'=>'vortexis-medical/'],
    'vet'=>['name'=>'Vortexis Vet','audience'=>'Clínicas veterinárias','features'=>['Tutores, animais e vacinas','Estoque e orçamentos','Internação e portal do tutor'],'launch'=>'vet/','landing'=>'vortexis-vet/'],
];
const PLAN_OPEN_STATUSES=['pending','active','past_due','cancel_scheduled'];

// ---------- Utilitários ----------
function planRoundDiv(int $a,int $b): int { return intdiv(2*$a+$b,2*$b); } // a>=0, b>0: meio para cima
function planAddMonths(string $date,int $months): string { return billingAddMonths($date,$months); }
function planUser(): array {
    if (empty($_SESSION['token'])) fail(401,'Entre na sua conta para continuar.','unauthenticated');
    $u=row('SELECT u.id,u.name,u.email,u.active,u.must_change_password,u.platform_role,s.id session_id,s.last_seen_at,s.expires_at FROM user_sessions s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.revoked_at IS NULL',[hash('sha256',$_SESSION['token'])]);
    if (!$u || !$u['active'] || strtotime($u['expires_at'].' UTC')<=time() || strtotime($u['last_seen_at'].' UTC')<time()-(int)config()['idle_minutes']*60) { unset($_SESSION['token']); fail(401,'Sua sessão expirou. Entre novamente.','unauthenticated'); }
    if ($u['must_change_password']) fail(428,'Defina sua senha pessoal antes de continuar.','password_change_required');
    query('UPDATE user_sessions SET last_seen_at=? WHERE id=?',[now(),$u['session_id']]);
    $u['id']=(int)$u['id']; return $u;
}
function planActor(array $u): array { return ['id'=>$u['id'],'tenant_id'=>null]; }

// ---------- Catálogo e política ----------
function planPolicy(?int $id=null): array {
    $p=$id?row('SELECT * FROM plan_policies WHERE id=?',[$id]):row('SELECT * FROM plan_policies WHERE valid_from<=? ORDER BY valid_from DESC,id DESC LIMIT 1',[now()]);
    if (!$p) fail(503,'A política comercial ainda não foi definida.','plans_not_configured');
    $p['id']=(int)$p['id']; $p['annual_bp']=(int)$p['annual_bp'];
    $p['tiers']=array_map(fn($t)=>['min_qty'=>(int)$t['min_qty'],'max_qty'=>(int)$t['max_qty'],'discount_bp'=>(int)$t['discount_bp']],rows('SELECT min_qty,max_qty,discount_bp FROM plan_policy_tiers WHERE policy_id=? ORDER BY min_qty',[$p['id']]));
    return $p;
}
function planTierBp(array $policy,int $qty): int { foreach ($policy['tiers'] as $t) if ($qty>=$t['min_qty'] && $qty<=$t['max_qty']) return $t['discount_bp']; return 0; }
/** Preço vigente de cada produto (último com valid_from <= agora). */
function planPrices(): array {
    $out=[];
    foreach (rows('SELECT p.* FROM plan_prices p JOIN (SELECT product,MAX(valid_from) vf FROM plan_prices WHERE valid_from<=? GROUP BY product) x ON x.product=p.product AND x.vf=p.valid_from ORDER BY p.id',[now()]) as $r)
        $out[$r['product']]=['id'=>(int)$r['id'],'monthly_cents'=>(int)$r['monthly_cents'],'visible'=>(bool)$r['visible'],'eligible'=>(bool)$r['eligible'],'valid_from'=>$r['valid_from']];
    return $out;
}
function planSystemStatus(): array { return array_column(rows('SELECT slug,status,visible FROM managed_systems'),null,'slug'); }
function planCatalog(): array {
    $prices=planPrices(); $policy=planPolicy(); $sys=planSystemStatus(); $items=[];
    foreach (PLAN_PRODUCTS as $slug=>$p) {
        $price=$prices[$slug]??null; $status=$sys[$slug==='therapy'?'clinic':$slug]['status']??'active';
        $items[]=['product'=>$slug,'name'=>$p['name'],'audience'=>$p['audience'],'features'=>$p['features'],'landing'=>$p['landing'],
            'monthly_cents'=>$price && $price['visible']?$price['monthly_cents']:null,'eligible'=>$price?$price['eligible']:false,
            'available'=>(bool)($price && $price['visible'] && $status!=='disabled')];
    }
    return ['items'=>$items,'policy'=>['id'=>$policy['id'],'annual_bp'=>$policy['annual_bp'],'tiers'=>$policy['tiers'],'renewal_text'=>$policy['renewal_text']],
        'currency'=>'BRL','checkout_available'=>planProviderAvailable(),'provider'=>planProviderName(),'terms_version'=>PLAN_TERMS_VERSION];
}

// ---------- Motor de preços ----------
/**
 * $lines: [product=>['monthly_cents'=>int,'eligible'=>bool]] já validados. Descontos multiplicativos:
 * Mensal = S × (1 − d). Anual = 12 × S × (1 − d) × (1 − a), com um único arredondamento no total.
 */
function planCalculate(array $lines,string $period,array $policy): array {
    if (!$lines) fail(422,'Escolha ao menos um sistema.','empty_selection');
    $S=0; $qty=0; foreach ($lines as $l) { $S+=$l['monthly_cents']; if ($l['eligible']) $qty++; }
    $d=planTierBp($policy,$qty); $a=$period==='annual'?$policy['annual_bp']:0; $months=$period==='annual'?12:1;
    $list=$S*$months; $afterCombo=planRoundDiv($list*(10000-$d),10000);
    $total=$period==='annual'?planRoundDiv($list*(10000-$d)*(10000-$a),100000000):$afterCombo;
    if ($total<=0) fail(422,'O preço final precisa ser positivo.','invalid_total');
    // Rateio do total entre os itens (maiores restos), para que a soma dos itens reconcilie com a cobrança.
    $alloc=[]; $sum=0; $rema=[];
    foreach ($lines as $slug=>$l) { $li=$l['monthly_cents']*$months; $num=$total*$li; $alloc[$slug]=intdiv($num,$list); $rema[$slug]=$num%$list; $sum+=$alloc[$slug]; }
    $order=array_keys($rema); usort($order,fn($x,$y)=>$rema[$y]<=>$rema[$x]);
    for ($i=0,$left=$total-$sum; $left>0; $i++,$left--) $alloc[$order[$i%count($order)]]++;
    return ['period'=>$period,'months'=>$months,'items_count'=>count($lines),'eligible_count'=>$qty,'subtotal_cents'=>$S,'list_cents'=>$list,
        'combo_bp'=>$d,'annual_bp'=>$a,'combo_discount_cents'=>$list-$afterCombo,'annual_discount_cents'=>$afterCombo-$total,'total_cents'=>$total,
        'savings_cents'=>$list-$total,'monthly_equivalent_cents'=>planRoundDiv($total,$months),'allocation'=>$alloc];
}
/** Valida a seleção (produtos conhecidos, distintos, à venda) e devolve linhas com o preço vigente. */
function planLines(mixed $products): array {
    if (!is_array($products) || !array_is_list($products)) fail(422,'Seleção inválida.','invalid_selection');
    if (count($products)!==count(array_unique(array_map('strval',$products)))) fail(422,'Há sistemas repetidos na seleção.','duplicate_items');
    if (count($products)>10) fail(422,'Seleção inválida.','invalid_selection');
    $prices=planPrices(); $sys=planSystemStatus(); $lines=[];
    foreach ($products as $slug) {
        if (!is_string($slug) || !isset(PLAN_PRODUCTS[$slug])) fail(422,'Sistema inválido na seleção.','invalid_product');
        $pr=$prices[$slug]??null; $status=$sys[$slug==='therapy'?'clinic':$slug]['status']??'active';
        if (!$pr || !$pr['visible'] || $status==='disabled') fail(422,PLAN_PRODUCTS[$slug]['name'].' não está disponível para contratação no momento.','product_unavailable');
        $lines[$slug]=['monthly_cents'=>$pr['monthly_cents'],'eligible'=>$pr['eligible'],'price_id'=>$pr['id']];
    }
    // Mesma ordem do catálogo: o resultado não depende da ordem enviada.
    uksort($lines,fn($x,$y)=>array_search($x,array_keys(PLAN_PRODUCTS),true)<=>array_search($y,array_keys(PLAN_PRODUCTS),true));
    return $lines;
}
function planEstimate(array $d): array {
    $period=choice($d['period']??'',['monthly','annual']); $lines=planLines($d['products']??null); $policy=planPolicy();
    $calc=planCalculate($lines,$period,$policy);
    return $calc+['policy_id'=>$policy['id'],'items'=>array_map(fn($slug)=>['product'=>$slug,'name'=>PLAN_PRODUCTS[$slug]['name'],'monthly_cents'=>$lines[$slug]['monthly_cents'],'amount_cents'=>$calc['allocation'][$slug]],array_keys($lines))];
}
/** Produtos que o titular já tem por cortesia vitalícia ou por outra assinatura ativa (evita cobrança duplicada). */
function planCourtesy(int $user): array {
    $out=[];
    foreach (rows("SELECT t.product,MAX(r.ends_at IS NULL) lifetime,MAX(r.ends_at) until FROM billing_redemptions r JOIN billing_tokens k ON k.id=r.token_id JOIN tenants t ON t.id=r.tenant_id WHERE t.owner_user_id=? AND k.revoked_at IS NULL AND k.product=t.product AND r.starts_at<=? AND (r.ends_at IS NULL OR r.ends_at>?) GROUP BY t.product",[$user,now(),now()]) as $r)
        $out[$r['product']]=['lifetime'=>(bool)$r['lifetime'],'until'=>$r['lifetime']?null:$r['until']];
    return $out;
}
function planQuoteCreate(array $u,array $d,string $purpose='new',?array $sub=null): array {
    authLimit('plan-quote',(string)$u['id'],60);
    $period=choice($d['period']??'',['monthly','annual']); $lines=planLines($d['products']??null); $policy=planPolicy();
    $courtesy=planCourtesy($u['id']);
    foreach ($lines as $slug=>$_) if (!empty($courtesy[$slug]['lifetime'])) fail(422,PLAN_PRODUCTS[$slug]['name'].' já está liberado por cortesia vitalícia na sua conta. Remova-o da seleção.','already_entitled');
    $calc=planCalculate($lines,$period,$policy);
    $id=bin2hex(random_bytes(16)); $expires=gmdate('Y-m-d H:i:s',time()+60*(int)$policy['quote_minutes']);
    tx(null,function() use($u,$id,$period,$policy,$calc,$lines,$expires,$purpose,$sub) {
        query('INSERT INTO plan_quotes(id,owner_user_id,period,policy_id,purpose,subscription_id,items_count,subtotal_cents,combo_bp,annual_bp,combo_discount_cents,annual_discount_cents,total_cents,list_cents,savings_cents,monthly_equivalent_cents,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id,$u['id'],$period,$policy['id'],$purpose,$sub['id']??null,$calc['items_count'],$calc['subtotal_cents'],$calc['combo_bp'],$calc['annual_bp'],$calc['combo_discount_cents'],$calc['annual_discount_cents'],$calc['total_cents'],$calc['list_cents'],$calc['savings_cents'],$calc['monthly_equivalent_cents'],$expires]);
        foreach ($lines as $slug=>$l) query('INSERT INTO plan_quote_items(quote_id,product,price_id,monthly_cents,list_cents,amount_cents) VALUES (?,?,?,?,?,?)',[$id,$slug,$l['price_id'],$l['monthly_cents'],$l['monthly_cents']*$calc['months'],$calc['allocation'][$slug]]);
        audit('plans.quote_created','plan_quote',null,['quote'=>$id,'period'=>$period,'products'=>array_keys($lines),'total_cents'=>$calc['total_cents'],'policy'=>$policy['id']],planActor($u));
    });
    return planQuoteData($id,$u['id'])+['courtesy'=>array_intersect_key($courtesy,$lines)];
}
function planQuoteData(string $id,int $owner): array {
    $q=row('SELECT * FROM plan_quotes WHERE id=? AND owner_user_id=?',[$id,$owner]); if (!$q) fail(404,'Orçamento não encontrado.');
    foreach (['items_count','subtotal_cents','combo_bp','annual_bp','combo_discount_cents','annual_discount_cents','total_cents','list_cents','savings_cents','monthly_equivalent_cents','policy_id'] as $k) $q[$k]=(int)$q[$k];
    $q['items']=array_map(fn($i)=>['product'=>$i['product'],'name'=>PLAN_PRODUCTS[$i['product']]['name']??$i['product'],'monthly_cents'=>(int)$i['monthly_cents'],'list_cents'=>(int)$i['list_cents'],'amount_cents'=>(int)$i['amount_cents'],'price_id'=>(int)$i['price_id']],rows('SELECT * FROM plan_quote_items WHERE quote_id=? ORDER BY id',[$id]));
    $q['months']=$q['period']==='annual'?12:1; $q['expired']=$q['expires_at']<=now();
    return $q;
}
/** O orçamento continua válido? Rejeita expirado, usado, preço ou política alterados depois da emissão. */
function planQuoteCheck(array $q,string $purpose): void {
    if ($q['purpose']!==$purpose) fail(422,'Orçamento inválido para esta operação.','invalid_quote');
    if ($q['status']!=='open') fail(409,'Este orçamento já foi usado. Gere um novo.','quote_used');
    if ($q['expires_at']<=now()) { query("UPDATE plan_quotes SET status='expired' WHERE id=? AND status='open'",[$q['id']]); fail(409,'O orçamento expirou. Revise a seleção para gerar valores atualizados.','quote_expired'); }
    $prices=planPrices(); $policy=planPolicy();
    if ($policy['id']!==$q['policy_id']) fail(409,'A política de descontos mudou. Revise a seleção para ver os valores atualizados.','prices_changed');
    foreach ($q['items'] as $i) { $p=$prices[$i['product']]??null; if (!$p || $p['id']!==$i['price_id'] || !$p['visible']) fail(409,'O preço de '.$i['name'].' mudou. Revise a seleção para ver os valores atualizados.','prices_changed'); }
}

// ---------- Provedor de pagamento (interface substituível) ----------
function planProviderName(): string {
    $p=(string)(billingConfig()['plans_provider']??'none');
    return in_array($p,['mercadopago','sandbox'],true)?$p:'none';
}
function planProviderAvailable(): bool {
    $p=planProviderName();
    if ($p==='sandbox') return (config()['environment']??'production')==='development' && strlen((string)(billingConfig()['plans_sandbox_secret']??''))>=32;
    if ($p==='mercadopago') return billingReady();
    return false;
}
function planRequireProvider(): string {
    if (!planProviderAvailable()) fail(503,'A contratação online está em preparação. Fale com a Vortexis Clinic ou resgate um token de acesso.','checkout_unavailable');
    return planProviderName();
}
/** Cria a cobrança no provedor e devolve [ref, checkout_url]. */
function planGatewayCreate(array $invoice,array $sub,?callable $request=null): array {
    $provider=$invoice['provider'];
    if ($provider==='sandbox') {
        $ref='sbx_'.bin2hex(random_bytes(12));
        query('INSERT INTO plan_sandbox_payments(id,invoice_id,amount_cents) VALUES (?,?,?)',[$ref,$invoice['id'],$invoice['amount_cents']]);
        return ['ref'=>$ref,'checkout_url'=>'planos/teste-pagamento.html#'.$ref];
    }
    if ($provider==='mercadopago') {
        $url=rtrim((string)billingConfig()['public_url'],'/');
        $payload=['items'=>[['id'=>'plano-'.$sub['id'],'title'=>'Vortexis Clinic · plano '.($invoice['months']===12?'anual':'mensal'),'quantity'=>1,'currency_id'=>'BRL','unit_price'=>$invoice['amount_cents']/100]],
            'external_reference'=>$invoice['id'],'payer'=>['email'=>$sub['billing_email']],'notification_url'=>$url.'/api/plans-webhook.php?provider=mercadopago',
            'back_urls'=>['success'=>$url.'/planos/#conta','pending'=>$url.'/planos/#conta','failure'=>$url.'/planos/#conta'],'auto_return'=>'approved',
            'statement_descriptor'=>'VORTEXIS','metadata'=>['plan_invoice'=>$invoice['id']]];
        $remote=($request??__NAMESPACE__.'\\mpRequest')('POST','/checkout/preferences',$payload,$invoice['id'].'-'.substr(hash('sha256',(string)microtime(true)),0,8));
        $checkout=mpCheckoutUrl($remote[billingConfig()['live_mode']?'init_point':'sandbox_init_point']??$remote['init_point']??null);
        if (!$checkout || empty($remote['id'])) fail(502,'O provedor de pagamento não devolveu um checkout válido.','provider_invalid');
        return ['ref'=>'pref_'.mpResourceId($remote['id']),'checkout_url'=>$checkout];
    }
    fail(503,'Provedor de pagamento indisponível.','checkout_unavailable');
}
/** Consulta o estado real no provedor. Nunca usa o status enviado no corpo do webhook. */
function planGatewayStatus(array $invoice,?callable $request=null): ?array {
    if ($invoice['provider']==='sandbox') {
        $p=row('SELECT * FROM plan_sandbox_payments WHERE id=? AND invoice_id=?',[(string)$invoice['provider_ref'],$invoice['id']]);
        if (!$p) return null;
        if ((int)$p['amount_cents']!==(int)$invoice['amount_cents']) fail(409,'Pagamento incompatível com a fatura.','provider_mismatch');
        return ['status'=>['pending'=>'pending','approved'=>'paid','rejected'=>'failed','refunded'=>'refunded'][$p['status']],'updated_at'=>$p['updated_at'],'payment_ref'=>$p['id']];
    }
    if ($invoice['provider']==='mercadopago') {
        $found=($request??__NAMESPACE__.'\\mpRequest')('GET','/v1/payments/search?sort=date_last_updated&criteria=desc&external_reference='.rawurlencode($invoice['id']));
        $best=null;
        foreach ($found['results']??[] as $p) if ((string)($p['external_reference']??'')===$invoice['id']) { $m=planMpMap($p,$invoice); if ($m && (!$best || $m['rank']>$best['rank'] || ($m['rank']===$best['rank'] && $m['updated_at']>$best['updated_at']))) $best=$m; }
        return $best;
    }
    return null;
}
/** Converte um pagamento do Mercado Pago, conferindo valor, moeda, vendedor e modo. */
function planMpMap(array $p,array $invoice): ?array {
    $cfg=billingConfig();
    if (($p['currency_id']??'')!=='BRL' || (string)($p['collector_id']??'')!==(string)$cfg['collector_id'] || (bool)($p['live_mode']??false)!==(bool)$cfg['live_mode'] ||
        (int)round((float)($p['transaction_amount']??0)*100)!==(int)$invoice['amount_cents']) return null;
    $s=(string)($p['status']??'');
    if ((float)($p['transaction_amount_refunded']??0)>0 || in_array($s,['refunded','charged_back'],true)) $status='refunded';
    elseif ($s==='approved') $status='paid'; elseif (in_array($s,['rejected','cancelled'],true)) $status='failed'; elseif (in_array($s,['pending','in_process','authorized','in_mediation'],true)) $status='pending'; else return null;
    return ['status'=>$status,'updated_at'=>billingDate($p['date_last_updated']??$p['date_created']??null),'payment_ref'=>mpResourceId($p['id']??''),'rank'=>['pending'=>0,'failed'=>1,'paid'=>2,'refunded'=>3][$status]];
}

// ---------- Faturas, pagamentos e direitos ----------
function planInvoiceCreate(array $sub,string $kind,array $items,int $amount,?string $start=null): array {
    $id=bin2hex(random_bytes(16)); $months=$sub['period']==='annual'?12:1;
    query('INSERT INTO plan_invoices(id,subscription_id,kind,period_start,months,amount_cents,items_json,provider,due_at) VALUES (?,?,?,?,?,?,?,?,?)',
        [$id,$sub['id'],$kind,$start,$months,$amount,json($items),$sub['provider'],$start??now()]);
    return row('SELECT * FROM plan_invoices WHERE id=?',[$id]);
}
/** Aplica o estado confirmado pelo provedor. Idempotente, ignora eventos antigos e nunca "desestorna". */
function planApplyStatus(string $invoiceId,array $st,string $origin): array {
    return tx(null,function() use($invoiceId,$st,$origin) {
        $inv=row('SELECT * FROM plan_invoices WHERE id=? FOR UPDATE',[$invoiceId]); if (!$inv) fail(404,'Fatura não encontrada.');
        $sub=row('SELECT * FROM plan_subscriptions WHERE id=? FOR UPDATE',[$inv['subscription_id']]);
        $new=$st['status']; $old=$inv['status'];
        if ($inv['provider_updated_at'] && $inv['provider_updated_at']>$st['updated_at']) return ['changed'=>false,'reason'=>'stale'];
        $allowed=['pending'=>['paid','failed','refunded','pending'],'failed'=>['paid','pending','failed','refunded'],'canceled'=>['paid','refunded','canceled'],'expired'=>['paid','refunded','expired'],'paid'=>['refunded','paid'],'refunded'=>['refunded']];
        if (!in_array($new,$allowed[$old]??[],true)) return ['changed'=>false,'reason'=>'transition'];
        query('UPDATE plan_invoices SET provider_updated_at=?,updated_at=? WHERE id=?',[$st['updated_at'],now(),$inv['id']]);
        if ($new===$old) return ['changed'=>false,'reason'=>'same'];
        $actor=['id'=>null,'tenant_id'=>null];
        if ($new==='paid') {
            $items=json_decode($inv['items_json'],true);
            $start=$inv['kind']==='renewal' && $sub['current_period_end'] && $sub['current_period_end']>now()?$sub['current_period_end']:now();
            $end=planAddMonths($start,(int)$inv['months']);
            query("UPDATE plan_invoices SET status='paid',paid_at=?,covered_start=?,covered_end=? WHERE id=?",[now(),$start,$end,$inv['id']]);
            $status=$sub['cancel_at_period_end']?'cancel_scheduled':'active';
            query('UPDATE plan_subscriptions SET status=?,current_period_start=?,current_period_end=?,version=version+1,updated_at=? WHERE id=?',[$status,$start,$end,now(),$sub['id']]);
            foreach ($items as $i) {
                $e=row('SELECT id,valid_from FROM plan_entitlements WHERE subscription_id=? AND product=? FOR UPDATE',[$sub['id'],$i['product']]);
                if ($e) query('UPDATE plan_entitlements SET valid_until=?,revoked_at=NULL,revoke_reason=NULL,updated_at=? WHERE id=?',[$end,now(),$e['id']]);
                else insert('plan_entitlements',['owner_user_id'=>$sub['owner_user_id'],'product'=>$i['product'],'subscription_id'=>$sub['id'],'tenant_id'=>planDefaultTenant((int)$sub['owner_user_id'],$i['product']),'valid_from'=>$start,'valid_until'=>$end]);
            }
            audit('plans.payment_confirmed','plan_subscription',(int)$sub['id'],['invoice'=>$inv['id'],'amount_cents'=>(int)$inv['amount_cents'],'until'=>$end,'origin'=>$origin],$actor);
        } elseif ($new==='refunded') {
            query("UPDATE plan_invoices SET status='refunded' WHERE id=?",[$inv['id']]);
            if ($old==='paid') {
                foreach (json_decode($inv['items_json'],true) as $i) query("UPDATE plan_entitlements SET revoked_at=?,revoke_reason='refund',updated_at=? WHERE subscription_id=? AND product=? AND revoked_at IS NULL",[now(),now(),$sub['id'],$i['product']]);
                query("UPDATE plan_subscriptions SET status='refunded',current_period_end=?,version=version+1,updated_at=? WHERE id=?",[now(),now(),$sub['id']]);
            }
            audit('plans.payment_refunded','plan_subscription',(int)$sub['id'],['invoice'=>$inv['id'],'origin'=>$origin],$actor);
        } else {
            query('UPDATE plan_invoices SET status=? WHERE id=?',[$new,$inv['id']]);
            if ($new==='failed') audit('plans.payment_failed','plan_subscription',(int)$sub['id'],['invoice'=>$inv['id'],'origin'=>$origin],$actor);
        }
        return ['changed'=>true,'status'=>$new];
    });
}
/** Ambiente já existente do titular para o produto (o mais antigo ativo), se houver. Senão o direito é vinculado no primeiro uso. */
function planDefaultTenant(int $owner,string $product): ?int {
    $id=scalar("SELECT t.id FROM tenants t WHERE t.owner_user_id=? AND t.product=? AND t.status='active' AND NOT EXISTS (SELECT 1 FROM plan_entitlements e WHERE e.tenant_id=t.id AND e.product=? AND e.revoked_at IS NULL) ORDER BY t.id LIMIT 1",[$owner,$product,$product]);
    return $id?(int)$id:null;
}
function planSyncInvoice(array $inv,string $origin='sync'): array {
    if (!$inv['provider_ref']) return ['changed'=>false];
    $st=planGatewayStatus($inv); if (!$st) return ['changed'=>false];
    return planApplyStatus($inv['id'],$st,$origin);
}

// ---------- Assinatura ----------
function planOpenSubscription(int $owner,bool $lock=false): ?array {
    return row('SELECT * FROM plan_subscriptions WHERE owner_user_id=? AND status IN (\'pending\',\'active\',\'past_due\',\'cancel_scheduled\') ORDER BY id DESC LIMIT 1'.($lock?' FOR UPDATE':''),[$owner]);
}
function planOwnedSubscription(array $u,mixed $id,bool $lock=false): array {
    $s=row('SELECT * FROM plan_subscriptions WHERE id=? AND owner_user_id=?'.($lock?' FOR UPDATE':''),[integer($id),$u['id']]);
    if (!$s) fail(404,'Assinatura não encontrada.'); return $s;
}
function planCheckout(array $u,array $d): array {
    $provider=planRequireProvider(); authLimit('plan-checkout',(string)$u['id'],15);
    if (($d['accept_terms']??false)!==true) fail(422,'Leia e aceite as condições (valor, frequência e renovação) antes de continuar.','terms_required');
    $org=text($d,'org_name',2,160); $doc=preg_replace('/\D+/','',(string)($d['org_document']??''));
    if ($doc!=='' && !in_array(strlen($doc),[11,14],true)) fail(422,'CPF ou CNPJ inválido.');
    $email=strtolower(trim((string)($d['billing_email']??$u['email']))); if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>254) fail(422,'Informe um e-mail de cobrança válido.');
    $qid=(string)($d['quote_id']??''); if (!preg_match('/^[a-f0-9]{32}$/D',$qid)) fail(422,'Orçamento inválido.','invalid_quote');
    $res=tx(null,function() use($u,$qid,$org,$doc,$email,$provider,$d) {
        query('SELECT id FROM users WHERE id=? FOR UPDATE',[$u['id']]);
        $q=planQuoteData($qid,$u['id']); planQuoteCheck($q,'new');
        if (!isset($d['expected_total_cents']) || (int)$d['expected_total_cents']!==$q['total_cents']) fail(409,'O valor exibido não confere com o calculado no servidor. Revise o resumo.','total_mismatch');
        if ($open=planOpenSubscription($u['id'])) fail(409,$open['status']==='pending'?'Você já tem uma contratação aguardando pagamento. Conclua ou cancele antes de iniciar outra.':'Você já tem uma assinatura. Use "Alterar plano" para incluir ou remover sistemas.','subscription_exists');
        $courtesy=planCourtesy($u['id']); foreach ($q['items'] as $i) if (!empty($courtesy[$i['product']]['lifetime'])) fail(422,$i['name'].' já está liberado por cortesia vitalícia.','already_entitled');
        $sid=insert('plan_subscriptions',['owner_user_id'=>$u['id'],'org_name'=>$org,'org_document'=>$doc,'billing_email'=>$email,'period'=>$q['period'],'amount_cents'=>$q['total_cents'],'quote_id'=>$q['id'],'policy_id'=>$q['policy_id'],'provider'=>$provider,'terms_version'=>PLAN_TERMS_VERSION,'terms_accepted_at'=>now()]);
        foreach ($q['items'] as $i) insert('plan_subscription_items',['subscription_id'=>$sid,'product'=>$i['product'],'monthly_cents'=>$i['monthly_cents'],'amount_cents'=>$i['amount_cents']]);
        query("UPDATE plan_quotes SET status='used' WHERE id=?",[$q['id']]);
        $sub=row('SELECT * FROM plan_subscriptions WHERE id=?',[$sid]);
        $inv=planInvoiceCreate($sub,'initial',array_map(fn($i)=>['product'=>$i['product'],'amount_cents'=>$i['amount_cents']],$q['items']),$q['total_cents']);
        audit('plans.checkout_started','plan_subscription',$sid,['quote'=>$q['id'],'period'=>$q['period'],'total_cents'=>$q['total_cents'],'products'=>array_column($q['items'],'product'),'terms'=>PLAN_TERMS_VERSION],planActor($u));
        return ['sub'=>$sub,'invoice'=>$inv];
    });
    return planInvoicePay($u,$res['invoice']['id'])+['subscription_id'=>(int)$res['sub']['id']];
}
/** Gera (ou reaproveita) o checkout de uma fatura pendente ou recusada. */
function planInvoicePay(array $u,string $invoiceId): array {
    $inv=row('SELECT i.* FROM plan_invoices i JOIN plan_subscriptions s ON s.id=i.subscription_id WHERE i.id=? AND s.owner_user_id=?',[$invoiceId,$u['id']]);
    if (!$inv) fail(404,'Fatura não encontrada.');
    if (!in_array($inv['status'],['pending','failed'],true)) fail(409,'Esta fatura não está aberta para pagamento.','invoice_closed');
    if ($inv['provider']!==planProviderName() || !planProviderAvailable()) fail(503,'A contratação online está em preparação.','checkout_unavailable');
    if ($inv['status']==='pending' && $inv['checkout_url']) return ['invoice_id'=>$inv['id'],'checkout_url'=>$inv['checkout_url'],'amount_cents'=>(int)$inv['amount_cents']];
    $sub=row('SELECT * FROM plan_subscriptions WHERE id=?',[$inv['subscription_id']]);
    $g=planGatewayCreate($inv,$sub);
    query("UPDATE plan_invoices SET provider_ref=?,checkout_url=?,status='pending',updated_at=? WHERE id=?",[$g['ref'],$g['checkout_url'],now(),$inv['id']]);
    return ['invoice_id'=>$inv['id'],'checkout_url'=>$g['checkout_url'],'amount_cents'=>(int)$inv['amount_cents']];
}
function planItems(int $sid,bool $activeOnly=true): array {
    return array_map(fn($i)=>['product'=>$i['product'],'name'=>PLAN_PRODUCTS[$i['product']]['name']??$i['product'],'monthly_cents'=>(int)$i['monthly_cents'],'amount_cents'=>(int)$i['amount_cents'],'active'=>(bool)$i['active']],
        rows('SELECT * FROM plan_subscription_items WHERE subscription_id=?'.($activeOnly?' AND active=1':'').' ORDER BY id',[$sid]));
}
function planMe(array $u): array {
    $subs=rows('SELECT * FROM plan_subscriptions WHERE owner_user_id=? ORDER BY id DESC LIMIT 5',[$u['id']]); $out=[];
    foreach ($subs as $s) {
        $change=row("SELECT c.id,c.effective_at,c.quote_id FROM plan_changes c WHERE c.subscription_id=? AND c.status='scheduled' ORDER BY id DESC LIMIT 1",[$s['id']]);
        $out[]=['id'=>(int)$s['id'],'status'=>$s['status'],'period'=>$s['period'],'amount_cents'=>(int)$s['amount_cents'],'org_name'=>$s['org_name'],'billing_email'=>$s['billing_email'],
            'current_period_start'=>$s['current_period_start'],'current_period_end'=>$s['current_period_end'],'cancel_at_period_end'=>(bool)$s['cancel_at_period_end'],'provider'=>$s['provider'],
            'items'=>planItems((int)$s['id']),'scheduled_change'=>$change?['id'=>(int)$change['id'],'effective_at'=>$change['effective_at'],'quote'=>planQuoteData($change['quote_id'],$u['id'])]:null,
            'invoices'=>array_map(fn($i)=>['id'=>$i['id'],'kind'=>$i['kind'],'status'=>$i['status'],'amount_cents'=>(int)$i['amount_cents'],'months'=>(int)$i['months'],'due_at'=>$i['due_at'],'paid_at'=>$i['paid_at'],'covered_start'=>$i['covered_start'],'covered_end'=>$i['covered_end'],'can_pay'=>in_array($i['status'],['pending','failed'],true) && in_array($s['status'],PLAN_OPEN_STATUSES,true)],rows('SELECT * FROM plan_invoices WHERE subscription_id=? ORDER BY created_at DESC LIMIT 24',[$s['id']]))];
    }
    // Direitos efetivos por produto (o que o backend libera de fato) e ambientes do titular.
    $ents=rows('SELECT product,tenant_id,valid_from,valid_until,revoked_at FROM plan_entitlements WHERE owner_user_id=? ORDER BY valid_until DESC',[$u['id']]);
    $tenants=rows("SELECT id,name,product,status FROM tenants WHERE owner_user_id=? ORDER BY id",[$u['id']]);
    $access=[];
    foreach (PLAN_PRODUCTS as $slug=>$p) {
        $e=null; foreach ($ents as $x) if ($x['product']===$slug && !$x['revoked_at']) { $e=$x; break; }
        $access[]=['product'=>$slug,'name'=>$p['name'],'launch'=>$p['launch'],'plan_active'=>$e && $e['valid_from']<=now() && $e['valid_until']>now(),'plan_until'=>$e['valid_until']??null,
            'environments'=>array_values(array_map(fn($t)=>['id'=>(int)$t['id'],'name'=>$t['name'],'bound'=>$e && (int)$e['tenant_id']===(int)$t['id']],array_filter($tenants,fn($t)=>$t['product']===$slug)))];
    }
    return ['user'=>['name'=>$u['name'],'email'=>$u['email']],'subscriptions'=>$out,'access'=>$access,'courtesy'=>planCourtesy($u['id']),'checkout_available'=>planProviderAvailable(),'provider'=>planProviderName()];
}
function planCancel(array $u,array $s): array {
    return tx(null,function() use($u,$s) {
        $s=planOwnedSubscription($u,$s['id'],true);
        if ($s['status']==='pending') {
            query("UPDATE plan_subscriptions SET status='canceled',canceled_at=?,version=version+1,updated_at=? WHERE id=?",[now(),now(),$s['id']]);
            query("UPDATE plan_invoices SET status='canceled',updated_at=? WHERE subscription_id=? AND status IN ('pending','failed')",[now(),$s['id']]);
            audit('plans.checkout_canceled','plan_subscription',(int)$s['id'],[],planActor($u)); return ['status'=>'canceled'];
        }
        if (!in_array($s['status'],['active','past_due'],true)) fail(409,'Esta assinatura não pode ser cancelada agora.','invalid_state');
        query("UPDATE plan_subscriptions SET status='cancel_scheduled',cancel_at_period_end=1,canceled_at=?,version=version+1,updated_at=? WHERE id=?",[now(),now(),$s['id']]);
        query("UPDATE plan_invoices SET status='canceled',updated_at=? WHERE subscription_id=? AND kind='renewal' AND status IN ('pending','failed')",[now(),$s['id']]);
        query("UPDATE plan_changes SET status='canceled',canceled_at=? WHERE subscription_id=? AND status='scheduled'",[now(),$s['id']]);
        audit('plans.cancel_scheduled','plan_subscription',(int)$s['id'],['until'=>$s['current_period_end']],planActor($u));
        return ['status'=>'cancel_scheduled','access_until'=>$s['current_period_end']];
    });
}
function planResume(array $u,array $s): array {
    return tx(null,function() use($u,$s) {
        $s=planOwnedSubscription($u,$s['id'],true);
        if ($s['status']!=='cancel_scheduled' || $s['current_period_end']<=now()) fail(409,'Não há cancelamento agendado para desfazer.','invalid_state');
        query("UPDATE plan_subscriptions SET status='active',cancel_at_period_end=0,canceled_at=NULL,version=version+1,updated_at=? WHERE id=?",[now(),$s['id']]);
        audit('plans.cancel_reverted','plan_subscription',(int)$s['id'],[],planActor($u)); return ['status'=>'active'];
    });
}
function planChangeSimulate(array $u,array $s,array $d): array {
    if (!in_array($s['status'],['active','past_due'],true) || !$s['current_period_end']) fail(409,'A alteração de plano fica disponível com a assinatura ativa.','invalid_state');
    $q=planQuoteCreate($u,$d,'change',$s); $current=array_column(planItems((int)$s['id']),'product');
    $next=array_column($q['items'],'product');
    return $q+['effective_at'=>$s['current_period_end'],'added'=>array_values(array_diff($next,$current)),'removed'=>array_values(array_diff($current,$next)),
        'current_amount_cents'=>(int)$s['amount_cents'],'current_period'=>$s['period'],'note'=>'A mudança entra em vigor no próximo ciclo. Nada é cobrado agora: a fatura do próximo ciclo já virá com o novo valor. Os sistemas removidos continuam liberados até o fim do período pago.'];
}
function planChangeSchedule(array $u,array $s,array $d): array {
    if (($d['accept']??false)!==true) fail(422,'Confirme a alteração e o novo valor.','terms_required');
    $qid=(string)($d['quote_id']??''); if (!preg_match('/^[a-f0-9]{32}$/D',$qid)) fail(422,'Orçamento inválido.','invalid_quote');
    return tx(null,function() use($u,$s,$qid,$d) {
        $s=planOwnedSubscription($u,$s['id'],true);
        if (!in_array($s['status'],['active','past_due'],true)) fail(409,'A alteração de plano fica disponível com a assinatura ativa.','invalid_state');
        $q=planQuoteData($qid,$u['id']); planQuoteCheck($q,'change'); if ((int)$q['subscription_id']!==(int)$s['id']) fail(422,'Orçamento inválido.','invalid_quote');
        if (!isset($d['expected_total_cents']) || (int)$d['expected_total_cents']!==$q['total_cents']) fail(409,'O valor exibido não confere com o calculado no servidor.','total_mismatch');
        query("UPDATE plan_changes SET status='canceled',canceled_at=? WHERE subscription_id=? AND status='scheduled'",[now(),$s['id']]);
        $id=insert('plan_changes',['subscription_id'=>$s['id'],'quote_id'=>$q['id'],'effective_at'=>$s['current_period_end'],'requested_by'=>$u['id'],'accepted_at'=>now()]);
        query("UPDATE plan_quotes SET status='used' WHERE id=?",[$q['id']]);
        // Fatura de renovação ainda não paga é refeita com o novo plano (nada foi cobrado).
        query("UPDATE plan_invoices SET status='canceled',updated_at=? WHERE subscription_id=? AND kind='renewal' AND status IN ('pending','failed')",[now(),$s['id']]);
        audit('plans.change_scheduled','plan_subscription',(int)$s['id'],['quote'=>$q['id'],'period'=>$q['period'],'total_cents'=>$q['total_cents'],'effective_at'=>$s['current_period_end']],planActor($u));
        return ['id'=>$id,'effective_at'=>$s['current_period_end']];
    });
}
/** Aplica a mudança agendada (itens, período, valor) no momento de gerar a renovação. */
function planApplyChange(array $s): array {
    $c=row("SELECT * FROM plan_changes WHERE subscription_id=? AND status='scheduled' ORDER BY id DESC LIMIT 1 FOR UPDATE",[$s['id']]);
    if (!$c) return $s;
    $q=planQuoteData($c['quote_id'],(int)$s['owner_user_id']);
    query('UPDATE plan_subscription_items SET active=0,removed_at=? WHERE subscription_id=? AND active=1',[now(),$s['id']]);
    foreach ($q['items'] as $i) insert('plan_subscription_items',['subscription_id'=>$s['id'],'product'=>$i['product'],'monthly_cents'=>$i['monthly_cents'],'amount_cents'=>$i['amount_cents']]);
    query('UPDATE plan_subscriptions SET period=?,amount_cents=?,policy_id=?,version=version+1,updated_at=? WHERE id=?',[$q['period'],$q['total_cents'],$q['policy_id'],now(),$s['id']]);
    query("UPDATE plan_changes SET status='applied',applied_at=? WHERE id=?",[now(),$c['id']]);
    audit('plans.change_applied','plan_subscription',(int)$s['id'],['change'=>(int)$c['id'],'total_cents'=>$q['total_cents']],['id'=>null,'tenant_id'=>null]);
    return row('SELECT * FROM plan_subscriptions WHERE id=?',[$s['id']]);
}
/** Rotina periódica: orçamentos vencidos, faturas de renovação, inadimplência, fim de cancelamento e expiração. Idempotente. */
function planCron(?string $at=null): array {
    $n=$at??now(); $out=['quotes_expired'=>0,'renewals'=>0,'past_due'=>0,'expired'=>0,'pending_expired'=>0];
    $out['quotes_expired']=query("UPDATE plan_quotes SET status='expired' WHERE status='open' AND expires_at<=?",[$n])->rowCount();
    foreach (rows("SELECT id FROM plan_subscriptions WHERE status IN ('pending','active','past_due','cancel_scheduled')") as $r) tx(null,function() use($r,$n,&$out) {
        $s=row('SELECT * FROM plan_subscriptions WHERE id=? FOR UPDATE',[$r['id']]); $policy=planPolicy();
        if ($s['status']==='pending') {
            if (strtotime($s['created_at'].' UTC')<strtotime($n.' UTC')-7*86400 && !scalar("SELECT 1 FROM plan_invoices WHERE subscription_id=? AND status='paid'",[$s['id']])) {
                query("UPDATE plan_subscriptions SET status='canceled',canceled_at=?,updated_at=? WHERE id=?",[$n,$n,$s['id']]);
                query("UPDATE plan_invoices SET status='expired',updated_at=? WHERE subscription_id=? AND status IN ('pending','failed')",[$n,$s['id']]); $out['pending_expired']++;
            }
            return;
        }
        $end=$s['current_period_end'];
        if ($s['status']==='cancel_scheduled') { if ($end<=$n) { query("UPDATE plan_subscriptions SET status='expired',updated_at=? WHERE id=?",[$n,$s['id']]); audit('plans.expired','plan_subscription',(int)$s['id'],['reason'=>'canceled'],['id'=>null,'tenant_id'=>null]); $out['expired']++; } return; }
        $open=row("SELECT id FROM plan_invoices WHERE subscription_id=? AND kind='renewal' AND status IN ('pending','failed') LIMIT 1",[$s['id']]);
        if (!$open && strtotime($end.' UTC')-(int)$policy['renewal_days']*86400<=strtotime($n.' UTC')) {
            $s=planApplyChange($s);
            $items=array_map(fn($i)=>['product'=>$i['product'],'amount_cents'=>$i['amount_cents']],planItems((int)$s['id']));
            planInvoiceCreate($s,'renewal',$items,(int)$s['amount_cents'],$end);
            audit('plans.renewal_invoice','plan_subscription',(int)$s['id'],['amount_cents'=>(int)$s['amount_cents'],'due_at'=>$end],['id'=>null,'tenant_id'=>null]); $out['renewals']++;
        }
        if ($s['status']==='active' && $end<=$n) { query("UPDATE plan_subscriptions SET status='past_due',updated_at=? WHERE id=?",[$n,$s['id']]); audit('plans.past_due','plan_subscription',(int)$s['id'],[],['id'=>null,'tenant_id'=>null]); $out['past_due']++; }
        if ($s['status']==='past_due' && strtotime($end.' UTC')+(int)$policy['grace_days']*86400<=strtotime($n.' UTC')) {
            query("UPDATE plan_subscriptions SET status='expired',updated_at=? WHERE id=?",[$n,$s['id']]);
            query("UPDATE plan_invoices SET status='expired',updated_at=? WHERE subscription_id=? AND kind='renewal' AND status IN ('pending','failed')",[$n,$s['id']]);
            audit('plans.expired','plan_subscription',(int)$s['id'],['reason'=>'unpaid'],['id'=>null,'tenant_id'=>null]); $out['expired']++;
        }
    });
    return $out;
}

// ---------- Webhook ----------
/** Verifica, deduplica e processa: o estado vem sempre de uma consulta ao provedor. */
function planWebhook(string $provider,string $eventId,string $type,string $resource): array {
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,120}$/D',$eventId) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$resource)) fail(400,'Notificação inválida.');
    try { insert('plan_webhook_events',['provider'=>$provider,'event_id'=>$eventId,'event_type'=>substr($type,0,60),'resource_id'=>$resource]); }
    catch (\PDOException $e) { if ($e->getCode()==='23000') return ['duplicate'=>true]; throw $e; }
    $inv=null;
    if ($provider==='sandbox') $inv=row('SELECT i.* FROM plan_invoices i JOIN plan_sandbox_payments p ON p.invoice_id=i.id WHERE p.id=?',[$resource]);
    if ($provider==='mercadopago' && $type==='payment') {
        $p=mpRequest('GET','/v1/payments/'.rawurlencode($resource));
        $inv=row("SELECT * FROM plan_invoices WHERE id=? AND provider='mercadopago'",[(string)($p['external_reference']??'')]);
    }
    if (!$inv) { query("UPDATE plan_webhook_events SET status='ignored',processed_at=? WHERE provider=? AND event_id=?",[now(),$provider,$eventId]); return ['ignored'=>true]; }
    try { $r=planSyncInvoice($inv,'webhook'); }
    catch (\Throwable $e) { query("UPDATE plan_webhook_events SET status='failed',processed_at=? WHERE provider=? AND event_id=?",[now(),$provider,$eventId]); throw $e; }
    query("UPDATE plan_webhook_events SET status='processed',processed_at=? WHERE provider=? AND event_id=?",[now(),$provider,$eventId]);
    return ['processed'=>true]+$r;
}
function planSandboxSignature(string $raw,int $ts): string { return hash_hmac('sha256',$ts.'.'.$raw,(string)billingConfig()['plans_sandbox_secret']); }

// ---------- Painel comercial ----------
function planAdminData(): array {
    $prices=planPrices();
    return ['catalog'=>array_map(fn($slug)=>['product'=>$slug,'name'=>PLAN_PRODUCTS[$slug]['name'],'current'=>$prices[$slug]??null],array_keys(PLAN_PRODUCTS)),
        'price_history'=>rows('SELECT p.id,p.product,p.monthly_cents,p.visible,p.eligible,p.valid_from,p.note,p.created_at,u.name author FROM plan_prices p JOIN users u ON u.id=p.created_by ORDER BY p.id DESC LIMIT 200'),
        'policy'=>planPolicy(),'policies'=>array_map(fn($p)=>planPolicy((int)$p['id'])+['author'=>$p['author']],rows('SELECT p.id,u.name author FROM plan_policies p LEFT JOIN users u ON u.id=p.created_by ORDER BY p.id DESC LIMIT 30')),
        'scheduled'=>['prices'=>rows('SELECT product,monthly_cents,valid_from FROM plan_prices WHERE valid_from>? ORDER BY valid_from',[now()]),'policies'=>rows('SELECT id,valid_from FROM plan_policies WHERE valid_from>? ORDER BY valid_from',[now()])],
        'subscriptions'=>rows("SELECT s.id,s.org_name,s.status,s.period,s.amount_cents,s.current_period_end,s.provider,s.created_at,u.email,(SELECT GROUP_CONCAT(product ORDER BY product) FROM plan_subscription_items i WHERE i.subscription_id=s.id AND i.active=1) products FROM plan_subscriptions s JOIN users u ON u.id=s.owner_user_id ORDER BY s.id DESC LIMIT 200"),
        'provider'=>planProviderName(),'checkout_available'=>planProviderAvailable()];
}
function planAdminPrice(array $c,array $d): array {
    $slug=choice($d['product']??'',array_keys(PLAN_PRODUCTS)); $cents=integer($d['monthly_cents']??0,1,10000000);
    $from=planValidFrom($d); $note=text($d,'note',0,300);
    return tx(null,function() use($c,$slug,$cents,$from,$note,$d) {
        $id=insert('plan_prices',['product'=>$slug,'monthly_cents'=>$cents,'visible'=>array_key_exists('visible',$d)?(!empty($d['visible'])?1:0):1,'eligible'=>array_key_exists('eligible',$d)?(!empty($d['eligible'])?1:0):1,'valid_from'=>$from,'note'=>$note,'created_by'=>$c['id']]);
        audit('plans.price_saved','plan_price',$id,['product'=>$slug,'monthly_cents'=>$cents,'valid_from'=>$from,'visible'=>!empty($d['visible'])],$c);
        return ['id'=>$id];
    });
}
function planValidFrom(array $d): string {
    $v=$d['valid_from']??''; if ($v===''||$v===null) return now();
    if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/D',$v)) fail(422,'Data de vigência inválida.');
    $dt=new \DateTimeImmutable(str_replace('T',' ',$v).(strlen($v)===10?' 00:00':''),new \DateTimeZone(config()['timezone']??'America/Sao_Paulo'));
    $utc=$dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    return $utc<now()?now():$utc; // Nunca retroage: cobranças e orçamentos já emitidos não mudam.
}
function planAdminPolicy(array $c,array $d): array {
    $annual=integer($d['annual_bp']??-1,0,3000); $tiers=$d['tiers']??null;
    if (!is_array($tiers) || !$tiers || count($tiers)>10) fail(422,'Informe as faixas de desconto.');
    $norm=[]; foreach ($tiers as $t) { if (!is_array($t)) fail(422,'Faixa inválida.'); $norm[]=['min_qty'=>integer($t['min_qty']??0,1,10),'max_qty'=>integer($t['max_qty']??0,1,10),'discount_bp'=>integer($t['discount_bp']??-1,0,1500)]; }
    usort($norm,fn($a,$b)=>$a['min_qty']<=>$b['min_qty']); $expect=1;
    foreach ($norm as $t) {
        if ($t['min_qty']!==$expect || $t['max_qty']<$t['min_qty']) fail(422,'As faixas precisam cobrir de 1 a 10 sistemas, em sequência e sem sobreposição.','invalid_tiers');
        if ($t['min_qty']===1 && $t['max_qty']===1 && $t['discount_bp']!==0) fail(422,'Um sistema sozinho não recebe desconto por combinação.','invalid_tiers');
        if ($t['min_qty']===1 && $t['max_qty']>1) fail(422,'A faixa de 1 sistema deve ser separada das combinações.','invalid_tiers');
        if ($t['min_qty']>=2 && ($t['discount_bp']<1000 || $t['discount_bp']>1500)) fail(422,'O desconto de combinação deve ficar entre 10% e 15%.','invalid_tiers');
        $expect=$t['max_qty']+1;
    }
    if ($expect!==11) fail(422,'As faixas precisam cobrir de 1 a 10 sistemas, em sequência e sem sobreposição.','invalid_tiers');
    $from=planValidFrom($d); $renewal=text($d,'renewal_text',20,1000);
    $quote=integer($d['quote_minutes']??60,10,10080); $rdays=integer($d['renewal_days']??7,1,30); $grace=integer($d['grace_days']??7,0,30);
    return tx(null,function() use($c,$annual,$norm,$from,$renewal,$quote,$rdays,$grace,$d) {
        $id=insert('plan_policies',['annual_bp'=>$annual,'valid_from'=>$from,'quote_minutes'=>$quote,'renewal_days'=>$rdays,'grace_days'=>$grace,'renewal_text'=>$renewal,'note'=>text($d,'note',0,300),'created_by'=>$c['id']]);
        foreach ($norm as $t) insert('plan_policy_tiers',['policy_id'=>$id]+$t);
        audit('plans.policy_saved','plan_policy',$id,['annual_bp'=>$annual,'tiers'=>$norm,'valid_from'=>$from],$c);
        return ['id'=>$id];
    });
}

// ---------- Rotas (api/clinic.php?r=plans/...) ----------
function plansRoute(string $route,string $method): mixed {
    if ($route==='plans/catalog' && $method==='GET') return planCatalog();
    if ($route==='plans/estimate' && $method==='POST') { authLimit('plan-estimate',$_SERVER['REMOTE_ADDR']??'',120); return planEstimate(body()); }
    if (str_starts_with($route,'plans/admin')) {
        $c=permit('platform');
        if ($route==='plans/admin' && $method==='GET') return planAdminData();
        if ($route==='plans/admin/prices' && $method==='POST') return planAdminPrice($c,body());
        if ($route==='plans/admin/policy' && $method==='POST') return planAdminPolicy($c,body());
        if ($route==='plans/admin/cron' && $method==='POST') return planCron();
        fail(404,'Operação não encontrada.');
    }
    if ($route==='plans/register' && $method==='POST') {
        if (!platformRegistrationEnabled()) fail(403,'O cadastro público está desativado. Fale com a Vortexis Clinic.');
        authLimit('plan-register',$_SERVER['REMOTE_ADDR']??'',4);
        $d=body(); $name=text($d,'name',2,100); $email=strtolower(text($d,'email',3,254)); $password=passwordValue($d);
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) fail(422,'Informe um e-mail válido.');
        $id=tx(null,function() use($name,$email,$password) {
            if (scalar('SELECT id FROM users WHERE email=?',[$email])) fail(409,'Não foi possível criar a conta com estes dados. Se você já usa um sistema Vortexis, entre com a sua conta.');
            $id=insert('users',['name'=>$name,'email'=>$email,'password_hash'=>passwordHash($password)]);
            audit('auth.registered','user',$id,['origin'=>'plans'],['id'=>$id,'tenant_id'=>null]); return $id;
        });
        createLogin(['id'=>$id],null); return ['csrf'=>$_SESSION['csrf']];
    }
    if ($route==='plans/logout' && $method==='POST') {
        if (!empty($_SESSION['token'])) query('UPDATE user_sessions SET revoked_at=? WHERE id=? AND revoked_at IS NULL',[now(),hash('sha256',$_SESSION['token'])]);
        $_SESSION=[]; session_regenerate_id(true); $_SESSION['csrf']=bin2hex(random_bytes(32)); return ['csrf'=>$_SESSION['csrf']];
    }
    $u=planUser();
    if ($route==='plans/me' && $method==='GET') return planMe($u);
    if ($route==='plans/quote' && $method==='POST') { if (planOpenSubscription($u['id'])) fail(409,'Você já tem uma assinatura. Use "Alterar plano".','subscription_exists'); return planQuoteCreate($u,body()); }
    if (preg_match('#^plans/quotes/([a-f0-9]{32})$#',$route,$m) && $method==='GET') return planQuoteData($m[1],$u['id']);
    if ($route==='plans/checkout' && $method==='POST') return planCheckout($u,body());
    if (preg_match('#^plans/invoices/([a-f0-9]{32})/(pay|sync)$#',$route,$m) && $method==='POST') {
        if ($m[2]==='pay') return planInvoicePay($u,$m[1]);
        authLimit('plan-sync',(string)$u['id'],30);
        $inv=row('SELECT i.* FROM plan_invoices i JOIN plan_subscriptions s ON s.id=i.subscription_id WHERE i.id=? AND s.owner_user_id=?',[$m[1],$u['id']]); if (!$inv) fail(404,'Fatura não encontrada.');
        planSyncInvoice($inv); return planMe($u);
    }
    if (preg_match('#^plans/subscriptions/(\d+)/(cancel|resume|change/simulate|change|change/cancel)$#',$route,$m) && $method==='POST') {
        $s=planOwnedSubscription($u,$m[1]);
        return match($m[2]) {
            'cancel'=>planCancel($u,$s), 'resume'=>planResume($u,$s),
            'change/simulate'=>planChangeSimulate($u,$s,body()), 'change'=>planChangeSchedule($u,$s,body()),
            'change/cancel'=>tx(null,function() use($u,$s) { $n=query("UPDATE plan_changes SET status='canceled',canceled_at=? WHERE subscription_id=? AND status='scheduled'",[now(),$s['id']])->rowCount(); if ($n) { query("UPDATE plan_invoices SET status='canceled',updated_at=? WHERE subscription_id=? AND kind='renewal' AND status IN ('pending','failed')",[now(),$s['id']]); audit('plans.change_canceled','plan_subscription',(int)$s['id'],[],planActor($u)); } return ['canceled'=>(bool)$n]; }),
        };
    }
    // Provedor de testes: só em desenvolvimento, só para o titular da fatura.
    if (preg_match('#^plans/sandbox/(sbx_[a-f0-9]{24})(?:/(approve|reject|refund))?$#',$route,$m)) {
        if (planProviderName()!=='sandbox' || !planProviderAvailable()) fail(404,'Operação não encontrada.');
        $p=row('SELECT p.*,i.subscription_id FROM plan_sandbox_payments p JOIN plan_invoices i ON i.id=p.invoice_id JOIN plan_subscriptions s ON s.id=i.subscription_id WHERE p.id=? AND s.owner_user_id=?',[$m[1],$u['id']]);
        if (!$p) fail(404,'Pagamento de teste não encontrado.');
        if ($method==='GET') return ['id'=>$p['id'],'amount_cents'=>(int)$p['amount_cents'],'status'=>$p['status'],'environment'=>'sandbox'];
        if ($method!=='POST' || empty($m[2])) fail(405,'Método não permitido.');
        $to=['approve'=>'approved','reject'=>'rejected','refund'=>'refunded'][$m[2]];
        if (($to==='refunded' && $p['status']!=='approved') || ($to!=='refunded' && $p['status']!=='pending')) fail(409,'Transição inválida no provedor de testes.');
        query('UPDATE plan_sandbox_payments SET status=?,updated_at=? WHERE id=?',[$to,gmdate('Y-m-d H:i:s'),$p['id']]);
        // O provedor de testes notifica como um gateway real: o processamento consulta o estado e aplica.
        return planWebhook('sandbox','evt_'.bin2hex(random_bytes(10)),'payment.updated',$p['id']);
    }
    fail(404,'Operação não encontrada.');
}
