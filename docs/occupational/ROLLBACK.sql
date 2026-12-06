-- ROLLBACK do Vortexis Occupational (migration 013). NÃO execute em produção sem backup cifrado verificado e aprovação.
-- Apaga TODOS os dados do Occupational (pacientes, responsáveis, endereços, perfis ocupacionais, avaliações, planos, sessões, atividades, recursos, empréstimos, adaptações, anexos, portal, agenda e financeiro do produto).
-- Antes: php scripts/backup.php create ... e php scripts/backup.php verify ...
-- Depois: restaure os arquivos anteriores do núcleo (release/occupational-*/previous) e remova a pasta var/clinic/oc-files.
SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS oc_activities, oc_adaptations, oc_addenda, oc_alert_dismissals, oc_anamnesis_template_versions, oc_anamnesis_templates, oc_appointment_events, oc_appointments, oc_assessments, oc_assignment_adherence, oc_assignments, oc_attachments, oc_care_plans, oc_care_team, oc_commission_rules, oc_commissions, oc_consents, oc_document_template_versions, oc_document_templates, oc_documents, oc_episodes, oc_expenses, oc_exports, oc_goals, oc_guardians, oc_holidays, oc_instruments, oc_loans, oc_memberships, oc_package_plans, oc_package_sessions, oc_patient_guardians, oc_patient_packages, oc_patients, oc_payments, oc_portal_accounts, oc_receivables, oc_records, oc_reservations, oc_resource_events, oc_resources, oc_revisions, oc_service_professionals, oc_services, oc_sessions, oc_settings, oc_suppliers, oc_units, oc_waitlist, oc_work_hours;
SET FOREIGN_KEY_CHECKS=1;
-- Contas Occupational continuam em tenants/billing: suspenda-as em vez de apagar (preserva auditoria).
UPDATE tenants SET status='suspended' WHERE product='occupational';
UPDATE managed_systems SET visible=0 WHERE slug='occupational';
DELETE FROM schema_migrations WHERE version='013_occupational.sql';
