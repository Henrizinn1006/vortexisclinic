-- ROLLBACK dos Planos personalizados (migration 017). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Remove preços, políticas, orçamentos, assinaturas combinadas, faturas, direitos de acesso e eventos de webhook dos planos.
-- Antes: confirme que não há assinatura paga em vigor (ou combine o acesso por token/estorno com cada titular).
-- Os produtos continuam funcionando: server/app/Entitlements.php trata a ausência das tabelas como "sem plano".
-- Tokens, pagamentos do Therapy e dados clínicos de todos os produtos NÃO são tocados.
-- Depois: remova o cron scripts/plans-cron.php e, se quiser, restaure os arquivos de release/planos-*/previous.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS plan_sandbox_payments, plan_webhook_events, plan_entitlements, plan_invoices, plan_changes, plan_subscription_items, plan_subscriptions, plan_quote_items, plan_quotes, plan_policy_tiers, plan_policies, plan_prices;
SET FOREIGN_KEY_CHECKS=1;
DELETE FROM schema_migrations WHERE version='017_plans.sql';
