-- ROLLBACK do Vortexis Dental (migration 011). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Dental (pacientes, prontuários, odontogramas, planos, orçamentos, estoque, convênios, portal, agenda e financeiro do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores do núcleo (release/dental-*/previous) e remova a pasta var/clinic/dt-files.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS dt_alert_dismissals, dt_anamnesis_template_versions, dt_anamnesis_templates, dt_appointment_events, dt_appointments, dt_attachments, dt_care_team, dt_chart_addenda, dt_chart_versions, dt_commission_rules, dt_commissions, dt_consents, dt_document_template_versions, dt_document_templates, dt_documents, dt_expenses, dt_insurance_authorizations, dt_insurers, dt_inventory_items, dt_lots, dt_memberships, dt_ortho_events, dt_patients, dt_payments, dt_plan_items, dt_plan_versions, dt_portal_accounts, dt_procedure_professionals, dt_procedures, dt_quote_items, dt_quotes, dt_receivables, dt_records, dt_resources, dt_revisions, dt_settings, dt_stock_movements, dt_suppliers, dt_treatment_plans, dt_units, dt_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Dental continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='dental';
UPDATE managed_systems SET visible=0 WHERE slug='dental';
DELETE FROM schema_migrations WHERE version='011_dental.sql';
