-- ROLLBACK do Vortexis Physio (migration 009). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Physio (pacientes, prontuários, anexos registrados, agenda e financeiro do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores do núcleo (Auth.php, Core.php etc.) e remova a pasta var/clinic/ph-files.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS ph_alert_dismissals, ph_commissions, ph_commission_rules, ph_expenses, ph_payments, ph_receivables, ph_documents, ph_document_template_versions, ph_document_templates, ph_attachments, ph_home_program_adherence, ph_home_programs, ph_exercises, ph_session_revisions, ph_sessions, ph_package_sessions, ph_appointment_events, ph_appointments, ph_authorizations, ph_patient_packages, ph_package_plans, ph_assessment_revisions, ph_plan_versions, ph_treatment_plans, ph_assessments, ph_assessment_template_versions, ph_assessment_templates, ph_consents, ph_patients, ph_modality_professionals, ph_modalities, ph_suppliers, ph_insurers, ph_work_hours, ph_resources, ph_units, ph_settings, ph_memberships;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Physio continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='physio';
DELETE FROM managed_systems WHERE slug='physio';
DELETE FROM schema_migrations WHERE version='009_physio.sql';
