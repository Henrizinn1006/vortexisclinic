-- Vortexis Vet (médicos-veterinários, consultórios e clínicas veterinárias). Tabelas próprias vt_*, isoladas por tenant_id e chaves compostas, aditivas e reversíveis (docs/vet/ROLLBACK.sql).
-- Dinheiro em DECIMAL(12,2), quantidades em DECIMAL(12,3), datas e horas em UTC. Conteúdo clínico (histórico, atendimentos, alergias, medicamentos, sinais vitais, exames, documentos, internação, adendos, endereço do tutor) fica cifrado.
-- Nomes do prompt: vet_guardians=vt_tutors, vet_animals=vt_animals, vet_animal_guardians=vt_animal_tutors, vet_weight_history=vt_weights, vet_professionals=vt_memberships, vet_encounters=vt_encounters,
-- vet_clinical_entries=vt_records, vet_clinical_addenda=vt_addenda, vet_vaccinations e vet_preventive_events=vt_preventive_events (categoria), vet_invoices=vt_receivables, vet_products=vt_products, vet_audit_events=audit_logs (vt.*). Não use ponto e vírgula em comentários.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,visible) VALUES ('vet','Vortexis Vet','Tutores e animais, agenda, prontuário veterinário, vacinas e preventivos, exames, documentos, orçamentos, estoque com lotes, internação opcional e financeiro para clínicas veterinárias.','vet/','vortexis-vet/',0);

CREATE TABLE IF NOT EXISTS vt_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 professional_registration VARCHAR(80) NOT NULL DEFAULT '', specialty VARCHAR(120) NOT NULL DEFAULT '', crmv VARCHAR(20) NOT NULL DEFAULT '', crmv_uf CHAR(2) NOT NULL DEFAULT '', capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, permissions_json TEXT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 invited_by BIGINT UNSIGNED NULL, invited_until DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX vt_memberships_user (user_id,status),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(invited_by) REFERENCES users(id),
 CHECK(role IN ('manager','vet','assistant','reception','finance')), CHECK(status IN ('invited','active','inactive')), CHECK(capacity BETWEEN 1 AND 20)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1, maintenance_until DATE NULL, maintenance_note VARCHAR(300) NOT NULL DEFAULT '',
 next_maintenance_on DATE NULL, location VARCHAR(160) NOT NULL DEFAULT '', description VARCHAR(500) NOT NULL DEFAULT '', loanable TINYINT(1) NOT NULL DEFAULT 0,
 availability VARCHAR(20) NOT NULL DEFAULT 'available', hygiene_rule VARCHAR(300) NOT NULL DEFAULT '', last_hygiene_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES vt_units(tenant_id,id),
 CHECK(kind IN ('room','equipment','bed')), CHECK(capacity BETWEEN 1 AND 50), CHECK(availability IN ('available','maintenance','hygiene','unavailable'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,weekday),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, contact VARCHAR(250) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(80) NOT NULL DEFAULT '',
 description TEXT NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 0,
 equipment_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,equipment_id) REFERENCES vt_resources(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_service_professionals (
 tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,service_id,professional_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_species (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(60) NOT NULL, vitals_json VARCHAR(500) NOT NULL DEFAULT '[]', active TINYINT(1) NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_animals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, species_id BIGINT UNSIGNED NOT NULL, breed VARCHAR(80) NOT NULL DEFAULT '',
 sex VARCHAR(10) NOT NULL DEFAULT 'unknown', birth_date DATE NULL, birth_estimated TINYINT(1) NOT NULL DEFAULT 0, coat VARCHAR(80) NOT NULL DEFAULT '', microchip VARCHAR(30) NULL,
 reproductive_status VARCHAR(12) NOT NULL DEFAULT 'unknown', photo_attachment_id BIGINT UNSIGNED NULL, merged_into_id BIGINT UNSIGNED NULL, notes TEXT NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'active', status_note VARCHAR(300) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,microchip), INDEX(tenant_id,status,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(tenant_id,species_id) REFERENCES vt_species(tenant_id,id), FOREIGN KEY(tenant_id,merged_into_id) REFERENCES vt_animals(tenant_id,id),
 CHECK(status IN ('active','archived','deceased','transferred','merged')), CHECK(sex IN ('male','female','unknown')), CHECK(reproductive_status IN ('intact','neutered','unknown'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_tutors (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, phone VARCHAR(30) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', cpf VARCHAR(14) NOT NULL DEFAULT '', encrypted_address TEXT NULL, contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp',
 notes VARCHAR(500) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,name), INDEX(tenant_id,phone), INDEX(tenant_id,cpf), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_animal_tutors (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, tutor_id BIGINT UNSIGNED NOT NULL,
 relation VARCHAR(60) NOT NULL DEFAULT '', is_primary TINYINT(1) NOT NULL DEFAULT 0, is_financial TINYINT(1) NOT NULL DEFAULT 0, can_receive_info TINYINT(1) NOT NULL DEFAULT 0,
 scope_json VARCHAR(300) NOT NULL DEFAULT '[]', valid_from DATE NOT NULL, valid_until DATE NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, revoke_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id), INDEX(tenant_id,tutor_id),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(is_primary=1 OR is_financial=1 OR can_receive_info=1), CHECK(valid_until IS NULL OR valid_until>=valid_from)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_consents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(30) NOT NULL,
 granted TINYINT(1) NOT NULL, notes VARCHAR(500) NOT NULL DEFAULT '', recorded_by BIGINT UNSIGNED NOT NULL,
 granted_at DATETIME NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,kind),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(revoked_by) REFERENCES users(id),
 CHECK(kind IN ('whatsapp','data_processing','image_use','portal','external_sharing','reminders'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NULL, cancellation_policy VARCHAR(500) NOT NULL DEFAULT '',
 consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_animal_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, total_sessions SMALLINT UNSIGNED NOT NULL, used_sessions SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 price DECIMAL(12,2) NOT NULL, purchased_on DATE NOT NULL, expires_on DATE NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 cancellation_policy VARCHAR(500) NOT NULL DEFAULT '', consume_on_no_show TINYINT(1) NOT NULL DEFAULT 0, late_cancel_hours SMALLINT UNSIGNED NULL,
 canceled_reason VARCHAR(500) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,status), INDEX(tenant_id,status,expires_on),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES vt_package_plans(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(used_sessions<=total_sessions), CHECK(status IN ('active','completed','expired','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'appointment', series_key CHAR(32) NULL,
 animal_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL, room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL,
 animal_package_id BIGINT UNSIGNED NULL, is_return TINYINT(1) NOT NULL DEFAULT 0, arrived_at DATETIME NULL, mode VARCHAR(20) NOT NULL DEFAULT 'presencial', meeting_url VARCHAR(500) NOT NULL DEFAULT '', location VARCHAR(160) NOT NULL DEFAULT '',
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'scheduled', attendance VARCHAR(20) NOT NULL DEFAULT '',
 price DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(500) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL,
 reminder_sent_at DATETIME NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,start_at,end_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,equipment_id,start_at), INDEX(tenant_id,animal_id,start_at),
 INDEX(tenant_id,status,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES vt_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES vt_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,animal_package_id) REFERENCES vt_animal_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,rescheduled_from_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(mode IN ('presencial','online')), CHECK(kind IN ('appointment','block')), CHECK(status IN ('scheduled','confirmed','waiting','in_progress','completed','canceled','no_show','rescheduled')), CHECK(price>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_appointment_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 action VARCHAR(40) NOT NULL, details TEXT NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(tenant_id,appointment_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_package_sessions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_package_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, reason_code VARCHAR(20) NOT NULL, quantity SMALLINT NOT NULL, reason VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), INDEX(tenant_id,animal_package_id),
 FOREIGN KEY(tenant_id,animal_package_id) REFERENCES vt_animal_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('consume','reversal')), CHECK(quantity IN (-1,1)), CHECK(reason_code IN ('completed','no_show','late_cancel','reopen','manual'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_document_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL,
 requires_acceptance TINYINT(1) NOT NULL DEFAULT 0, active TINYINT(1) NOT NULL DEFAULT 1, current_version INT UNSIGNED NOT NULL DEFAULT 1,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('consent','guidance','attendance','referral','report','prescription'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_document_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 body MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES vt_document_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_documents (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, template_version_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'issued', encrypted_body MEDIUMTEXT NOT NULL, requires_acceptance TINYINT(1) NOT NULL DEFAULT 0,
 portal_released_at DATETIME NULL, accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(500) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL,
 reviewed_at DATETIME NULL, finalized_at DATETIME NULL, content_hash CHAR(64) NULL, professional_json VARCHAR(500) NOT NULL DEFAULT '', void_reason VARCHAR(300) NOT NULL DEFAULT '', author_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, voided_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,id), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id),
 FOREIGN KEY(tenant_id,template_version_id) REFERENCES vt_document_template_versions(tenant_id,id),
 FOREIGN KEY(author_id) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id),
 CHECK(kind IN ('consent','guidance','attendance','referral','report','prescription')), CHECK(status IN ('draft','issued'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_receivables (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 animal_package_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, tutor_id BIGINT UNSIGNED NULL, quote_id BIGINT UNSIGNED NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 installments SMALLINT UNSIGNED NOT NULL DEFAULT 1, group_key CHAR(32) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,animal_id), INDEX(tenant_id,competence_date), INDEX(tenant_id,group_key), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,animal_package_id) REFERENCES vt_animal_packages(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0), CHECK(discount>=0 AND discount<amount), CHECK(installment_no<=installments)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, receivable_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', idempotency_key VARCHAR(80) NOT NULL, source VARCHAR(20) NOT NULL DEFAULT 'manual',
 reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,receivable_id), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,receivable_id) REFERENCES vt_receivables(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 FOREIGN KEY(reconciled_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
 CHECK(amount>0), CHECK(method IN ('pix','dinheiro','cartao_credito','cartao_debito','transferencia','boleto','outro'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, category VARCHAR(80) NOT NULL, description VARCHAR(200) NOT NULL,
 supplier_id BIGINT UNSIGNED NULL, amount DECIMAL(12,2) NOT NULL, due_date DATE NOT NULL, competence_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL,
 canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,paid_on),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES vt_suppliers(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(amount>0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_commission_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,2) NOT NULL, basis VARCHAR(20) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,active),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id),
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(kind IN ('percent','fixed')), CHECK(basis IN ('completion','receipt')), CHECK(value>=0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_commissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, rule_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_snapshot TEXT NOT NULL, base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', paid_at DATETIME NULL, paid_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id,rule_id), UNIQUE(tenant_id,payment_id,rule_id), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,rule_id) REFERENCES vt_commission_rules(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(tenant_id,payment_id) REFERENCES vt_payments(tenant_id,id),
 FOREIGN KEY(paid_by) REFERENCES users(id), CHECK(status IN ('pending','paid','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(120) NOT NULL, state VARCHAR(20) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,alert_key),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id), CHECK(state IN ('dismissed','resolved'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_care_team (
 tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, added_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,animal_id,professional_id), INDEX(tenant_id,professional_id),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(added_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_anamnesis_templates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, kind VARCHAR(20) NOT NULL DEFAULT 'history', specialty VARCHAR(120) NOT NULL DEFAULT '', age_band VARCHAR(20) NOT NULL DEFAULT 'todas', active TINYINT(1) NOT NULL DEFAULT 1,
 current_version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('history','encounter'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_anamnesis_template_versions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, template_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 fields_json MEDIUMTEXT NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,template_id,version), FOREIGN KEY(tenant_id,template_id) REFERENCES vt_anamnesis_templates(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_records (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 kind VARCHAR(20) NOT NULL, template_version_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL, recorded_on DATE NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,recorded_on), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES vt_anamnesis_template_versions(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id),
 CHECK(kind IN ('history','note')), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL, version INT UNSIGNED NOT NULL,
 encrypted_payload MEDIUMTEXT NOT NULL, reason VARCHAR(500) NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,entity,entity_id,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(entity IN ('record','encounter','exam_order','exam_result','allergy','medication','vital','preventive','admission'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_portal_accounts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, tutor_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL,
 password_hash VARCHAR(255) NULL, invite_hash CHAR(64) NULL, invite_expires_at DATETIME NULL, status VARCHAR(20) NOT NULL DEFAULT 'invited',
 failed_logins SMALLINT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,tutor_id), UNIQUE(tenant_id,email), UNIQUE(invite_hash), INDEX(email),
 FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(status IN ('invited','active','revoked'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_holidays (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, holiday_on DATE NOT NULL, name VARCHAR(120) NOT NULL, unit_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,holiday_on),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES vt_units(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_waitlist (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NULL,
 service_id BIGINT UNSIGNED NULL, preference VARCHAR(300) NOT NULL DEFAULT '', priority VARCHAR(10) NOT NULL DEFAULT 'normal', status VARCHAR(20) NOT NULL DEFAULT 'waiting',
 appointment_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, closed_at DATETIME NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,created_at),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES vt_services(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(priority IN ('low','normal','high')), CHECK(status IN ('waiting','scheduled','canceled'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_addenda (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, entity VARCHAR(20) NOT NULL, entity_id BIGINT UNSIGNED NOT NULL,
 encrypted_payload TEXT NOT NULL, author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,entity,entity_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(author_id) REFERENCES users(id),
 CHECK(entity IN ('record','encounter','exam_result','admission'))
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS vt_exports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, recipient VARCHAR(200) NOT NULL, recipient_kind VARCHAR(20) NOT NULL DEFAULT 'other', purpose VARCHAR(300) NOT NULL,
 sections VARCHAR(300) NOT NULL, period_from DATE NOT NULL, period_to DATE NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(recipient_kind IN ('tutor','professional','laboratory','other'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_resource_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,created_at),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES vt_resources(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('maintenance','hygiene','incident','unavailable','available'))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vt_reservations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NULL,
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, quantity TINYINT UNSIGNED NOT NULL DEFAULT 1, status VARCHAR(20) NOT NULL DEFAULT 'reserved',
 returned_at DATETIME NULL, return_note VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,start_at,end_at), INDEX(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES vt_resources(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(end_at>start_at), CHECK(quantity BETWEEN 1 AND 50), CHECK(status IN ('reserved','returned','canceled'))
) ENGINE=InnoDB;

-- Consulta (encontro clínico): SOAP e hipóteses ficam cifrados. Rascunho -> finalizado. Depois de finalizado só adendo.
CREATE TABLE IF NOT EXISTS vt_encounters (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, template_version_id BIGINT UNSIGNED NULL, started_at DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'draft',
 encrypted_payload MEDIUMTEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, finalized_at DATETIME NULL, content_hash CHAR(64) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id), INDEX(tenant_id,animal_id,started_at), INDEX(tenant_id,professional_id,status),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(tenant_id,template_version_id) REFERENCES vt_anamnesis_template_versions(tenant_id,id),
 CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
-- Alergias, medicamentos em uso e sinais vitais: conteúdo cifrado, com autor, data, origem e versão. Inativar exige motivo, nada é apagado.
CREATE TABLE IF NOT EXISTS vt_allergies (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
 encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,status), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), CHECK(status IN ('active','inactive'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_medications (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'active',
 encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,status), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), CHECK(status IN ('active','stopped'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_vitals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL, measured_at DATETIME NOT NULL,
 encrypted_payload TEXT NOT NULL, recorded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, error_at DATETIME NULL, error_reason VARCHAR(300) NOT NULL DEFAULT '',
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,measured_at), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;
-- Catálogo de códigos diagnósticos importado pela clínica (licença e versão declaradas). Sem inferência automática.
CREATE TABLE IF NOT EXISTS vt_code_catalogs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, version VARCHAR(40) NOT NULL, license_note VARCHAR(500) NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1, imported_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name,version), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(imported_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_codes (
 tenant_id BIGINT UNSIGNED NOT NULL, catalog_id BIGINT UNSIGNED NOT NULL, code VARCHAR(20) NOT NULL, description VARCHAR(300) NOT NULL,
 PRIMARY KEY(tenant_id,catalog_id,code), INDEX(tenant_id,catalog_id,description(60)), FOREIGN KEY(tenant_id,catalog_id) REFERENCES vt_code_catalogs(tenant_id,id)
) ENGINE=InnoDB;
-- Exames: pedido e resultado informado (cifrados). A interpretação veterinária é separada do resultado do laboratório.
CREATE TABLE IF NOT EXISTS vt_exam_orders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL,
 requested_on DATE NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'requested', encrypted_payload TEXT NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1, cancel_reason VARCHAR(300) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,requested_on), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id),
 CHECK(status IN ('requested','collected','resulted','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_exam_results (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, order_id BIGINT UNSIGNED NULL, reported_on DATE NOT NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'draft', encrypted_payload MEDIUMTEXT NOT NULL, encrypted_interpretation TEXT NULL, interpreted_by BIGINT UNSIGNED NULL, interpreted_at DATETIME NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, recorded_by BIGINT UNSIGNED NOT NULL, finalized_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,reported_on), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,order_id) REFERENCES vt_exam_orders(tenant_id,id),
 FOREIGN KEY(recorded_by) REFERENCES users(id), FOREIGN KEY(interpreted_by) REFERENCES users(id), CHECK(status IN ('draft','final'))
) ENGINE=InnoDB;
-- Pedidos de retorno feitos pelo portal (a recepção agenda, nada é marcado automaticamente).
CREATE TABLE IF NOT EXISTS vt_return_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, portal_account_id BIGINT UNSIGNED NOT NULL, preference VARCHAR(300) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'open', appointment_id BIGINT UNSIGNED NULL, handled_by BIGINT UNSIGNED NULL, handled_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,portal_account_id) REFERENCES vt_portal_accounts(tenant_id,id),
 FOREIGN KEY(tenant_id,appointment_id) REFERENCES vt_appointments(tenant_id,id), FOREIGN KEY(handled_by) REFERENCES users(id), CHECK(status IN ('open','scheduled','declined'))
) ENGINE=InnoDB;
-- Fusão autorizada de cadastros duplicados: nada é apagado, o cadastro de origem fica como merged e aponta para o destino.
CREATE TABLE IF NOT EXISTS vt_animal_merges (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, source_id BIGINT UNSIGNED NOT NULL, target_id BIGINT UNSIGNED NOT NULL, reason VARCHAR(300) NOT NULL,
 moved_json TEXT NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,source_id),
 FOREIGN KEY(tenant_id,source_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,target_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Segundo fator (TOTP) opcional do Vet, por pessoa. Segredo cifrado. Depois de ativado passa a ser exigido para essa pessoa.
CREATE TABLE IF NOT EXISTS vt_mfa (
 user_id BIGINT UNSIGNED PRIMARY KEY, encrypted_secret VARCHAR(300) NOT NULL, confirmed_at DATETIME NULL, last_step BIGINT UNSIGNED NOT NULL DEFAULT 0, recovery_json TEXT NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Webhooks de pagamento de cobranças da clínica: idempotentes pelo id do evento (diferente da assinatura SaaS).
CREATE TABLE IF NOT EXISTS vt_webhook_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(30) NOT NULL, event_id VARCHAR(120) NOT NULL, kind VARCHAR(40) NOT NULL,
 receivable_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, occurred_at DATETIME NOT NULL, payload_hash CHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, detail VARCHAR(300) NOT NULL DEFAULT '',
 received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,provider,event_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(status IN ('processed','ignored','rejected'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_attachments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, encounter_id BIGINT UNSIGNED NULL, exam_order_id BIGINT UNSIGNED NULL,
 category VARCHAR(20) NOT NULL, title VARCHAR(160) NOT NULL, purpose VARCHAR(300) NOT NULL DEFAULT '', origin VARCHAR(160) NOT NULL DEFAULT '', taken_on DATE NOT NULL,
 mime VARCHAR(40) NOT NULL, byte_size INT UNSIGNED NOT NULL, storage_name CHAR(64) NOT NULL, ciphertext_hash CHAR(64) NOT NULL, portal_released_at DATETIME NULL,
 uploaded_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL, deleted_by BIGINT UNSIGNED NULL,
 UNIQUE(tenant_id,id), UNIQUE(storage_name), INDEX(tenant_id,animal_id,taken_on), 
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id), FOREIGN KEY(tenant_id,exam_order_id) REFERENCES vt_exam_orders(tenant_id,id),
 FOREIGN KEY(uploaded_by) REFERENCES users(id), FOREIGN KEY(deleted_by) REFERENCES users(id),
 CHECK(category IN ('exam','report','image','referral','document','photo','other')),
 CHECK(mime IN ('image/jpeg','image/png','application/pdf'))
) ENGINE=InnoDB;

-- ---------- Específico do Vet ----------
-- Histórico de pesos (kg) com data de medição e autor. Correção = marcar como erro, nada é apagado.
CREATE TABLE IF NOT EXISTS vt_weights (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, weight_kg DECIMAL(8,3) NOT NULL, measured_at DATETIME NOT NULL,
 encounter_id BIGINT UNSIGNED NULL, recorded_by BIGINT UNSIGNED NOT NULL, error_at DATETIME NULL, error_reason VARCHAR(300) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,measured_at), FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id),
 FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id), FOREIGN KEY(recorded_by) REFERENCES users(id), CHECK(weight_kg>0 AND weight_kg<=2000)
) ENGINE=InnoDB;
-- Produtos (medicamentos, vacinas, insumos e itens de venda), lotes com validade e movimentos. Saldo nunca negativo. Lote vencido não sai para uso.
CREATE TABLE IF NOT EXISTS vt_products (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, sku VARCHAR(40) NOT NULL, name VARCHAR(160) NOT NULL, category VARCHAR(20) NOT NULL DEFAULT 'supply',
 measure_unit VARCHAR(20) NOT NULL, min_qty DECIMAL(12,3) NOT NULL DEFAULT 0, sale_price DECIMAL(12,2) NOT NULL DEFAULT 0, controlled TINYINT(1) NOT NULL DEFAULT 0, manufacturer VARCHAR(120) NOT NULL DEFAULT '',
 supplier_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,sku), INDEX(tenant_id,active,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,supplier_id) REFERENCES vt_suppliers(tenant_id,id),
 CHECK(category IN ('medicine','vaccine','supply','retail')), CHECK(min_qty>=0), CHECK(sale_price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_lots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL, lot VARCHAR(40) NOT NULL, expires_on DATE NOT NULL,
 qty DECIMAL(12,3) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,product_id,lot), INDEX(tenant_id,expires_on), FOREIGN KEY(tenant_id,product_id) REFERENCES vt_products(tenant_id,id), CHECK(qty>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_stock_movements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL, lot_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL,
 qty DECIMAL(12,3) NOT NULL, unit_cost DECIMAL(12,2) NULL, reason VARCHAR(300) NOT NULL DEFAULT '', animal_id BIGINT UNSIGNED NULL, encounter_id BIGINT UNSIGNED NULL, admission_id BIGINT UNSIGNED NULL,
 preventive_id BIGINT UNSIGNED NULL, supplier_id BIGINT UNSIGNED NULL, idempotency_key VARCHAR(80) NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,product_id,created_at), INDEX(tenant_id,encounter_id), INDEX(tenant_id,animal_id),
 FOREIGN KEY(tenant_id,product_id) REFERENCES vt_products(tenant_id,id), FOREIGN KEY(tenant_id,lot_id) REFERENCES vt_lots(tenant_id,id),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id),
 FOREIGN KEY(tenant_id,supplier_id) REFERENCES vt_suppliers(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id),
 CHECK(kind IN ('in','out','consume','loss','adjust')), CHECK(qty<>0)
) ENGINE=InnoDB;
-- Vacinas, vermífugos e outros preventivos: previsão (planned) separada da aplicação registrada (applied). Datas sempre definidas pelo veterinário.
CREATE TABLE IF NOT EXISTS vt_preventive_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, category VARCHAR(20) NOT NULL, name VARCHAR(160) NOT NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'planned', planned_on DATE NULL, applied_on DATE NULL, manufacturer VARCHAR(120) NOT NULL DEFAULT '', lot VARCHAR(40) NOT NULL DEFAULT '', lot_expires_on DATE NULL,
 product_id BIGINT UNSIGNED NULL, lot_id BIGINT UNSIGNED NULL, dose VARCHAR(40) NOT NULL DEFAULT '', next_due_on DATE NULL, professional_id BIGINT UNSIGNED NULL, encounter_id BIGINT UNSIGNED NULL,
 notes VARCHAR(500) NOT NULL DEFAULT '', cancel_reason VARCHAR(300) NOT NULL DEFAULT '', previous_id BIGINT UNSIGNED NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,animal_id,category), INDEX(tenant_id,status,planned_on), INDEX(tenant_id,next_due_on),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,product_id) REFERENCES vt_products(tenant_id,id), FOREIGN KEY(tenant_id,lot_id) REFERENCES vt_lots(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,encounter_id) REFERENCES vt_encounters(tenant_id,id),
 FOREIGN KEY(tenant_id,previous_id) REFERENCES vt_preventive_events(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(category IN ('vaccine','deworming','ectoparasite','other')), CHECK(status IN ('planned','applied','canceled')),
 CHECK(status<>'applied' OR applied_on IS NOT NULL), CHECK(status<>'planned' OR planned_on IS NOT NULL)
) ENGINE=InnoDB;
-- Fila de lembretes: sem provedor de mensagens, ficam pendentes para envio manual (WhatsApp aberto pela pessoa) e alerta interno. Nunca marcados como entregues automaticamente.
CREATE TABLE IF NOT EXISTS vt_reminders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, tutor_id BIGINT UNSIGNED NULL, kind VARCHAR(20) NOT NULL,
 source_id BIGINT UNSIGNED NOT NULL, due_on DATE NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending', dedupe_key VARCHAR(80) NOT NULL, sent_by BIGINT UNSIGNED NULL, sent_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,dedupe_key), INDEX(tenant_id,status,due_on),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id), FOREIGN KEY(sent_by) REFERENCES users(id),
 CHECK(kind IN ('preventive','appointment','return')), CHECK(status IN ('pending','sent_manual','dismissed','blocked'))
) ENGINE=InnoDB;
-- Preço por unidade (sobrepõe o preço base do serviço ou produto).
CREATE TABLE IF NOT EXISTS vt_unit_prices (
 tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, item_kind VARCHAR(10) NOT NULL, item_id BIGINT UNSIGNED NOT NULL, price DECIMAL(12,2) NOT NULL,
 updated_by BIGINT UNSIGNED NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,unit_id,item_kind,item_id),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES vt_units(tenant_id,id), FOREIGN KEY(updated_by) REFERENCES users(id), CHECK(item_kind IN ('service','product')), CHECK(price>=0)
) ENGINE=InnoDB;
-- Orçamentos versionados: cada envio congela uma revisão. Aceite não é pagamento: a cobrança é gerada à parte.
CREATE TABLE IF NOT EXISTS vt_quotes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, tutor_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL,
 title VARCHAR(160) NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'draft', revision INT UNSIGNED NOT NULL DEFAULT 1, valid_until DATE NOT NULL, subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
 discount DECIMAL(12,2) NOT NULL DEFAULT 0, discount_reason VARCHAR(300) NOT NULL DEFAULT '', discount_by BIGINT UNSIGNED NULL, total DECIMAL(12,2) NOT NULL DEFAULT 0, notes VARCHAR(1000) NOT NULL DEFAULT '',
 accepted_at DATETIME NULL, acceptance_method VARCHAR(30) NOT NULL DEFAULT '', acceptance_note VARCHAR(300) NOT NULL DEFAULT '', accepted_recorded_by BIGINT UNSIGNED NULL, closed_reason VARCHAR(300) NOT NULL DEFAULT '',
 version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status,valid_until), INDEX(tenant_id,animal_id),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id), FOREIGN KEY(tenant_id,unit_id) REFERENCES vt_units(tenant_id,id),
 FOREIGN KEY(discount_by) REFERENCES users(id), FOREIGN KEY(accepted_recorded_by) REFERENCES users(id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('draft','sent','accepted','rejected','expired','canceled')), CHECK(discount>=0 AND discount<=subtotal), CHECK(total>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_quote_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, quote_id BIGINT UNSIGNED NOT NULL, item_kind VARCHAR(10) NOT NULL, item_id BIGINT UNSIGNED NULL,
 description VARCHAR(200) NOT NULL, qty DECIMAL(12,3) NOT NULL, unit_price DECIMAL(12,2) NOT NULL, total DECIMAL(12,2) NOT NULL, position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 UNIQUE(tenant_id,id), INDEX(tenant_id,quote_id), FOREIGN KEY(tenant_id,quote_id) REFERENCES vt_quotes(tenant_id,id),
 CHECK(item_kind IN ('service','product','other')), CHECK(qty>0), CHECK(unit_price>=0), CHECK(total>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_quote_revisions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, quote_id BIGINT UNSIGNED NOT NULL, revision INT UNSIGNED NOT NULL, snapshot_json MEDIUMTEXT NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,quote_id,revision),
 FOREIGN KEY(tenant_id,quote_id) REFERENCES vt_quotes(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
-- Internação (módulo opcional, desligado por padrão): leitos são recursos do tipo bed. Sem monitoramento em tempo real nem alarmes.
CREATE TABLE IF NOT EXISTS vt_admissions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, animal_id BIGINT UNSIGNED NOT NULL, bed_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL,
 tutor_id BIGINT UNSIGNED NULL, status VARCHAR(20) NOT NULL DEFAULT 'admitted', admitted_at DATETIME NOT NULL, discharged_at DATETIME NULL, encrypted_payload MEDIUMTEXT NOT NULL,
 outcome VARCHAR(20) NOT NULL DEFAULT '', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status), INDEX(tenant_id,animal_id), INDEX(tenant_id,bed_id,status),
 FOREIGN KEY(tenant_id,animal_id) REFERENCES vt_animals(tenant_id,id), FOREIGN KEY(tenant_id,bed_id) REFERENCES vt_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES vt_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,tutor_id) REFERENCES vt_tutors(tenant_id,id), FOREIGN KEY(created_by) REFERENCES users(id),
 CHECK(status IN ('admitted','discharged','transferred','deceased'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS vt_admission_entries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, admission_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, order_id BIGINT UNSIGNED NULL,
 encrypted_payload TEXT NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', recorded_at DATETIME NOT NULL, author_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,admission_id,recorded_at), FOREIGN KEY(tenant_id,admission_id) REFERENCES vt_admissions(tenant_id,id),
 FOREIGN KEY(tenant_id,order_id) REFERENCES vt_admission_entries(tenant_id,id), FOREIGN KEY(author_id) REFERENCES users(id),
 CHECK(kind IN ('evolution','order','administration','feeding')), CHECK(status IN ('active','suspended','done'))
) ENGINE=InnoDB;
