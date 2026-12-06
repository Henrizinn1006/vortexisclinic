-- Vortexis Aesthetics. Tabelas próprias com prefixo ae_, isoladas por tenant_id e chaves compostas.
-- Dinheiro em DECIMAL(12,2), quantidades de estoque em DECIMAL(12,3), datas e horas em UTC. Não use ponto e vírgula em comentários.
CREATE TABLE IF NOT EXISTS ae_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX ae_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','reception','professional','finance','stock')), CHECK(status IN ('invited','active','inactive'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_rooms (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_inventory_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, unit VARCHAR(20) NOT NULL DEFAULT 'un',
 min_quantity DECIMAL(12,3) NOT NULL DEFAULT 0, quantity DECIMAL(12,3) NOT NULL DEFAULT 0, unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
 supplier_id BIGINT UNSIGNED NULL, allow_negative TINYINT(1) NOT NULL DEFAULT 0, track_lots TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,active,name),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,supplier_id) REFERENCES ae_suppliers(tenant_id,id), CHECK(min_quantity>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_inventory_lots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, lot_code VARCHAR(80) NOT NULL,
 expires_on DATE NULL, quantity DECIMAL(12,3) NOT NULL DEFAULT 0, supplier_id BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,item_id,lot_code), INDEX(tenant_id,expires_on),
 FOREIGN KEY(tenant_id,item_id) REFERENCES ae_inventory_items(tenant_id,id), FOREIGN KEY(tenant_id,supplier_id) REFERENCES ae_suppliers(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_procedures (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, estimated_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
 pre_guidance TEXT NOT NULL, post_guidance TEXT NOT NULL, requires_room TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0), CHECK(estimated_cost>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_procedure_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, procedure_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,procedure_id,professional_id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_procedure_supplies (
 tenant_id BIGINT UNSIGNED NOT NULL, procedure_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(12,3) NOT NULL,
 PRIMARY KEY(tenant_id,procedure_id,item_id), FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id),
 FOREIGN KEY(tenant_id,item_id) REFERENCES ae_inventory_items(tenant_id,id), CHECK(quantity>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_clients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_client_health (
 tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 updated_by BIGINT UNSIGNED NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,client_id),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, procedure_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_client_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 procedure_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,client_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES ae_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment',
 client_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, procedure_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL,
 client_package_id BIGINT UNSIGNED NULL, start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', return_of_id BIGINT UNSIGNED NULL, rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,client_id,start_at), INDEX(tenant_id,status,start_at),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES ae_rooms(tenant_id,id),
 FOREIGN KEY(tenant_id,client_package_id) REFERENCES ae_client_packages(tenant_id,id), FOREIGN KEY(tenant_id,return_of_id) REFERENCES ae_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES ae_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ae_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_package_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,client_package_id),
 FOREIGN KEY(tenant_id,client_package_id) REFERENCES ae_client_packages(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES ae_appointments(tenant_id,id),
 FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES ae_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_anamnesis_responses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, flagged_count SMALLINT UNSIGNED NOT NULL DEFAULT 0, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,client_id,id), FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES ae_anamnesis_template_versions(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_encounters (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, procedure_id BIGINT UNSIGNED NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL,
 return_date DATE NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL, finalized_by BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), INDEX(tenant_id,client_id,created_at), INDEX(tenant_id,return_date),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ae_appointments(tenant_id,id), FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id),
 FOREIGN KEY(finalized_by) REFERENCES users(id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_encounter_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 status VARCHAR(20) NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,encounter_id,version),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES ae_encounters(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_stock_movements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, lot_id BIGINT UNSIGNED NULL,
 kind VARCHAR(20) NOT NULL, quantity DECIMAL(12,3) NOT NULL, unit_cost DECIMAL(12,2) NULL, reason VARCHAR(300) NOT NULL DEFAULT '',
 encounter_id BIGINT UNSIGNED NULL, reverses_id BIGINT UNSIGNED NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,reverses_id), INDEX(tenant_id,item_id,id), INDEX(tenant_id,encounter_id), INDEX(tenant_id,kind,created_at),
 FOREIGN KEY(tenant_id,item_id) REFERENCES ae_inventory_items(tenant_id,id), FOREIGN KEY(tenant_id,lot_id) REFERENCES ae_inventory_lots(tenant_id,id),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES ae_encounters(tenant_id,id), FOREIGN KEY(tenant_id,reverses_id) REFERENCES ae_stock_movements(tenant_id,id),
 FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(kind IN ('in','out','loss','adjust','consumption','reversal')), CHECK(quantity<>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_encounter_products (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL,
 lot_id BIGINT UNSIGNED NULL, quantity DECIMAL(12,3) NOT NULL, stock_movement_id BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), UNIQUE(tenant_id,stock_movement_id),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES ae_encounters(tenant_id,id), FOREIGN KEY(tenant_id,item_id) REFERENCES ae_inventory_items(tenant_id,id),
 FOREIGN KEY(tenant_id,lot_id) REFERENCES ae_inventory_lots(tenant_id,id), FOREIGN KEY(tenant_id,stock_movement_id) REFERENCES ae_stock_movements(tenant_id,id), CHECK(quantity>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', document_id BIGINT UNSIGNED NULL, recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,client_id,kind),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('photo_clinical','photo_marketing','procedure','whatsapp','data_processing'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_photos (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL,
 procedure_id BIGINT UNSIGNED NULL, phase VARCHAR(20) NOT NULL, taken_on DATE NOT NULL, region VARCHAR(120) NOT NULL DEFAULT '', caption VARCHAR(300) NOT NULL DEFAULT '',
 mime VARCHAR(30) NOT NULL, byte_size INT UNSIGNED NOT NULL, width INT UNSIGNED NOT NULL, height INT UNSIGNED NOT NULL, storage_name CHAR(64) NOT NULL,
 ciphertext_hash CHAR(64) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL,
 UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,client_id,taken_on),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES ae_encounters(tenant_id,id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id), FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(phase IN ('before','after','progress'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','form'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES ae_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 encounter_id BIGINT UNSIGNED NULL, title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,client_id,id), FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES ae_document_template_versions(tenant_id,id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES ae_encounters(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id), CHECK(kind IN ('consent','guidance','form'))
) ENGINE=InnoDB;
ALTER TABLE ae_consents ADD CONSTRAINT ae_consents_document_fk FOREIGN KEY(tenant_id,document_id) REFERENCES ae_documents(tenant_id,id);
CREATE TABLE IF NOT EXISTS ae_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, client_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 client_package_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,client_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,client_id) REFERENCES ae_clients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES ae_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,client_package_id) REFERENCES ae_client_packages(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key CHAR(36) NOT NULL,
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES ae_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','outro'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES ae_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, procedure_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,procedure_id) REFERENCES ae_procedures(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES ae_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES ae_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES ae_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES ae_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS ae_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;
