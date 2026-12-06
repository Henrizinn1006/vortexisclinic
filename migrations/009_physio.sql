-- Vortexis Physio. Tabelas próprias com prefixo ph_, isoladas por tenant_id e chaves compostas.
-- Dinheiro em DECIMAL(12,2), datas e horas em UTC. Conteúdo clínico fica cifrado nas colunas encrypted_payload. Não use ponto e vírgula em comentários.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('physio','Vortexis Physio','Pacientes, avaliações, planos terapêuticos, sessões, exercícios, pacotes, convênios e financeiro para fisioterapia e reabilitação.','physio/','vortexis-physio/',0);
CREATE TABLE IF NOT EXISTS ph_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX ph_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','reception','professional','finance')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES ph_units(tenant_id,id),
 CHECK(kind IN ('room','equipment')), CHECK(capacity BETWEEN 1 AND 50)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_insurers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, ans_code VARCHAR(20) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_modalities (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 0,
 equipment_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES ph_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_modality_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, modality_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,modality_id,professional_id),
 FOREIGN KEY(tenant_id,modality_id) REFERENCES ph_modalities(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', referral VARCHAR(300) NOT NULL DEFAULT '', insurer_id BIGINT UNSIGNED NULL, insurance_card VARCHAR(40) NOT NULL DEFAULT '',
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(tenant_id,insurer_id) REFERENCES ph_insurers(tenant_id,id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,kind),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','image_use','home_program_share'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_assessment_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, specialty VARCHAR(40) NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_assessment_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, measures_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES ph_assessment_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_assessments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 template_version_id BIGINT UNSIGNED NULL, kind VARCHAR(20) NOT NULL, specialty VARCHAR(40) NOT NULL DEFAULT '', assessed_on DATE NOT NULL, plan_id BIGINT UNSIGNED NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 finalized_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,assessed_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES ph_assessment_template_versions(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(kind IN ('initial','reassessment','discharge')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_treatment_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 assessment_id BIGINT UNSIGNED NULL, title VARCHAR(160) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', planned_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 reassessment_on DATE NULL, started_on DATE NULL, ended_on DATE NULL, current_version INT UNSIGNED NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status,reassessment_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,assessment_id) REFERENCES ph_assessments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('draft','active','suspended','completed','closed'))
) ENGINE=InnoDB;
ALTER TABLE ph_assessments ADD CONSTRAINT ph_assessments_plan_fk FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_treatment_plans(tenant_id,id);
CREATE TABLE IF NOT EXISTS ph_plan_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 status VARCHAR(20) NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,plan_id,version), FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_treatment_plans(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_assessment_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, assessment_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,assessment_id,version), FOREIGN KEY(tenant_id,assessment_id) REFERENCES ph_assessments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, modality_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,modality_id) REFERENCES ph_modalities(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_patient_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 modality_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL,
 canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,modality_id) REFERENCES ph_modalities(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_authorizations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, insurer_id BIGINT UNSIGNED NOT NULL,
 authorization_number VARCHAR(60) NOT NULL DEFAULT '', guide_number VARCHAR(60) NOT NULL DEFAULT '', authorized_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 valid_from DATE NOT NULL, valid_until DATE NULL, session_value DECIMAL(12,2) NOT NULL DEFAULT 0, billing_status VARCHAR(20) NOT NULL DEFAULT 'pending', billing_note VARCHAR(300) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,billing_status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES ph_insurers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=authorized_sessions), CHECK(status IN ('active','completed','expired','canceled')), CHECK(billing_status IN ('pending','billed','paid','denied','partial'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, modality_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 plan_id BIGINT UNSIGNED NULL, patient_package_id BIGINT UNSIGNED NULL, authorization_id BIGINT UNSIGNED NULL,
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,patient_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key), INDEX(tenant_id,plan_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,modality_id) REFERENCES ph_modalities(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES ph_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES ph_resources(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_treatment_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES ph_patient_packages(tenant_id,id), FOREIGN KEY(tenant_id,authorization_id) REFERENCES ph_authorizations(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES ph_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ph_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Consumo de pacote e de autorização de convênio: saldo líquido por agendamento (+1 consumo, -1 estorno), sempre idempotente.
CREATE TABLE IF NOT EXISTS ph_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_package_id BIGINT UNSIGNED NULL, authorization_id BIGINT UNSIGNED NULL,
 appointment_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, reason_code VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,patient_package_id), INDEX(tenant_id,authorization_id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES ph_patient_packages(tenant_id,id), FOREIGN KEY(tenant_id,authorization_id) REFERENCES ph_authorizations(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ph_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1)), CHECK(reason_code IN ('completed','no_show','late_cancel','reopen','manual')),
 CHECK(patient_package_id IS NOT NULL OR authorization_id IS NOT NULL)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, plan_id BIGINT UNSIGNED NULL, session_on DATE NOT NULL, duration_minutes SMALLINT UNSIGNED NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), INDEX(tenant_id,patient_id,session_on), INDEX(tenant_id,plan_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ph_appointments(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_treatment_plans(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_session_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, session_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,session_id,version), FOREIGN KEY(tenant_id,session_id) REFERENCES ph_sessions(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_exercises (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 region VARCHAR(80) NOT NULL DEFAULT '', instructions TEXT NOT NULL, precautions TEXT NOT NULL, media_url VARCHAR(500) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_home_programs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 plan_id BIGINT UNSIGNED NULL, title VARCHAR(160) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL,
 review_on DATE NULL, approved_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,plan_id) REFERENCES ph_treatment_plans(tenant_id,id), CHECK(status IN ('draft','approved','archived'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_home_program_adherence (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, program_id BIGINT UNSIGNED NOT NULL, reported_on DATE NOT NULL,
 level VARCHAR(20) NOT NULL, encrypted_note TEXT NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,program_id,reported_on), FOREIGN KEY(tenant_id,program_id) REFERENCES ph_home_programs(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(level IN ('full','partial','none'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, assessment_id BIGINT UNSIGNED NULL, session_id BIGINT UNSIGNED NULL,
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, taken_on DATE NOT NULL, mime VARCHAR(30) NOT NULL, byte_size INT UNSIGNED NOT NULL,
 storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,patient_id,taken_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,assessment_id) REFERENCES ph_assessments(tenant_id,id),
 FOREIGN KEY(tenant_id,session_id) REFERENCES ph_sessions(tenant_id,id), FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(category IN ('exam','image','referral','other')), CHECK(mime IN ('image/jpeg','application/pdf'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','declaration','referral'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES ph_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- Documentos emitidos e relatórios de evolução. Relatórios começam como rascunho e só geram PDF após revisão do profissional.
CREATE TABLE IF NOT EXISTS ph_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES ph_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','declaration','referral','report')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 patient_package_id BIGINT UNSIGNED NULL, authorization_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,patient_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES ph_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES ph_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,patient_package_id) REFERENCES ph_patient_packages(tenant_id,id), FOREIGN KEY(tenant_id,authorization_id) REFERENCES ph_authorizations(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key CHAR(36) NOT NULL,
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES ph_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','convenio','outro'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES ph_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, modality_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,modality_id) REFERENCES ph_modalities(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ph_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES ph_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ph_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES ph_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ph_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;
