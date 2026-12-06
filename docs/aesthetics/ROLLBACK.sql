-- ROLLBACK do Vortexis Aesthetics (migrations 008 e 007). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Aesthetics (clientes, fichas, fotos registradas, financeiro e estoque do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: remova as linhas 007_products.sql e 008_aesthetics.sql de schema_migrations e as pastas var/clinic/ae-photos.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS ae_alert_dismissals, ae_commissions, ae_commission_rules, ae_expenses, ae_payments, ae_receivables, ae_documents, ae_document_template_versions, ae_document_templates, ae_photos, ae_consents, ae_encounter_products, ae_stock_movements, ae_encounter_revisions, ae_encounters, ae_anamnesis_responses, ae_anamnesis_template_versions, ae_anamnesis_templates, ae_package_sessions, ae_appointment_events, ae_appointments, ae_client_packages, ae_package_plans, ae_client_health, ae_clients, ae_procedure_supplies, ae_procedure_professionals, ae_procedures, ae_inventory_lots, ae_inventory_items, ae_suppliers, ae_work_hours, ae_rooms, ae_settings, ae_memberships;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Aesthetics continuam em tenants/billing: desative-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='aesthetics';
DELETE FROM managed_systems WHERE slug='aesthetics';
-- Opcional (somente se nenhuma conta Aesthetics existir): reverter 007.
-- ALTER TABLE billing_tokens DROP INDEX billing_tokens_product, DROP COLUMN product;
-- ALTER TABLE tenants DROP INDEX tenants_product, DROP COLUMN product;
-- UPDATE managed_systems SET name='Sistema para Terapeutas' WHERE slug='clinic';
DELETE FROM schema_migrations WHERE version='008_aesthetics.sql';
