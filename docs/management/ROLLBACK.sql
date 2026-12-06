-- ROLLBACK do Vortexis Management (migration 014). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Management (unidades, equipe, agenda administrativa, recepção, financeiro, repasses, estoque, vínculos e exportações).
-- Não toca nos produtos especializados: os vínculos eram somente leitura e nada foi copiado para eles.
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores (release/management-*/previous) e remova o cron do Management.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS mg_alert_dismissals, mg_appointment_status_history, mg_appointments, mg_billing_entries, mg_categories, mg_cost_centers, mg_expenses, mg_exports, mg_holidays, mg_insurers, mg_inventory_balances, mg_inventory_items, mg_invites, mg_membership_units, mg_memberships, mg_notification_jobs, mg_package_plans, mg_package_usage, mg_packages, mg_patients, mg_payment_allocations, mg_payments, mg_payout_batches, mg_payout_items, mg_payout_rules, mg_prices, mg_product_links, mg_professional_specialties, mg_recurring_expenses, mg_referrals, mg_resource_events, mg_resource_hours, mg_resources, mg_services, mg_settings, mg_specialties, mg_stock_movements, mg_suppliers, mg_units, mg_waitlist, mg_webhook_events, mg_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Management continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='management';
UPDATE managed_systems SET visible=0 WHERE slug='management';
DELETE FROM schema_migrations WHERE version='014_management.sql';
