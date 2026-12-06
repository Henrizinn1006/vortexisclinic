CREATE TABLE IF NOT EXISTS roles (id VARCHAR(30) PRIMARY KEY, label VARCHAR(80) NOT NULL) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS permissions (id VARCHAR(60) PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS role_permissions (role_id VARCHAR(30) NOT NULL, permission_id VARCHAR(60) NOT NULL, PRIMARY KEY(role_id,permission_id), FOREIGN KEY(role_id) REFERENCES roles(id), FOREIGN KEY(permission_id) REFERENCES permissions(id)) ENGINE=InnoDB;
INSERT IGNORE INTO roles VALUES ('therapist','Terapeuta'),('assistant','Secretária / Assistente'),('platform_admin','Administrador VortexisClinic');
INSERT IGNORE INTO permissions VALUES ('patients'),('appointments'),('finance'),('clinical'),('reports'),('settings'),('platform');
INSERT IGNORE INTO role_permissions VALUES ('therapist','patients'),('therapist','appointments'),('therapist','finance'),('therapist','clinical'),('therapist','reports'),('therapist','settings'),('assistant','patients'),('assistant','appointments'),('assistant','finance'),('platform_admin','platform');

CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(254) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
 platform_role VARCHAR(30) NULL, active TINYINT(1) NOT NULL DEFAULT 1, must_change_password TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(platform_role) REFERENCES roles(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS tenants (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, owner_user_id BIGINT UNSIGNED NOT NULL, timezone VARCHAR(60) NOT NULL DEFAULT 'America/Sao_Paulo',
 status VARCHAR(20) NOT NULL DEFAULT 'active', commercial_note VARCHAR(500) NOT NULL DEFAULT '', retention_note VARCHAR(1000) NOT NULL DEFAULT '',
 last_audit_hash CHAR(64) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(owner_user_id) REFERENCES users(id), CHECK(status IN ('active','suspended'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS tenant_users (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role_id VARCHAR(30) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', PRIMARY KEY(tenant_id,user_id), UNIQUE(user_id),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(role_id) REFERENCES roles(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS assistant_scopes (
 tenant_id BIGINT UNSIGNED NOT NULL, assistant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(tenant_id,assistant_id,professional_id), FOREIGN KEY(tenant_id,assistant_id) REFERENCES tenant_users(tenant_id,user_id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS user_sessions (
 id CHAR(64) PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, tenant_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL, last_seen_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
 reauthenticated_at DATETIME NOT NULL, revoked_at DATETIME NULL, FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), INDEX(user_id,expires_at)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS auth_limits (bucket CHAR(64) PRIMARY KEY, attempts INT NOT NULL, expires_at DATETIME NOT NULL, INDEX(expires_at)) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(160) NOT NULL, birth_date DATE NULL, phone VARCHAR(30) NOT NULL DEFAULT '', email VARCHAR(254) NOT NULL DEFAULT '', emergency_contact VARCHAR(250) NOT NULL DEFAULT '',
 start_date DATE NOT NULL, modality VARCHAR(20) NOT NULL DEFAULT 'presencial', session_price_cents INT UNSIGNED NOT NULL DEFAULT 0, frequency VARCHAR(80) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'active', administrative_notes TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), INDEX(tenant_id,professional_id,status,name),
 CHECK(status IN ('active','inactive')), CHECK(modality IN ('presencial','online','hibrido'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), CHECK(total_sessions BETWEEN 1 AND 100)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NULL,
 kind VARCHAR(20) NOT NULL DEFAULT 'session', start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, modality VARCHAR(20) NOT NULL DEFAULT 'presencial',
 status VARCHAR(20) NOT NULL DEFAULT 'scheduled', administrative_note VARCHAR(500) NOT NULL DEFAULT '', recurrence_id CHAR(32) NULL,
 previous_id BIGINT UNSIGNED NULL, package_id BIGINT UNSIGNED NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id),
 FOREIGN KEY(tenant_id,previous_id) REFERENCES appointments(tenant_id,id), FOREIGN KEY(tenant_id,package_id) REFERENCES packages(tenant_id,id),
 INDEX(tenant_id,professional_id,start_at,end_at,status), INDEX(tenant_id,patient_id,start_at),
 CHECK(end_at>start_at), CHECK(kind IN ('session','block')), CHECK(status IN ('scheduled','confirmed','completed','canceled','missed','rescheduled')), CHECK(modality IN ('presencial','online'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details JSON NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id), INDEX(tenant_id,appointment_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS invoices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, package_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount_cents INT UNSIGNED NOT NULL,
 discount_cents INT UNSIGNED NOT NULL DEFAULT 0, due_date DATE NOT NULL, voided_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), UNIQUE(tenant_id,package_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES appointments(tenant_id,id), FOREIGN KEY(tenant_id,package_id) REFERENCES packages(tenant_id,id), INDEX(tenant_id,professional_id,due_date), CHECK(discount_cents<=amount_cents)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 amount_cents INT UNSIGNED NOT NULL, method VARCHAR(20) NOT NULL, paid_date DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', reversed_at DATETIME NULL,
 idempotency_key CHAR(36) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id),
 INDEX(tenant_id,professional_id,paid_date), CHECK(amount_cents>0), CHECK(method IN ('pix','dinheiro','cartao','transferencia'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS financial_transactions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, payment_id BIGINT UNSIGNED NOT NULL, invoice_id BIGINT UNSIGNED NOT NULL,
 amount_cents INT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id,payment_id) REFERENCES payments(tenant_id,id), FOREIGN KEY(tenant_id,invoice_id) REFERENCES invoices(tenant_id,id), INDEX(tenant_id,invoice_id), CHECK(amount_cents>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clinical_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'draft', version INT UNSIGNED NOT NULL DEFAULT 1, encrypted_payload MEDIUMTEXT NOT NULL, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES appointments(tenant_id,id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS restricted_records LIKE clinical_records;
ALTER TABLE restricted_records ADD CONSTRAINT restricted_patient_fk FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), ADD CONSTRAINT restricted_professional_fk FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), ADD CONSTRAINT restricted_appointment_fk FOREIGN KEY(tenant_id,appointment_id) REFERENCES appointments(tenant_id,id);
CREATE TABLE IF NOT EXISTS record_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, clinical_record_id BIGINT UNSIGNED NULL, restricted_record_id BIGINT UNSIGNED NULL,
 version INT UNSIGNED NOT NULL, status VARCHAR(20) NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id,clinical_record_id) REFERENCES clinical_records(tenant_id,id), FOREIGN KEY(tenant_id,restricted_record_id) REFERENCES restricted_records(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK((clinical_record_id IS NULL)<>(restricted_record_id IS NULL)), UNIQUE(tenant_id,clinical_record_id,version), UNIQUE(tenant_id,restricted_record_id,version)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS record_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, clinical_record_id BIGINT UNSIGNED NULL, restricted_record_id BIGINT UNSIGNED NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id,clinical_record_id) REFERENCES clinical_records(tenant_id,id), FOREIGN KEY(tenant_id,restricted_record_id) REFERENCES restricted_records(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK((clinical_record_id IS NULL)<>(restricted_record_id IS NULL))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 author_id BIGINT UNSIGNED NOT NULL, title VARCHAR(160) NOT NULL, visibility VARCHAR(20) NOT NULL, mime VARCHAR(60) NOT NULL, byte_size INT UNSIGNED NOT NULL,
 storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id), FOREIGN KEY(author_id) REFERENCES users(id), CHECK(visibility IN ('administrative','clinical','restricted'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS audit_logs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NULL, actor_id BIGINT UNSIGNED NULL, action VARCHAR(80) NOT NULL, resource_type VARCHAR(60) NOT NULL,
 resource_id BIGINT UNSIGNED NULL, details JSON NOT NULL, previous_hash CHAR(64) NOT NULL, entry_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), INDEX(tenant_id,id), INDEX(tenant_id,resource_type,resource_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS platform_state (id INT PRIMARY KEY, last_audit_hash CHAR(64) NOT NULL DEFAULT '') ENGINE=InnoDB;
INSERT IGNORE INTO platform_state(id) VALUES (1);
