-- ROLLBACK do Vortexis Vet (migration 016). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Vet (64 tabelas): tutores, animais, vínculos, agenda, prontuários, atendimentos, vacinas, exames, documentos, estoque, orçamentos, internação, financeiro e segundo fator.
-- Prontuário veterinário tem prazo de guarda: antes de apagar, exporte e guarde o backup cifrado pelo prazo exigido.
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: remova o cron scripts/vet-cron.php, restaure os arquivos anteriores (release/vet-*/previous) e, se o Management tiver vínculos com o Vet, revogue-os.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS vt_addenda, vt_admission_entries, vt_admissions, vt_alert_dismissals, vt_allergies, vt_anamnesis_template_versions, vt_anamnesis_templates, vt_animal_merges, vt_animal_packages, vt_animal_tutors, vt_animals, vt_appointment_events, vt_appointments, vt_attachments, vt_care_team, vt_code_catalogs, vt_codes, vt_commission_rules, vt_commissions, vt_consents, vt_document_template_versions, vt_document_templates, vt_documents, vt_encounters, vt_exam_orders, vt_exam_results, vt_expenses, vt_exports, vt_holidays, vt_lots, vt_medications, vt_memberships, vt_mfa, vt_package_plans, vt_package_sessions, vt_payments, vt_portal_accounts, vt_preventive_events, vt_products, vt_quote_items, vt_quote_revisions, vt_quotes, vt_receivables, vt_records, vt_reminders, vt_reservations, vt_resource_events, vt_resources, vt_return_requests, vt_revisions, vt_service_professionals, vt_services, vt_settings, vt_species, vt_stock_movements, vt_suppliers, vt_tutors, vt_unit_prices, vt_units, vt_vitals, vt_waitlist, vt_webhook_events, vt_weights, vt_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Vet continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='vet';
UPDATE managed_systems SET visible=0 WHERE slug='vet';
UPDATE mg_product_links SET revoked_at=UTC_TIMESTAMP() WHERE product='vet' AND revoked_at IS NULL;
DELETE FROM schema_migrations WHERE version='016_vet.sql';
