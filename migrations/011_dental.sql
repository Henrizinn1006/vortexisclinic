-- Vortexis Dental. Tabelas próprias com prefixo dt_, isoladas por tenant_id e chaves compostas (tenant_id,id).
-- Dinheiro em DECIMAL(12,2), datas e horas em UTC. Conteúdo clínico (prontuário, odontograma, avaliações, planos, documentos) fica cifrado.
-- Não use ponto e vírgula em comentários: o migrador separa os comandos por ele.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('dental','Vortexis Dental','Pacientes, agenda por cadeira, prontuário, odontograma, planos de tratamento, orçamentos, financeiro, convênios e estoque para consultórios odontológicos.','dental/','vortexis-dental/',0);
CREATE TABLE IF NOT EXISTS dt_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 specialty VARCHAR(80) NOT NULL DEFAULT '', professional_registration VARCHAR(80) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX dt_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','dentist','reception','assistant','finance','stock')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES dt_units(tenant_id,id),
 CHECK(kind IN ('room','equipment')), CHECK(capacity BETWEEN 1 AND 50)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_insurers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, ans_code VARCHAR(20) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
-- Catálogo de procedimentos: preço e custo configurados pela clínica, sem tabela de honorários imposta.
CREATE TABLE IF NOT EXISTS dt_procedures (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(30) NOT NULL DEFAULT '', name VARCHAR(160) NOT NULL,
 specialty VARCHAR(80) NOT NULL DEFAULT '', description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0,
 estimated_cost DECIMAL(12,2) NOT NULL DEFAULT 0, tooth_scope VARCHAR(10) NOT NULL DEFAULT 'none', requires_room TINYINT(1) NOT NULL DEFAULT 1, equipment_id BIGINT UNSIGNED NULL,
 active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES dt_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0), CHECK(estimated_cost>=0), CHECK(tooth_scope IN ('none','tooth','surface','arch','quadrant'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_procedure_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,service_id,professional_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES dt_procedures(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', birth_date DATE NULL, cpf VARCHAR(14) NOT NULL DEFAULT '', guardian_name VARCHAR(160) NOT NULL DEFAULT '',
 guardian_contact VARCHAR(160) NOT NULL DEFAULT '', referral VARCHAR(300) NOT NULL DEFAULT '', insurer_id BIGINT UNSIGNED NULL, insurance_card VARCHAR(40) NOT NULL DEFAULT '',
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,name), INDEX(tenant_id,phone), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(tenant_id,insurer_id) REFERENCES dt_insurers(tenant_id,id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,kind),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','image_use','portal'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_care_team (
 tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, added_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,patient_id,professional_id), INDEX(tenant_id,professional_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(added_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_insurance_authorizations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, insurer_id BIGINT UNSIGNED NOT NULL,
 authorization_number VARCHAR(60) NOT NULL DEFAULT '', guide_number VARCHAR(60) NOT NULL DEFAULT '', eligibility_note VARCHAR(300) NOT NULL DEFAULT '',
 description VARCHAR(300) NOT NULL DEFAULT '', amount DECIMAL(12,2) NOT NULL DEFAULT 0, valid_from DATE NOT NULL, valid_until DATE NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', billing_status VARCHAR(20) NOT NULL DEFAULT 'pending', billing_note VARCHAR(300) NOT NULL DEFAULT '', paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,insurer_id,billing_status),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES dt_insurers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(amount>=0), CHECK(paid_amount>=0), CHECK(status IN ('active','completed','expired','canceled')), CHECK(billing_status IN ('pending','billed','paid','denied','partial'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_treatment_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 approved_version INT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,status), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id),
 CHECK(status IN ('draft','presented','accepted','in_progress','completed','suspended','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 treatment_plan_id BIGINT UNSIGNED NULL, purpose VARCHAR(20) NOT NULL DEFAULT 'consulta',
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,patient_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES dt_procedures(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES dt_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES dt_resources(tenant_id,id), FOREIGN KEY(tenant_id,treatment_plan_id) REFERENCES dt_treatment_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES dt_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(kind IN ('appointment','block')), CHECK(purpose IN ('consulta','procedimento','retorno','manutencao','urgencia')),
 CHECK(status IN ('scheduled','confirmed','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Itens do plano: procedimento, dente (FDI) e superfícies, prioridade, etapa e situação planejado/aceito/executado.
CREATE TABLE IF NOT EXISTS dt_plan_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, procedure_id BIGINT UNSIGNED NOT NULL,
 tooth TINYINT UNSIGNED NULL, surfaces VARCHAR(10) NOT NULL DEFAULT '', region VARCHAR(20) NOT NULL DEFAULT '', stage TINYINT UNSIGNED NOT NULL DEFAULT 1, priority VARCHAR(10) NOT NULL DEFAULT 'normal',
 responsible_id BIGINT UNSIGNED NULL, planned_on DATE NULL, quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'planned', done_at DATETIME NULL, done_by BIGINT UNSIGNED NULL, done_appointment_id BIGINT UNSIGNED NULL, sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,plan_id), INDEX(tenant_id,status,done_at),
 FOREIGN KEY(tenant_id,plan_id) REFERENCES dt_treatment_plans(tenant_id,id), FOREIGN KEY(tenant_id,procedure_id) REFERENCES dt_procedures(tenant_id,id),
 FOREIGN KEY(tenant_id,responsible_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(done_by) REFERENCES users(id),
 FOREIGN KEY(tenant_id,done_appointment_id) REFERENCES dt_appointments(tenant_id,id),
 CHECK(tooth IS NULL OR (tooth BETWEEN 11 AND 48) OR (tooth BETWEEN 51 AND 85)), CHECK(priority IN ('low','normal','high','urgent')),
 CHECK(status IN ('planned','accepted','done','canceled')), CHECK(quantity BETWEEN 1 AND 100), CHECK(unit_price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_plan_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL, status VARCHAR(20) NOT NULL,
 encrypted_snapshot MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,plan_id,version), FOREIGN KEY(tenant_id,plan_id) REFERENCES dt_treatment_plans(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Orçamento: aceite comercial (total ou parcial) com evidência. Não substitui consentimento clínico.
CREATE TABLE IF NOT EXISTS dt_quotes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL, number INT UNSIGNED NOT NULL,
 title VARCHAR(160) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', valid_until DATE NOT NULL, discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '',
 discount_authorized_by BIGINT UNSIGNED NULL, payment_terms VARCHAR(500) NOT NULL DEFAULT '', installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, notes VARCHAR(1000) NOT NULL DEFAULT '',
 subtotal DECIMAL(12,2) NOT NULL DEFAULT 0, accepted_total DECIMAL(12,2) NULL, presented_at DATETIME NULL, accepted_at DATETIME NULL, accepted_by_name VARCHAR(160) NOT NULL DEFAULT '',
 acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL, portal_visible TINYINT(1) NOT NULL DEFAULT 0,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,number), INDEX(tenant_id,patient_id), INDEX(tenant_id,status,accepted_at),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES dt_treatment_plans(tenant_id,id),
 FOREIGN KEY(discount_authorized_by) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('draft','presented','accepted','partially_accepted','rejected','expired','canceled')), CHECK(discount>=0), CHECK(installments BETWEEN 1 AND 48)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_quote_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, quote_id BIGINT UNSIGNED NOT NULL, plan_item_id BIGINT UNSIGNED NULL, procedure_id BIGINT UNSIGNED NOT NULL,
 description VARCHAR(250) NOT NULL, tooth TINYINT UNSIGNED NULL, surfaces VARCHAR(10) NOT NULL DEFAULT '', quantity SMALLINT UNSIGNED NOT NULL DEFAULT 1, unit_price DECIMAL(12,2) NOT NULL,
 item_discount DECIMAL(12,2) NOT NULL DEFAULT 0, accepted TINYINT(1) NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,quote_id),
 FOREIGN KEY(tenant_id,quote_id) REFERENCES dt_quotes(tenant_id,id), FOREIGN KEY(tenant_id,plan_item_id) REFERENCES dt_plan_items(tenant_id,id),
 FOREIGN KEY(tenant_id,procedure_id) REFERENCES dt_procedures(tenant_id,id), CHECK(quantity BETWEEN 1 AND 100), CHECK(unit_price>=0), CHECK(item_discount>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL,
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, taken_on DATE NOT NULL, tooth TINYINT UNSIGNED NULL, mime VARCHAR(30) NOT NULL, byte_size INT UNSIGNED NOT NULL,
 storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,patient_id,taken_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(category IN ('radiograph','intraoral','exam','referral','other')), CHECK(mime IN ('image/jpeg','application/pdf'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','declaration','referral'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES dt_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, portal_released_at DATETIME NULL, author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES dt_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','declaration','referral','report')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 quote_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,patient_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id), INDEX(tenant_id,quote_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,quote_id) REFERENCES dt_quotes(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key CHAR(36) NOT NULL,
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES dt_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','convenio','outro'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES dt_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,service_id) REFERENCES dt_procedures(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;
-- Comissão na execução (item do plano) ou no recebimento (pagamento). Unicidade impede gerar duas vezes.
CREATE TABLE IF NOT EXISTS dt_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 plan_item_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,plan_item_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES dt_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,plan_item_id) REFERENCES dt_plan_items(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES dt_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'anamnesis', active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(kind IN ('anamnesis','periodontal','orthodontic','other'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES dt_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- Prontuário: anamnese, evolução, avaliação (periodontal, ortodôntica, outra) e anotação. Rascunho pode ser do auxiliar autorizado, finalização somente do dentista.
CREATE TABLE IF NOT EXISTS dt_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, template_version_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL, recorded_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL, finalized_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,recorded_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES dt_anamnesis_template_versions(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id), FOREIGN KEY(finalized_by) REFERENCES users(id),
 CHECK(kind IN ('anamnesis','evolution','periodontal','orthodontic','exam','note')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
-- Odontograma: cada versão é datada, ligada ao atendimento e ao dentista. Após finalizar, correções são adendos.
CREATE TABLE IF NOT EXISTS dt_chart_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, based_on_id BIGINT UNSIGNED NULL, dentition VARCHAR(12) NOT NULL, charted_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, revision INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,charted_on), FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,based_on_id) REFERENCES dt_chart_versions(tenant_id,id),
 CHECK(dentition IN ('permanent','deciduous','mixed')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_chart_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, chart_id BIGINT UNSIGNED NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL,
 author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,chart_id),
 FOREIGN KEY(tenant_id,chart_id) REFERENCES dt_chart_versions(tenant_id,id), FOREIGN KEY(author_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_ortho_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, kind VARCHAR(20) NOT NULL, event_on DATE NOT NULL, appliance VARCHAR(120) NOT NULL, next_return_on DATE NULL, encrypted_notes TEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id,event_on), INDEX(tenant_id,next_return_on),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES dt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id), CHECK(kind IN ('installation','maintenance','replacement','removal','retention'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,entity,entity_id,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(entity IN ('record','plan'))
) ENGINE=InnoDB;
-- Estoque: itens, lotes com validade e movimentações. Saldo do item = soma das movimentações.
CREATE TABLE IF NOT EXISTS dt_inventory_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '', unit VARCHAR(20) NOT NULL,
 unit_id BIGINT UNSIGNED NULL, location VARCHAR(100) NOT NULL DEFAULT '', supplier_id BIGINT UNSIGNED NULL, min_quantity DECIMAL(12,3) NOT NULL DEFAULT 0, unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
 quantity DECIMAL(12,3) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name,unit_id), INDEX(tenant_id,active,category), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES dt_units(tenant_id,id), FOREIGN KEY(tenant_id,supplier_id) REFERENCES dt_suppliers(tenant_id,id),
 CHECK(min_quantity>=0), CHECK(unit_cost>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_lots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, lot_code VARCHAR(60) NOT NULL, expires_on DATE NULL,
 quantity DECIMAL(12,3) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,item_id,lot_code), INDEX(tenant_id,expires_on), FOREIGN KEY(tenant_id,item_id) REFERENCES dt_inventory_items(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS dt_stock_movements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, lot_id BIGINT UNSIGNED NULL, kind VARCHAR(20) NOT NULL,
 quantity DECIMAL(12,3) NOT NULL, unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0, reason VARCHAR(300) NOT NULL DEFAULT '', appointment_id BIGINT UNSIGNED NULL, plan_item_id BIGINT UNSIGNED NULL,
 consume_key VARCHAR(80) NULL, negative_authorized TINYINT(1) NOT NULL DEFAULT 0, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,consume_key), INDEX(tenant_id,item_id,created_at), INDEX(tenant_id,kind,created_at),
 FOREIGN KEY(tenant_id,item_id) REFERENCES dt_inventory_items(tenant_id,id), FOREIGN KEY(tenant_id,lot_id) REFERENCES dt_lots(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES dt_appointments(tenant_id,id), FOREIGN KEY(tenant_id,plan_item_id) REFERENCES dt_plan_items(tenant_id,id),
 FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(kind IN ('in','consume','adjust','discard')), CHECK(quantity<>0)
) ENGINE=InnoDB;
-- Portal do paciente (opcional): titular ou representante autorizado, com escopo e revogação.
CREATE TABLE IF NOT EXISTS dt_portal_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL,
 holder VARCHAR(20) NOT NULL DEFAULT 'patient', representative_name VARCHAR(160) NOT NULL DEFAULT '', relation VARCHAR(80) NOT NULL DEFAULT '',
 password_hash VARCHAR(255) NULL, invite_hash CHAR(64) NULL, invite_expires_at DATETIME NULL, status VARCHAR(20) NOT NULL DEFAULT 'invited',
 failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,patient_id,email), UNIQUE(invite_hash), INDEX(email), FOREIGN KEY(tenant_id,patient_id) REFERENCES dt_patients(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('invited','active','revoked')), CHECK(holder IN ('patient','representative'))
) ENGINE=InnoDB;
