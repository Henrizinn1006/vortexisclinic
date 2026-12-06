-- Vortexis Nutrition. Tabelas próprias com prefixo nu_, isoladas por tenant_id e chaves compostas.
-- Dinheiro em DECIMAL(12,2), datas e horas em UTC. Conteúdo clínico fica cifrado em colunas encrypted_payload. Valores nutricionais ausentes ficam NULL (nunca zero presumido). Não use ponto e vírgula em comentários.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('nutrition','Vortexis Nutrition','Pacientes, agenda, prontuário nutricional, avaliações antropométricas, biblioteca de alimentos, planos alimentares, pacotes e financeiro para nutricionistas.','nutrition/','vortexis-nutrition/',0);
CREATE TABLE IF NOT EXISTS nu_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX nu_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','reception','professional','finance')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES nu_units(tenant_id,id),
 CHECK(kind IN ('room','equipment')), CHECK(capacity BETWEEN 1 AND 50)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 0,
 equipment_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES nu_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_service_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,service_id,professional_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES nu_services(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', referral VARCHAR(300) NOT NULL DEFAULT '',
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,kind),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','photo_use','portal','telehealth'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,service_id) REFERENCES nu_services(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_patient_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL,
 canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES nu_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES nu_services(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, mode VARCHAR(20) NOT NULL DEFAULT 'presencial', meeting_url VARCHAR(500) NOT NULL DEFAULT '',
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,patient_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES nu_services(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES nu_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES nu_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES nu_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES nu_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(mode IN ('presencial','online')), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES nu_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_package_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, reason_code VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,patient_package_id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES nu_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES nu_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1)), CHECK(reason_code IN ('completed','no_show','late_cancel','reopen','manual'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, 
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, taken_on DATE NOT NULL, mime VARCHAR(30) NOT NULL, byte_size INT UNSIGNED NOT NULL,
 storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,patient_id,taken_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(category IN ('exam','photo','referral','other')), CHECK(mime IN ('image/jpeg','application/pdf'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','declaration','referral'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES nu_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES nu_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','declaration','referral','report')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,patient_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES nu_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES nu_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key CHAR(36) NOT NULL,
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES nu_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','outro'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES nu_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,service_id) REFERENCES nu_services(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES nu_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES nu_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES nu_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_care_team (
 tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, added_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,patient_id,professional_id), INDEX(tenant_id,professional_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), FOREIGN KEY(added_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES nu_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, template_version_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL, recorded_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,recorded_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES nu_anamnesis_template_versions(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES nu_appointments(tenant_id,id),
 CHECK(kind IN ('anamnesis','consultation','note')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_assessments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 assessed_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,assessed_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_goals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 deadline DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id), CHECK(status IN ('active','achieved','partial','not_achieved','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_lab_results (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, collected_on DATE NOT NULL,
 attachment_id BIGINT UNSIGNED NULL, encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,collected_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,attachment_id) REFERENCES nu_attachments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,entity,entity_id,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(entity IN ('record','assessment','goal','lab'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_portal_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL,
 password_hash VARCHAR(255) NULL, invite_hash CHAR(64) NULL, invite_expires_at DATETIME NULL, status VARCHAR(20) NOT NULL DEFAULT 'invited',
 failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,patient_id), UNIQUE(invite_hash), INDEX(email), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('invited','active','revoked'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_food_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, record_on DATE NOT NULL,
 source VARCHAR(20) NOT NULL, author_id BIGINT UNSIGNED NULL, portal_account_id BIGINT UNSIGNED NULL, encrypted_payload MEDIUMTEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,record_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(tenant_id,portal_account_id) REFERENCES nu_portal_accounts(tenant_id,id),
 CHECK(kind IN ('recall24h','diary','frequency')), CHECK(source IN ('professional','portal')), CHECK(author_id IS NOT NULL OR portal_account_id IS NOT NULL)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_portal_entries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, account_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, entry_on DATE NOT NULL, encrypted_payload TEXT NOT NULL, encrypted_answer TEXT NULL, answered_at DATETIME NULL, answered_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,entry_on), INDEX(tenant_id,kind,answered_at),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id), FOREIGN KEY(tenant_id,account_id) REFERENCES nu_portal_accounts(tenant_id,id), FOREIGN KEY(answered_by) REFERENCES users(id),
 CHECK(kind IN ('water','adherence','question','measure'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_foods (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(200) NOT NULL, food_group VARCHAR(80) NOT NULL DEFAULT '',
 base_unit VARCHAR(2) NOT NULL DEFAULT 'g', base_quantity DECIMAL(10,2) NOT NULL DEFAULT 100, nutrients_json TEXT NOT NULL, allergens VARCHAR(300) NOT NULL DEFAULT '',
 source VARCHAR(200) NOT NULL, source_version VARCHAR(60) NOT NULL DEFAULT '', source_code VARCHAR(60) NOT NULL DEFAULT '', custom TINYINT(1) NOT NULL DEFAULT 1,
 active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,source,source_code,name), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(base_unit IN ('g','ml')), CHECK(base_quantity>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_food_portions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, food_id BIGINT UNSIGNED NOT NULL, label VARCHAR(100) NOT NULL, amount DECIMAL(10,3) NOT NULL,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,food_id,label), FOREIGN KEY(tenant_id,food_id) REFERENCES nu_foods(tenant_id,id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_recipes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(200) NOT NULL, yield_grams DECIMAL(10,2) NOT NULL, portions SMALLINT UNSIGNED NOT NULL,
 instructions TEXT NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(yield_grams>0), CHECK(portions BETWEEN 1 AND 500)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_recipe_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, recipe_id BIGINT UNSIGNED NOT NULL, food_id BIGINT UNSIGNED NOT NULL,
 amount DECIMAL(10,3) NOT NULL, note VARCHAR(160) NOT NULL DEFAULT '', UNIQUE(tenant_id,id), INDEX(tenant_id,recipe_id),
 FOREIGN KEY(tenant_id,recipe_id) REFERENCES nu_recipes(tenant_id,id), FOREIGN KEY(tenant_id,food_id) REFERENCES nu_foods(tenant_id,id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_meal_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL, is_template TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_draft MEDIUMTEXT NOT NULL,
 draft_version INT UNSIGNED NOT NULL DEFAULT 1, published_version INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES nu_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES nu_memberships(tenant_id,user_id),
 CHECK(status IN ('draft','published','archived')), CHECK(is_template=1 OR patient_id IS NOT NULL)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS nu_meal_plan_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_snapshot MEDIUMTEXT NOT NULL, review_note VARCHAR(500) NOT NULL DEFAULT '', published_by BIGINT UNSIGNED NOT NULL, published_at DATETIME NOT NULL,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,plan_id,version), FOREIGN KEY(tenant_id,plan_id) REFERENCES nu_meal_plans(tenant_id,id), FOREIGN KEY(published_by) REFERENCES users(id)
) ENGINE=InnoDB;
