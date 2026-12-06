-- ROLLBACK do Vortexis Nutrition (migration 010). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Nutrition (pacientes, prontuários, avaliações, planos alimentares, alimentos, portal, agenda e financeiro do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores do núcleo (Auth.php, Core.php, Billing.php, Admin.php etc.) e remova a pasta var/clinic/nu-files.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS nu_alert_dismissals, nu_anamnesis_templates, nu_anamnesis_template_versions, nu_appointments, nu_appointment_events, nu_assessments, nu_attachments, nu_care_team, nu_commissions, nu_commission_rules, nu_consents, nu_documents, nu_document_templates, nu_document_template_versions, nu_expenses, nu_foods, nu_food_portions, nu_food_records, nu_goals, nu_lab_results, nu_meal_plans, nu_meal_plan_versions, nu_memberships, nu_package_plans, nu_package_sessions, nu_patients, nu_patient_packages, nu_payments, nu_portal_accounts, nu_portal_entries, nu_receivables, nu_recipes, nu_recipe_items, nu_records, nu_resources, nu_revisions, nu_services, nu_service_professionals, nu_settings, nu_suppliers, nu_units, nu_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Nutrition continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='nutrition';
DELETE FROM managed_systems WHERE slug='nutrition';
DELETE FROM schema_migrations WHERE version='010_nutrition.sql';
