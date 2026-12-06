-- ROLLBACK do Vortexis Speech (migration 012). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Speech (pacientes, responsáveis, prontuários, avaliações, planos, sessões, atividades, mídias, portal, agenda e financeiro do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores do núcleo (release/speech-*/previous) e remova a pasta var/clinic/sp-files.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS sp_activities, sp_addenda, sp_alert_dismissals, sp_anamnesis_template_versions, sp_anamnesis_templates, sp_appointment_events, sp_appointments, sp_assessments, sp_assignment_adherence, sp_assignments, sp_attachments, sp_care_plans, sp_care_team, sp_commission_rules, sp_commissions, sp_consents, sp_document_template_versions, sp_document_templates, sp_documents, sp_episodes, sp_expenses, sp_exports, sp_goals, sp_guardians, sp_holidays, sp_instruments, sp_memberships, sp_package_plans, sp_package_sessions, sp_patient_guardians, sp_patient_packages, sp_patients, sp_payments, sp_portal_accounts, sp_receivables, sp_records, sp_resources, sp_revisions, sp_service_professionals, sp_services, sp_sessions, sp_settings, sp_suppliers, sp_units, sp_waitlist, sp_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Speech continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='speech';
UPDATE managed_systems SET visible=0 WHERE slug='speech';
DELETE FROM schema_migrations WHERE version='012_speech.sql';
