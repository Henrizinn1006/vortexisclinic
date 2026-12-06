-- Vortexis Medical (consultórios e clínicas médicas). Tabelas próprias md_*, isoladas por tenant_id e chaves compostas, aditivas e reversíveis (docs/medical/ROLLBACK.sql).
-- Dinheiro em DECIMAL(12,2), datas e horas em UTC. Conteúdo clínico (histórico, consultas, alergias, medicamentos, sinais vitais, exames, documentos, adendos, endereço) fica cifrado.
-- Nomes do prompt: medical_patients=md_patients, medical_encounters=md_encounters, medical_record_versions=md_revisions, medical_allergies=md_allergies, medical_medications=md_medications,
-- medical_vitals=md_vitals, medical_exam_orders=md_exam_orders, medical_exam_results=md_exam_results, medical_documents=md_documents, medical_attachments=md_attachments, medical_audit_events=audit_logs (md.*). Não use ponto e vírgula em comentários.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('medical','Vortexis Medical','Agenda, recepção, prontuário com consultas SOAP, alergias, medicamentos, sinais vitais, exames, documentos médicos, portal do paciente e financeiro com convênios para consultórios e clínicas médicas.','medical/','vortexis-medical/',0);

CREATE TABLE IF NOT EXISTS md_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', specialty VARCHAR(120) NOT NULL DEFAULT '', crm VARCHAR(20) NOT NULL DEFAULT '', crm_uf CHAR(2) NOT NULL DEFAULT '', rqe VARCHAR(40) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, invited_until DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX md_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','doctor','reception','finance','auditor')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, location VARCHAR(160) NOT NULL DEFAULT '', description VARCHAR(500) NOT NULL DEFAULT '', loanable TINYINT(1) NOT NULL DEFAULT 0,
 availability VARCHAR(20) NOT NULL DEFAULT 'available', hygiene_rule VARCHAR(300) NOT NULL DEFAULT '', last_hygiene_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES md_units(tenant_id,id),
 CHECK(kind IN ('room','equipment')), CHECK(capacity BETWEEN 1 AND 50), CHECK(availability IN ('available','maintenance','hygiene','unavailable'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 0,
 equipment_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES md_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_service_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,service_id,professional_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_insurers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, registry VARCHAR(20) NOT NULL DEFAULT '', payment_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(payment_days<=365)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', referral VARCHAR(300) NOT NULL DEFAULT '',
 emergency_contact VARCHAR(250) NOT NULL DEFAULT '', social_name VARCHAR(160) NOT NULL DEFAULT '', accessibility_needs VARCHAR(500) NOT NULL DEFAULT '', encrypted_address TEXT NULL, insurer_id BIGINT UNSIGNED NULL, insurer_card VARCHAR(40) NOT NULL DEFAULT '', merged_into_id BIGINT UNSIGNED NULL,
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES md_insurers(tenant_id,id), FOREIGN KEY(tenant_id,merged_into_id) REFERENCES md_patients(tenant_id,id), INDEX(tenant_id,cpf), INDEX(tenant_id,birth_date),
 CHECK(status IN ('active','archived','merged')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_guardians (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', cpf VARCHAR(14) NOT NULL DEFAULT '', notes VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_patient_guardians (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, guardian_id BIGINT UNSIGNED NOT NULL,
 relation VARCHAR(60) NOT NULL DEFAULT '', is_legal TINYINT(1) NOT NULL DEFAULT 0, is_financial TINYINT(1) NOT NULL DEFAULT 0, is_caregiver TINYINT(1) NOT NULL DEFAULT 0,
 scope_json VARCHAR(300) NOT NULL DEFAULT '[]', valid_from DATE NOT NULL, valid_until DATE NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, revoke_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id), INDEX(tenant_id,guardian_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,guardian_id) REFERENCES md_guardians(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(is_legal=1 OR is_financial=1 OR is_caregiver=1), CHECK(valid_until IS NULL OR valid_until>=valid_from)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,kind),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','image_use','portal','external_sharing','telehealth'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_patient_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL,
 canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES md_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, is_return TINYINT(1) NOT NULL DEFAULT 0, arrived_at DATETIME NULL, mode VARCHAR(20) NOT NULL DEFAULT 'presencial', meeting_url VARCHAR(500) NOT NULL DEFAULT '', location VARCHAR(160) NOT NULL DEFAULT '',
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,patient_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES md_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES md_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES md_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(mode IN ('presencial','online')), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','waiting','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_package_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, reason_code VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,patient_package_id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES md_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1)), CHECK(reason_code IN ('completed','no_show','late_cancel','reopen','manual'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','attendance','certificate','referral','report','prescription'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES md_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 portal_released_at DATETIME NULL, accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, finalized_at DATETIME NULL, content_hash CHAR(64) NULL, professional_json VARCHAR(500) NOT NULL DEFAULT '', void_reason VARCHAR(300) NOT NULL DEFAULT '', author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES md_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','attendance','certificate','referral','report','prescription')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, insurer_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,patient_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES md_patient_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,insurer_id) REFERENCES md_insurers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key VARCHAR(80) NOT NULL, source VARCHAR(20) NOT NULL DEFAULT 'manual',
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES md_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','convenio','outro'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES md_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES md_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES md_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_care_team (
 tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, added_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,patient_id,professional_id), INDEX(tenant_id,professional_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), FOREIGN KEY(added_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'history', specialty VARCHAR(120) NOT NULL DEFAULT '', age_band VARCHAR(20) NOT NULL DEFAULT 'todas', active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('history','encounter'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES md_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, template_version_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL, recorded_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,recorded_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES md_anamnesis_template_versions(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id),
 CHECK(kind IN ('history','note')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,entity,entity_id,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(entity IN ('record','encounter','exam_order','exam_result','allergy','medication','vital'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_portal_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL,
 holder VARCHAR(20) NOT NULL DEFAULT 'patient', guardian_id BIGINT UNSIGNED NULL, password_hash VARCHAR(255) NULL, invite_hash CHAR(64) NULL, invite_expires_at DATETIME NULL, status VARCHAR(20) NOT NULL DEFAULT 'invited',
 failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,patient_id,email), UNIQUE(invite_hash), INDEX(email), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,guardian_id) REFERENCES md_guardians(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('invited','active','revoked')), CHECK(holder IN ('patient','guardian')), CHECK(holder='patient' OR guardian_id IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_holidays (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, holiday_on DATE NOT NULL, name VARCHAR(120) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,holiday_on),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES md_units(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_waitlist (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NULL, preference VARCHAR(300) NOT NULL DEFAULT '', priority VARCHAR(10) NOT NULL DEFAULT 'normal', status VARCHAR(20) NOT NULL DEFAULT 'waiting',
 appointment_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, closed_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,created_at),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES md_services(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(priority IN ('low','normal','high')), CHECK(status IN ('waiting','scheduled','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL,
 encrypted_payload TEXT NOT NULL, author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,entity,entity_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(author_id) REFERENCES users(id),
 CHECK(entity IN ('record','encounter','exam_result'))
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS md_exports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, recipient VARCHAR(200) NOT NULL, recipient_kind VARCHAR(20) NOT NULL DEFAULT 'other', purpose VARCHAR(300) NOT NULL,
 sections VARCHAR(300) NOT NULL, period_from DATE NOT NULL, period_to DATE NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(recipient_kind IN ('patient','guardian','professional','insurer','other'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_resource_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,created_at),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES md_resources(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('maintenance','hygiene','incident','unavailable','available'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS md_reservations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, quantity TINYINT UNSIGNED NOT NULL DEFAULT 1, status VARCHAR(20) NOT NULL DEFAULT 'reserved',
 returned_at DATETIME NULL, return_note VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,start_at,end_at), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES md_resources(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(quantity BETWEEN 1 AND 50), CHECK(status IN ('reserved','returned','canceled'))
) ENGINE=InnoDB;

-- Consulta (encontro clínico): SOAP e hipóteses ficam cifrados. Rascunho -> finalizado. Depois de finalizado só adendo.
CREATE TABLE IF NOT EXISTS md_encounters (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, template_version_id BIGINT UNSIGNED NULL, started_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL, content_hash CHAR(64) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), INDEX(tenant_id,patient_id,started_at), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES md_anamnesis_template_versions(tenant_id,id),
 CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
-- Alergias, medicamentos em uso e sinais vitais: conteúdo cifrado, com autor, data, origem e versão. Inativar exige motivo, nada é apagado.
CREATE TABLE IF NOT EXISTS md_allergies (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
 encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), CHECK(status IN ('active','inactive'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS md_medications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
 encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), CHECK(status IN ('active','stopped'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS md_vitals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL, measured_at DATETIME NOT NULL,
 encrypted_payload TEXT NOT NULL, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, error_at DATETIME NULL, error_reason VARCHAR(300) NOT NULL DEFAULT '',
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,measured_at), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES md_encounters(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- Catálogo de códigos diagnósticos importado pela clínica (licença e versão declaradas). Sem inferência automática.
CREATE TABLE IF NOT EXISTS md_code_catalogs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, version VARCHAR(40) NOT NULL, license_note VARCHAR(500) NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1, imported_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(imported_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS md_codes (
 tenant_id BIGINT UNSIGNED NOT NULL, catalog_id BIGINT UNSIGNED NOT NULL, code VARCHAR(20) NOT NULL, description VARCHAR(300) NOT NULL,
 PRIMARY KEY(tenant_id,catalog_id,code), INDEX(tenant_id,catalog_id,description(60)), FOREIGN KEY(tenant_id,catalog_id) REFERENCES md_code_catalogs(tenant_id,id)
) ENGINE=InnoDB;
-- Exames: pedido e resultado informado (cifrados). A interpretação médica é separada do resultado do laboratório.
CREATE TABLE IF NOT EXISTS md_exam_orders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL,
 requested_on DATE NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'requested', encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, cancel_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,requested_on), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES md_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES md_encounters(tenant_id,id),
 CHECK(status IN ('requested','collected','resulted','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS md_exam_results (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NULL, reported_on DATE NOT NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, encrypted_interpretation TEXT NULL, interpreted_by BIGINT UNSIGNED NULL, interpreted_at DATETIME NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, finalized_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,reported_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,order_id) REFERENCES md_exam_orders(tenant_id,id),
 FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(interpreted_by) REFERENCES users(id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
-- Guias de convênio: registro administrativo. Não há transmissão à operadora (TISS) nem simulação de envio.
CREATE TABLE IF NOT EXISTS md_insurance_guides (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, insurer_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 receivable_id BIGINT UNSIGNED NULL, kind VARCHAR(20) NOT NULL DEFAULT 'consulta', number VARCHAR(40) NOT NULL DEFAULT '', authorization_code VARCHAR(40) NOT NULL DEFAULT '', amount DECIMAL(12,2) NOT NULL,
 paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0, status VARCHAR(20) NOT NULL DEFAULT 'open', sent_on DATE NULL, closed_on DATE NULL, denial_reason VARCHAR(300) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '',
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,insurer_id,status), UNIQUE(tenant_id,appointment_id), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES md_insurers(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(tenant_id,receivable_id) REFERENCES md_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(kind IN ('consulta','sadt','honorario','outro')), CHECK(status IN ('open','sent','paid','partial','denied','canceled')), CHECK(amount>=0), CHECK(paid_amount>=0)
) ENGINE=InnoDB;
-- Pedidos de retorno feitos pelo portal (a recepção agenda, nada é marcado automaticamente).
CREATE TABLE IF NOT EXISTS md_return_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, portal_account_id BIGINT UNSIGNED NOT NULL, preference VARCHAR(300) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'open', appointment_id BIGINT UNSIGNED NULL, handled_by BIGINT UNSIGNED NULL, handled_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,portal_account_id) REFERENCES md_portal_accounts(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES md_appointments(tenant_id,id), FOREIGN KEY(handled_by) REFERENCES users(id), CHECK(status IN ('open','scheduled','declined'))
) ENGINE=InnoDB;
-- Fusão autorizada de cadastros duplicados: nada é apagado, o cadastro de origem fica como merged e aponta para o destino.
CREATE TABLE IF NOT EXISTS md_patient_merges (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, source_id BIGINT UNSIGNED NOT NULL, target_id BIGINT UNSIGNED NOT NULL, reason VARCHAR(300) NOT NULL,
 moved_json TEXT NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,source_id),
 FOREIGN KEY(tenant_id,source_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,target_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Segundo fator (TOTP) do Medical, por pessoa. Segredo cifrado. Exigido para médicos, gestores e auditores antes de dados clínicos ou administrativos sensíveis.
CREATE TABLE IF NOT EXISTS md_mfa (
 user_id BIGINT UNSIGNED PRIMARY KEY, encrypted_secret VARCHAR(300) NOT NULL, confirmed_at DATETIME NULL, last_step BIGINT UNSIGNED NOT NULL DEFAULT 0, recovery_json TEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Webhooks de pagamento de cobranças de pacientes: idempotentes pelo id do evento (diferente da assinatura SaaS).
CREATE TABLE IF NOT EXISTS md_webhook_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(30) NOT NULL, event_id VARCHAR(120) NOT NULL, kind VARCHAR(40) NOT NULL,
 receivable_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, occurred_at DATETIME NOT NULL, payload_hash CHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, detail VARCHAR(300) NOT NULL DEFAULT '',
 received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,provider,event_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(status IN ('processed','ignored','rejected'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS md_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL, exam_order_id BIGINT UNSIGNED NULL,
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, purpose VARCHAR(300) NOT NULL DEFAULT '', origin VARCHAR(160) NOT NULL DEFAULT '', taken_on DATE NOT NULL,
 mime VARCHAR(40) NOT NULL, byte_size INT UNSIGNED NOT NULL, storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, portal_released_at DATETIME NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL,
 UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,patient_id,taken_on), 
 FOREIGN KEY(tenant_id,patient_id) REFERENCES md_patients(tenant_id,id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES md_encounters(tenant_id,id), FOREIGN KEY(tenant_id,exam_order_id) REFERENCES md_exam_orders(tenant_id,id),
 FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(category IN ('exam','report','image','referral','document','other')),
 CHECK(mime IN ('image/jpeg','image/png','application/pdf'))
) ENGINE=InnoDB;
