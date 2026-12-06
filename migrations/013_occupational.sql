-- Vortexis Occupational (terapia ocupacional). Tabelas próprias com prefixo oc_, isoladas por tenant_id e chaves compostas.
-- Dinheiro em DECIMAL(12,2), datas e horas em UTC. Conteúdo clínico (perfil ocupacional, avaliações, metas, sessões, episódios, adendos, adaptações, adesão relatada, endereço do paciente e documentos) fica cifrado em encrypted_payload. Não use ponto e vírgula em comentários.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('occupational','Vortexis Occupational','Pacientes e responsáveis, agenda com visitas, perfil ocupacional, avaliações de AVD, AIVD e participação, metas com níveis de apoio, sessões, atividades, recursos e empréstimos, adaptações, documentos, pacotes e financeiro para terapeutas ocupacionais.','occupational/','vortexis-occupational/',0);
CREATE TABLE IF NOT EXISTS oc_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', specialty VARCHAR(120) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX oc_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','reception','professional','finance')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, location VARCHAR(160) NOT NULL DEFAULT '', description VARCHAR(500) NOT NULL DEFAULT '', loanable TINYINT(1) NOT NULL DEFAULT 0,
 availability VARCHAR(20) NOT NULL DEFAULT 'available', hygiene_rule VARCHAR(300) NOT NULL DEFAULT '', last_hygiene_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES oc_units(tenant_id,id),
 CHECK(kind IN ('room','equipment','material','assistive')), CHECK(capacity BETWEEN 1 AND 50), CHECK(availability IN ('available','maintenance','hygiene','unavailable'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 0,
 equipment_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES oc_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_service_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,service_id,professional_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', referral VARCHAR(300) NOT NULL DEFAULT '',
 emergency_contact VARCHAR(250) NOT NULL DEFAULT '', context VARCHAR(20) NOT NULL DEFAULT '', accessibility_needs VARCHAR(500) NOT NULL DEFAULT '', encrypted_address TEXT NULL, insurer_name VARCHAR(160) NOT NULL DEFAULT '',
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum')), CHECK(context IN ('','clinico','domiciliar','escolar','laboral','comunitario'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_guardians (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', cpf VARCHAR(14) NOT NULL DEFAULT '', notes VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_patient_guardians (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, guardian_id BIGINT UNSIGNED NOT NULL,
 relation VARCHAR(60) NOT NULL DEFAULT '', is_legal TINYINT(1) NOT NULL DEFAULT 0, is_financial TINYINT(1) NOT NULL DEFAULT 0, is_caregiver TINYINT(1) NOT NULL DEFAULT 0,
 scope_json VARCHAR(300) NOT NULL DEFAULT '[]', valid_from DATE NOT NULL, valid_until DATE NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, revoke_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id), INDEX(tenant_id,guardian_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,guardian_id) REFERENCES oc_guardians(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(is_legal=1 OR is_financial=1 OR is_caregiver=1), CHECK(valid_until IS NULL OR valid_until>=valid_from)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,kind),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','recording','image_use','environment_images','portal','telehealth','home_visit','school_visit','external_sharing'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_patient_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL,
 canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES oc_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, episode_id BIGINT UNSIGNED NULL, mode VARCHAR(20) NOT NULL DEFAULT 'presencial', meeting_url VARCHAR(500) NOT NULL DEFAULT '', location VARCHAR(160) NOT NULL DEFAULT '',
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,patient_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES oc_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES oc_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES oc_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(mode IN ('presencial','online','domiciliar','escolar','comunitario')), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_package_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, reason_code VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,patient_package_id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES oc_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1)), CHECK(reason_code IN ('completed','no_show','late_cancel','reopen','manual'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','declaration','referral','report'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES oc_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 portal_released_at DATETIME NULL, accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES oc_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','declaration','referral','report')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,patient_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES oc_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key CHAR(36) NOT NULL,
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES oc_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','convenio','outro'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES oc_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES oc_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES oc_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_care_team (
 tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, added_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,patient_id,professional_id), INDEX(tenant_id,professional_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(added_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, context VARCHAR(30) NOT NULL DEFAULT 'geral', age_band VARCHAR(20) NOT NULL DEFAULT 'todas', active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES oc_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, template_version_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL, recorded_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,recorded_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES oc_anamnesis_template_versions(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id),
 CHECK(kind IN ('anamnesis','note')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,entity,entity_id,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(entity IN ('record','assessment','session','plan','episode','adaptation'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_portal_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL,
 holder VARCHAR(20) NOT NULL DEFAULT 'patient', guardian_id BIGINT UNSIGNED NULL, password_hash VARCHAR(255) NULL, invite_hash CHAR(64) NULL, invite_expires_at DATETIME NULL, status VARCHAR(20) NOT NULL DEFAULT 'invited',
 failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,patient_id,email), UNIQUE(invite_hash), INDEX(email), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,guardian_id) REFERENCES oc_guardians(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('invited','active','revoked')), CHECK(holder IN ('patient','guardian')), CHECK(holder='patient' OR guardian_id IS NOT NULL)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_holidays (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, holiday_on DATE NOT NULL, name VARCHAR(120) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,holiday_on),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES oc_units(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_waitlist (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NULL, preference VARCHAR(300) NOT NULL DEFAULT '', priority VARCHAR(10) NOT NULL DEFAULT 'normal', status VARCHAR(20) NOT NULL DEFAULT 'waiting',
 appointment_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, closed_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,created_at),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES oc_services(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(priority IN ('low','normal','high')), CHECK(status IN ('waiting','scheduled','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_episodes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 area VARCHAR(30) NOT NULL, started_on DATE NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', closed_on DATE NULL, encrypted_payload MEDIUMTEXT NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 CHECK(status IN ('active','paused','discharged','abandoned','referred'))
) ENGINE=InnoDB;
ALTER TABLE oc_appointments ADD CONSTRAINT oc_appointments_episode FOREIGN KEY(tenant_id,episode_id) REFERENCES oc_episodes(tenant_id,id);
CREATE TABLE IF NOT EXISTS oc_instruments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, domain VARCHAR(30) NOT NULL, version_label VARCHAR(40) NOT NULL DEFAULT '',
 reference VARCHAR(500) NOT NULL DEFAULT '', license_note VARCHAR(500) NOT NULL DEFAULT '', fields_json TEXT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name,version_label), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_assessments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 episode_id BIGINT UNSIGNED NULL, domain VARCHAR(30) NOT NULL, context VARCHAR(20) NOT NULL DEFAULT 'clinico', instrument_id BIGINT UNSIGNED NULL, assessed_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,assessed_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,episode_id) REFERENCES oc_episodes(tenant_id,id),
 FOREIGN KEY(tenant_id,instrument_id) REFERENCES oc_instruments(tenant_id,id), CHECK(status IN ('draft','final')), CHECK(context IN ('clinico','domiciliar','escolar','laboral','comunitario'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_care_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 episode_id BIGINT UNSIGNED NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', review_on DATE NULL, encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,episode_id) REFERENCES oc_episodes(tenant_id,id),
 CHECK(status IN ('draft','active','closed'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_goals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, parent_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, domain VARCHAR(30) NOT NULL, context VARCHAR(20) NOT NULL DEFAULT 'clinico', priority TINYINT UNSIGNED NOT NULL DEFAULT 2, status VARCHAR(20) NOT NULL DEFAULT 'active', review_on DATE NULL, due_on DATE NULL, sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,plan_id), FOREIGN KEY(tenant_id,plan_id) REFERENCES oc_care_plans(tenant_id,id), FOREIGN KEY(tenant_id,parent_id) REFERENCES oc_goals(tenant_id,id),
 CHECK(kind IN ('general','specific')), CHECK(status IN ('active','achieved','partial','not_achieved','suspended')), CHECK(priority BETWEEN 1 AND 3), CHECK(context IN ('clinico','domiciliar','escolar','laboral','comunitario'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, plan_id BIGINT UNSIGNED NULL, held_on DATE NOT NULL, attendance VARCHAR(20) NOT NULL DEFAULT 'present', duration_minutes SMALLINT UNSIGNED NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), INDEX(tenant_id,patient_id,held_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES oc_care_plans(tenant_id,id),
 CHECK(status IN ('draft','final')), CHECK(attendance IN ('present','late','absent','remote'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL,
 encrypted_payload TEXT NOT NULL, author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,entity,entity_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(author_id) REFERENCES users(id),
 CHECK(entity IN ('record','assessment','session'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_activities (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, title VARCHAR(160) NOT NULL, purpose VARCHAR(500) NOT NULL DEFAULT '', category VARCHAR(40) NOT NULL DEFAULT '', context VARCHAR(20) NOT NULL DEFAULT '',
 materials TEXT NOT NULL, instructions MEDIUMTEXT NOT NULL, adaptations TEXT NOT NULL, supervision VARCHAR(300) NOT NULL DEFAULT '', safety TEXT NOT NULL, age_range VARCHAR(40) NOT NULL DEFAULT '', tags VARCHAR(300) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,title), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NULL, session_id BIGINT UNSIGNED NULL, activity_id BIGINT UNSIGNED NULL,
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, purpose VARCHAR(300) NOT NULL DEFAULT '', origin VARCHAR(160) NOT NULL DEFAULT '', taken_on DATE NOT NULL,
 mime VARCHAR(40) NOT NULL, byte_size INT UNSIGNED NOT NULL, storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, portal_released_at DATETIME NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL,
 UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,patient_id,taken_on), INDEX(tenant_id,activity_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,session_id) REFERENCES oc_sessions(tenant_id,id), FOREIGN KEY(tenant_id,activity_id) REFERENCES oc_activities(tenant_id,id),
 FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(patient_id IS NOT NULL OR activity_id IS NOT NULL), CHECK(category IN ('exam','video','image','environment','referral','material','other')),
 CHECK(mime IN ('image/jpeg','image/png','application/pdf','video/mp4','video/webm'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_assignments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, activity_id BIGINT UNSIGNED NOT NULL,
 goal_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, frequency VARCHAR(160) NOT NULL, duration_minutes SMALLINT UNSIGNED NULL, starts_on DATE NOT NULL, due_on DATE NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', portal_visible TINYINT(1) NOT NULL DEFAULT 0, encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,activity_id) REFERENCES oc_activities(tenant_id,id),
 FOREIGN KEY(tenant_id,goal_id) REFERENCES oc_goals(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 CHECK(status IN ('active','completed','canceled')), CHECK(due_on IS NULL OR due_on>=starts_on)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_assignment_adherence (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, assignment_id BIGINT UNSIGNED NOT NULL, entry_on DATE NOT NULL,
 done VARCHAR(10) NOT NULL, source VARCHAR(20) NOT NULL, author_id BIGINT UNSIGNED NULL, portal_account_id BIGINT UNSIGNED NULL, encrypted_note TEXT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,assignment_id,entry_on,source),
 FOREIGN KEY(tenant_id,assignment_id) REFERENCES oc_assignments(tenant_id,id), FOREIGN KEY(author_id) REFERENCES users(id),
 FOREIGN KEY(tenant_id,portal_account_id) REFERENCES oc_portal_accounts(tenant_id,id),
 CHECK(done IN ('full','partial','none')), CHECK(source IN ('professional','portal')), CHECK(author_id IS NOT NULL OR portal_account_id IS NOT NULL)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_exports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, recipient VARCHAR(200) NOT NULL, recipient_kind VARCHAR(20) NOT NULL DEFAULT 'other', purpose VARCHAR(300) NOT NULL,
 sections VARCHAR(300) NOT NULL, period_from DATE NOT NULL, period_to DATE NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(recipient_kind IN ('patient','guardian','school','external_team','other'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_resource_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,created_at),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES oc_resources(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('maintenance','hygiene','incident','unavailable','available','loan','return'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_reservations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, quantity TINYINT UNSIGNED NOT NULL DEFAULT 1, status VARCHAR(20) NOT NULL DEFAULT 'reserved',
 returned_at DATETIME NULL, return_note VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,start_at,end_at), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES oc_resources(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES oc_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(quantity BETWEEN 1 AND 50), CHECK(status IN ('reserved','returned','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_loans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL,
 quantity TINYINT UNSIGNED NOT NULL DEFAULT 1, loaned_on DATE NOT NULL, due_on DATE NOT NULL, returned_on DATE NULL, condition_out VARCHAR(300) NOT NULL DEFAULT '',
 condition_in VARCHAR(300) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'open', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,status), INDEX(tenant_id,patient_id),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES oc_resources(tenant_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(due_on>=loaned_on), CHECK(returned_on IS NULL OR returned_on>=loaned_on), CHECK(quantity BETWEEN 1 AND 50), CHECK(status IN ('open','returned','lost'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS oc_adaptations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 episode_id BIGINT UNSIGNED NULL, resource_id BIGINT UNSIGNED NULL, context VARCHAR(20) NOT NULL, responsible VARCHAR(160) NOT NULL, due_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'planned',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES oc_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES oc_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,episode_id) REFERENCES oc_episodes(tenant_id,id), FOREIGN KEY(tenant_id,resource_id) REFERENCES oc_resources(tenant_id,id),
 CHECK(context IN ('clinico','domiciliar','escolar','laboral','comunitario')), CHECK(status IN ('planned','in_progress','done','discarded'))
) ENGINE=InnoDB;
