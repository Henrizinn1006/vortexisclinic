<?php
declare(strict_types=1);
// Direitos de acesso vindos de planos personalizados (assinatura combinada).
// Lido pelo access() de cada produto: o direito vale só para o produto contratado e só para ambientes
// cujo dono é o titular da assinatura. Um direito por produto e assinatura, vinculado ao primeiro ambiente
// do titular que o usar (licença de 1 ambiente por produto). Nunca libera outro produto nem outra organização.
namespace VC;

/** @return array{active:bool,until:string,source:string}|null */
function planEntitlement(int $tenant,string $product): ?array {
    static $cache=[];
    $key=$tenant.':'.$product; if (array_key_exists($key,$cache)) return $cache[$key];
    try { $t=row('SELECT owner_user_id,product,status FROM tenants WHERE id=?',[$tenant]); }
    catch (\PDOException) { return $cache[$key]=null; } // Migration 017 ainda não aplicada: produtos seguem como antes.
    if (!$t || ($t['product']??'therapy')!==$product) return $cache[$key]=null;
    try {
        $e=row('SELECT id,tenant_id,valid_from,valid_until FROM plan_entitlements WHERE owner_user_id=? AND product=? AND revoked_at IS NULL AND (tenant_id=? OR tenant_id IS NULL) ORDER BY tenant_id IS NULL, valid_until DESC LIMIT 1',[$t['owner_user_id'],$product,$tenant]);
    } catch (\PDOException) { return $cache[$key]=null; }
    if (!$e) return $cache[$key]=null;
    if ($e['tenant_id']===null) {
        // Vincula ao ambiente que usou primeiro (atômico: outro ambiente concorrente não leva o mesmo direito).
        if ($t['status']!=='active' || scalar('SELECT id FROM plan_entitlements WHERE tenant_id=? AND product=? AND revoked_at IS NULL LIMIT 1',[$tenant,$product])) return $cache[$key]=null;
        if (!query('UPDATE plan_entitlements SET tenant_id=?,updated_at=? WHERE id=? AND tenant_id IS NULL',[$tenant,now(),$e['id']])->rowCount()) { unset($cache[$key]); return planEntitlementBound($tenant,$product); }
    }
    $n=now();
    return $cache[$key]=['active'=>$e['valid_from']<=$n && $e['valid_until']>$n,'until'=>$e['valid_until'],'source'=>'plan'];
}
function planEntitlementBound(int $tenant,string $product): ?array {
    $e=row('SELECT valid_from,valid_until FROM plan_entitlements WHERE tenant_id=? AND product=? AND revoked_at IS NULL ORDER BY valid_until DESC LIMIT 1',[$tenant,$product]);
    if (!$e) return null; $n=now();
    return ['active'=>$e['valid_from']<=$n && $e['valid_until']>$n,'until'=>$e['valid_until'],'source'=>'plan'];
}
/** Conta sem ambiente ativo que pode entrar no login central para gerir planos: titular de assinatura, ou cadastro sem nenhum vínculo anterior. */
function planAccountAllowed(int $user): bool {
    try { if (scalar('SELECT 1 FROM plan_subscriptions WHERE owner_user_id=? LIMIT 1',[$user])) return true; } catch (\PDOException) { return false; }
    if (scalar('SELECT 1 FROM tenant_users WHERE user_id=? LIMIT 1',[$user]) || scalar('SELECT 1 FROM tenants WHERE owner_user_id=? LIMIT 1',[$user])) return false;
    foreach (SUITE_PRODUCTS as $p) if (scalar("SELECT 1 FROM {$p['prefix']}_memberships WHERE user_id=? LIMIT 1",[$user])) return false;
    return true;
}
