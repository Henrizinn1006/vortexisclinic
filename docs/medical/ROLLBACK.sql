-- ROLLBACK do Vortexis Medical (migration 015). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Medical (pacientes, agenda, prontuários, consultas, exames, documentos, financeiro, convênios, segundo fator).
-- Prontuário tem prazo legal de guarda: antes de apagar, exporte e guarde o backup cifrado pelo prazo exigido.
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores (release/medical-*/previous) e, se o Management tiver vínculos com o Medical, revogue-os.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS md_addenda, md_alert_dismissals, md_allergies, md_anamnesis_templates, md_anamnesis_template_versions, md_appointments, md_appointment_events, md_attachments, md_care_team, md_codes, md_code_catalogs, md_commissions, md_commission_rules, md_consents, md_documents, md_document_templates, md_document_template_versions, md_encounters, md_exam_orders, md_exam_results, md_expenses, md_exports, md_guardians, md_holidays, md_insurance_guides, md_insurers, md_medications, md_memberships, md_mfa, md_package_plans, md_package_sessions, md_patients, md_patient_guardians, md_patient_merges, md_patient_packages, md_payments, md_portal_accounts, md_receivables, md_records, md_reservations, md_resources, md_resource_events, md_return_requests, md_revisions, md_services, md_service_professionals, md_settings, md_suppliers, md_units, md_vitals, md_waitlist, md_webhook_events, md_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Medical continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='medical';
UPDATE managed_systems SET visible=0 WHERE slug='medical';
UPDATE mg_product_links SET revoked_at=UTC_TIMESTAMP() WHERE product='medical' AND revoked_at IS NULL;
DELETE FROM schema_migrations WHERE version='015_medical.sql';
