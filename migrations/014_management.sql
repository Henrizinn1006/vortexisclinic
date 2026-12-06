-- Vortexis Management (gestão administrativa multiespecialidade). Tabelas exclusivas mg_*, aditivas e reversíveis
-- (docs/management/ROLLBACK.sql). Reaproveita do núcleo: users, tenants (product='management'), user_sessions, audit_logs,
-- billing_* (assinatura SaaS, tokens) e managed_systems. Não replica prontuários: produtos clínicos vinculados são lidos
-- por projeções administrativas (Integrations.php), nunca copiados. Moeda em DECIMAL(12,2) BRL, datas e horas em UTC.
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url,status,visible)
VALUES ('management','Vortexis Management','Unidades, equipe, agenda integrada, recepção, salas e recursos, financeiro, repasses, estoque e indicadores para clínicas de uma ou várias especialidades.','management/','vortexis-management/','active',0);

CREATE TABLE IF NOT EXISTS mg_settings (
 tenant_id BIGINT UNSIGNED PRIMARY KEY, settings_json JSON NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_units (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, address VARCHAR(300) NOT NULL DEFAULT '',
 phone VARCHAR(40) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_memberships (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 council VARCHAR(30) NOT NULL DEFAULT '', professional_registration VARCHAR(80) NOT NULL DEFAULT '', bond VARCHAR(20) NOT NULL DEFAULT 'autonomo',
 all_units TINYINT(1) NOT NULL DEFAULT 1, permissions_json JSON NULL, status VARCHAR(20) NOT NULL DEFAULT 'active', suspended_reason VARCHAR(300) NOT NULL DEFAULT '',
 invited_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id), INDEX(user_id,status), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id),
 CHECK(role IN ('owner','manager','reception','finance','professional','auditor')), CHECK(status IN ('active','suspended','inactive')),
 CHECK(bond IN ('clt','autonomo','socio','pj','residente','outro'))
) ENGINE=InnoDB;
-- Escopo por unidade: vazio + all_units=1 = todas as unidades.
CREATE TABLE IF NOT EXISTS mg_membership_units (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,user_id,unit_id),
 FOREIGN KEY(tenant_id,user_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id)
) ENGINE=InnoDB;
-- Convite por link temporário de uso único (somente o hash do token é guardado).
CREATE TABLE IF NOT EXISTS mg_invites (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, email VARCHAR(254) NOT NULL, role VARCHAR(20) NOT NULL, is_professional TINYINT(1) NOT NULL DEFAULT 0,
 units_json JSON NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL, used_by BIGINT UNSIGNED NULL, revoked_at DATETIME NULL,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,email),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(role IN ('manager','reception','finance','professional','auditor'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_specialties (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, product VARCHAR(30) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_professional_specialties (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, specialty_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(tenant_id,user_id,specialty_id),
 FOREIGN KEY(tenant_id,user_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,specialty_id) REFERENCES mg_specialties(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_holidays (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL, holiday_on DATE NOT NULL, name VARCHAR(120) NOT NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,holiday_on), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id)
) ENGINE=InnoDB;
-- Horários: unidade (user_id NULL) ou profissional em uma unidade.
CREATE TABLE IF NOT EXISTS mg_work_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NULL, weekday TINYINT UNSIGNED NOT NULL,
 start_time TIME NOT NULL, end_time TIME NOT NULL, UNIQUE(tenant_id,id), INDEX(tenant_id,unit_id,user_id,weekday),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_services (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, specialty_id BIGINT UNSIGNED NULL, name VARCHAR(120) NOT NULL, duration_minutes SMALLINT UNSIGNED NOT NULL,
 interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0, base_price DECIMAL(12,2) NOT NULL DEFAULT 0, requires_room TINYINT(1) NOT NULL DEFAULT 1, active TINYINT(1) NOT NULL DEFAULT 1,
 version INT UNSIGNED NOT NULL DEFAULT 1, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,specialty_id) REFERENCES mg_specialties(tenant_id,id),
 CHECK(duration_minutes BETWEEN 5 AND 720), CHECK(base_price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_insurers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, registry VARCHAR(30) NOT NULL DEFAULT '', payment_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
 active TINYINT(1) NOT NULL DEFAULT 1, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
-- Tabela de preços: a regra mais específica vigente vence (profissional+unidade+convênio > ... > preço base do serviço).
CREATE TABLE IF NOT EXISTS mg_prices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL,
 insurer_id BIGINT UNSIGNED NULL, price DECIMAL(12,2) NOT NULL, valid_from DATE NOT NULL, valid_until DATE NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,service_id,valid_from), FOREIGN KEY(tenant_id,service_id) REFERENCES mg_services(tenant_id,id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id),
 FOREIGN KEY(tenant_id,insurer_id) REFERENCES mg_insurers(tenant_id,id), CHECK(price>=0), CHECK(valid_until IS NULL OR valid_until>=valid_from)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_resources (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, name VARCHAR(100) NOT NULL,
 capacity TINYINT UNSIGNED NOT NULL DEFAULT 1, availability VARCHAR(20) NOT NULL DEFAULT 'available', maintenance_until DATE NULL, next_maintenance_on DATE NULL, notes VARCHAR(300) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,unit_id,kind,name), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id),
 CHECK(kind IN ('room','equipment')), CHECK(capacity BETWEEN 1 AND 50), CHECK(availability IN ('available','maintenance','unavailable'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_resource_hours (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, weekday TINYINT UNSIGNED NOT NULL, start_time TIME NOT NULL, end_time TIME NOT NULL,
 UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id,weekday), FOREIGN KEY(tenant_id,resource_id) REFERENCES mg_resources(tenant_id,id), CHECK(weekday BETWEEN 0 AND 6), CHECK(end_time>start_time)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_resource_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, resource_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(20) NOT NULL, note VARCHAR(500) NOT NULL DEFAULT '',
 actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,resource_id),
 FOREIGN KEY(tenant_id,resource_id) REFERENCES mg_resources(tenant_id,id), CHECK(kind IN ('maintenance','unavailable','available','note'))
) ENGINE=InnoDB;
-- Paciente administrativo: só o necessário para agenda e cobrança. Nada clínico.
CREATE TABLE IF NOT EXISTS mg_patients (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, birth_date DATE NULL, phone VARCHAR(40) NOT NULL DEFAULT '',
 email VARCHAR(254) NOT NULL DEFAULT '', document VARCHAR(20) NOT NULL DEFAULT '', insurer_id BIGINT UNSIGNED NULL, insurer_card VARCHAR(40) NOT NULL DEFAULT '',
 contact_preference VARCHAR(20) NOT NULL DEFAULT 'whatsapp', status VARCHAR(20) NOT NULL DEFAULT 'active', version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES mg_insurers(tenant_id,id),
 CHECK(status IN ('active','archived')), CHECK(contact_preference IN ('whatsapp','telefone','email','nenhum'))
) ENGINE=InnoDB;
-- Fonte canônica dos atendimentos criados no Management (os dos produtos clínicos ficam nos produtos e são lidos por adaptador).
CREATE TABLE IF NOT EXISTS mg_appointments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, uid CHAR(26) NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT 'appointment', series_key CHAR(26) NULL,
 unit_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NOT NULL, specialty_id BIGINT UNSIGNED NULL, service_id BIGINT UNSIGNED NULL,
 room_id BIGINT UNSIGNED NULL, equipment_id BIGINT UNSIGNED NULL, insurer_id BIGINT UNSIGNED NULL, package_id BIGINT UNSIGNED NULL,
 start_at DATETIME NOT NULL, end_at DATETIME NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'requested', is_fit_in TINYINT(1) NOT NULL DEFAULT 0, arrived_at DATETIME NULL,
 price DECIMAL(12,2) NOT NULL DEFAULT 0, admin_note VARCHAR(300) NOT NULL DEFAULT '', rescheduled_from_id BIGINT UNSIGNED NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(uid), INDEX(tenant_id,start_at), INDEX(tenant_id,professional_id,start_at), INDEX(tenant_id,room_id,start_at), INDEX(tenant_id,unit_id,start_at), INDEX(tenant_id,series_key),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES mg_patients(tenant_id,id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,specialty_id) REFERENCES mg_specialties(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES mg_services(tenant_id,id), FOREIGN KEY(tenant_id,room_id) REFERENCES mg_resources(tenant_id,id),
 FOREIGN KEY(tenant_id,equipment_id) REFERENCES mg_resources(tenant_id,id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES mg_insurers(tenant_id,id),
 CHECK(end_at>start_at), CHECK(kind IN ('appointment','block')), CHECK(price>=0),
 CHECK(status IN ('requested','confirmed','waiting','in_service','completed','no_show','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_appointment_status_history (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, from_status VARCHAR(20) NULL, to_status VARCHAR(20) NOT NULL,
 action VARCHAR(30) NOT NULL, reason VARCHAR(300) NOT NULL DEFAULT '', actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,appointment_id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES mg_appointments(tenant_id,id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_waitlist (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL, specialty_id BIGINT UNSIGNED NULL,
 professional_id BIGINT UNSIGNED NULL, priority VARCHAR(10) NOT NULL DEFAULT 'normal', preference VARCHAR(300) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'waiting',
 appointment_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES mg_patients(tenant_id,id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id),
 FOREIGN KEY(tenant_id,specialty_id) REFERENCES mg_specialties(tenant_id,id), CHECK(priority IN ('low','normal','high')), CHECK(status IN ('waiting','scheduled','canceled'))
) ENGINE=InnoDB;
-- Encaminhamento interno entre especialidades: administrativo, não concede acesso a dados clínicos.
CREATE TABLE IF NOT EXISTS mg_referrals (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, from_professional_id BIGINT UNSIGNED NOT NULL, to_specialty_id BIGINT UNSIGNED NOT NULL,
 to_professional_id BIGINT UNSIGNED NULL, priority VARCHAR(10) NOT NULL DEFAULT 'normal', note VARCHAR(300) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'open', appointment_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,status), FOREIGN KEY(tenant_id,patient_id) REFERENCES mg_patients(tenant_id,id), FOREIGN KEY(tenant_id,to_specialty_id) REFERENCES mg_specialties(tenant_id,id),
 FOREIGN KEY(tenant_id,from_professional_id) REFERENCES mg_memberships(tenant_id,user_id), CHECK(status IN ('open','scheduled','declined','canceled')), CHECK(priority IN ('low','normal','high'))
) ENGINE=InnoDB;
-- Vínculo verificado com o ambiente de um produto especializado (mesma pessoa gestora nos dois). Leitura de projeções administrativas.
CREATE TABLE IF NOT EXISTS mg_product_links (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, product VARCHAR(30) NOT NULL, product_tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL,
 specialty_id BIGINT UNSIGNED NULL, include_finance TINYINT(1) NOT NULL DEFAULT 1, status VARCHAR(20) NOT NULL DEFAULT 'active', linked_by BIGINT UNSIGNED NOT NULL, revoked_at DATETIME NULL, revoked_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,product,product_tenant_id), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 FOREIGN KEY(product_tenant_id) REFERENCES tenants(id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,specialty_id) REFERENCES mg_specialties(tenant_id,id),
 CHECK(status IN ('active','revoked'))
) ENGINE=InnoDB;

-- ---------- Financeiro ----------
CREATE TABLE IF NOT EXISTS mg_cost_centers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(100) NOT NULL, unit_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_categories (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(10) NOT NULL, name VARCHAR(100) NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,kind,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(kind IN ('income','expense'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_suppliers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, name VARCHAR(160) NOT NULL, document VARCHAR(20) NOT NULL DEFAULT '', contact VARCHAR(200) NOT NULL DEFAULT '',
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,name), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_package_plans (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL, name VARCHAR(120) NOT NULL, sessions SMALLINT UNSIGNED NOT NULL,
 price DECIMAL(12,2) NOT NULL, validity_days SMALLINT UNSIGNED NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1, UNIQUE(tenant_id,id), UNIQUE(tenant_id,name),
 FOREIGN KEY(tenant_id,service_id) REFERENCES mg_services(tenant_id,id), CHECK(sessions BETWEEN 1 AND 200), CHECK(price>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_packages (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, plan_id BIGINT UNSIGNED NOT NULL, service_id BIGINT UNSIGNED NOT NULL,
 sessions SMALLINT UNSIGNED NOT NULL, used SMALLINT UNSIGNED NOT NULL DEFAULT 0, price DECIMAL(12,2) NOT NULL, expires_on DATE NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'active',
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,patient_id),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES mg_patients(tenant_id,id), FOREIGN KEY(tenant_id,plan_id) REFERENCES mg_package_plans(tenant_id,id),
 CHECK(used<=sessions), CHECK(status IN ('active','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_package_usage (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, package_id BIGINT UNSIGNED NOT NULL, appointment_id BIGINT UNSIGNED NOT NULL, reversed_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,appointment_id),
 FOREIGN KEY(tenant_id,package_id) REFERENCES mg_packages(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES mg_appointments(tenant_id,id)
) ENGINE=InnoDB;
-- Lançamento a receber. Competência, vencimento e liquidação separados. Nunca apagado: cancelamento e correções por movimento.
CREATE TABLE IF NOT EXISTS mg_billing_entries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NULL, appointment_id BIGINT UNSIGNED NULL,
 package_id BIGINT UNSIGNED NULL, service_id BIGINT UNSIGNED NULL, professional_id BIGINT UNSIGNED NULL, insurer_id BIGINT UNSIGNED NULL, category_id BIGINT UNSIGNED NULL, cost_center_id BIGINT UNSIGNED NULL,
 description VARCHAR(200) NOT NULL, currency CHAR(3) NOT NULL DEFAULT 'BRL', gross DECIMAL(12,2) NOT NULL, discount DECIMAL(12,2) NOT NULL DEFAULT 0, surcharge DECIMAL(12,2) NOT NULL DEFAULT 0,
 amount DECIMAL(12,2) NOT NULL, competence_date DATE NOT NULL, due_date DATE NOT NULL, settled_on DATE NULL, installment_no SMALLINT UNSIGNED NOT NULL DEFAULT 1, installments SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 group_key CHAR(26) NULL, status VARCHAR(20) NOT NULL DEFAULT 'open', canceled_at DATETIME NULL, cancel_reason VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,due_date), INDEX(tenant_id,competence_date), INDEX(tenant_id,unit_id,status), UNIQUE(tenant_id,appointment_id,installment_no),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,patient_id) REFERENCES mg_patients(tenant_id,id), FOREIGN KEY(tenant_id,appointment_id) REFERENCES mg_appointments(tenant_id,id),
 FOREIGN KEY(tenant_id,service_id) REFERENCES mg_services(tenant_id,id), FOREIGN KEY(tenant_id,insurer_id) REFERENCES mg_insurers(tenant_id,id),
 FOREIGN KEY(tenant_id,category_id) REFERENCES mg_categories(tenant_id,id), FOREIGN KEY(tenant_id,cost_center_id) REFERENCES mg_cost_centers(tenant_id,id),
 CHECK(currency='BRL'), CHECK(gross>=0), CHECK(discount>=0), CHECK(surcharge>=0), CHECK(amount=gross-discount+surcharge), CHECK(amount>=0), CHECK(status IN ('open','partial','paid','canceled'))
) ENGINE=InnoDB;
-- Pagamento recebido. Estorno é um movimento compensatório (amount negativo, reversal_of_id), nunca edição ou exclusão.
CREATE TABLE IF NOT EXISTS mg_payments (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL, fee DECIMAL(12,2) NOT NULL DEFAULT 0,
 method VARCHAR(20) NOT NULL, paid_on DATE NOT NULL, reference VARCHAR(120) NOT NULL DEFAULT '', idempotency_key VARCHAR(80) NOT NULL, request_hash CHAR(64) NOT NULL,
 reversal_of_id BIGINT UNSIGNED NULL, reversal_reason VARCHAR(300) NOT NULL DEFAULT '', source VARCHAR(20) NOT NULL DEFAULT 'manual', reconciled_at DATETIME NULL, reconciled_by BIGINT UNSIGNED NULL,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), UNIQUE(tenant_id,reversal_of_id), INDEX(tenant_id,paid_on), INDEX(tenant_id,unit_id,paid_on),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,reversal_of_id) REFERENCES mg_payments(tenant_id,id),
 CHECK(amount<>0), CHECK(fee>=0), CHECK(method IN ('pix','dinheiro','debito','credito','boleto','transferencia','convenio','gateway')), CHECK(source IN ('manual','webhook'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_payment_allocations (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, payment_id BIGINT UNSIGNED NOT NULL, entry_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(12,2) NOT NULL,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,payment_id,entry_id), INDEX(tenant_id,entry_id), FOREIGN KEY(tenant_id,payment_id) REFERENCES mg_payments(tenant_id,id),
 FOREIGN KEY(tenant_id,entry_id) REFERENCES mg_billing_entries(tenant_id,id), CHECK(amount<>0)
) ENGINE=InnoDB;
-- Webhooks de gateway: idempotentes pelo id do evento. Estorno antes da confirmação recebe 409 e é reprocessado na retentativa do gateway.
CREATE TABLE IF NOT EXISTS mg_webhook_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, provider VARCHAR(30) NOT NULL, event_id VARCHAR(120) NOT NULL, kind VARCHAR(40) NOT NULL,
 entry_id BIGINT UNSIGNED NULL, occurred_at DATETIME NOT NULL, payload_hash CHAR(64) NOT NULL, status VARCHAR(20) NOT NULL, detail VARCHAR(300) NOT NULL DEFAULT '', payment_id BIGINT UNSIGNED NULL,
 received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), UNIQUE(tenant_id,provider,event_id), INDEX(tenant_id,entry_id,occurred_at),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), CHECK(status IN ('processed','ignored','rejected'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_recurring_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 day_of_month TINYINT UNSIGNED NOT NULL, category_id BIGINT UNSIGNED NULL, cost_center_id BIGINT UNSIGNED NULL, supplier_id BIGINT UNSIGNED NULL, starts_on DATE NOT NULL, ends_on DATE NULL,
 last_generated DATE NULL, active TINYINT(1) NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, UNIQUE(tenant_id,id),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,category_id) REFERENCES mg_categories(tenant_id,id), FOREIGN KEY(tenant_id,cost_center_id) REFERENCES mg_cost_centers(tenant_id,id),
 CHECK(amount>0), CHECK(day_of_month BETWEEN 1 AND 28)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_expenses (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'BRL', category_id BIGINT UNSIGNED NULL, cost_center_id BIGINT UNSIGNED NULL, supplier_id BIGINT UNSIGNED NULL, recurring_id BIGINT UNSIGNED NULL,
 competence_date DATE NOT NULL, due_date DATE NOT NULL, paid_on DATE NULL, method VARCHAR(20) NULL, status VARCHAR(20) NOT NULL DEFAULT 'open', cancel_reason VARCHAR(300) NOT NULL DEFAULT '',
 reconciled_at DATETIME NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,recurring_id,competence_date), INDEX(tenant_id,due_date), INDEX(tenant_id,unit_id,competence_date),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,category_id) REFERENCES mg_categories(tenant_id,id),
 FOREIGN KEY(tenant_id,cost_center_id) REFERENCES mg_cost_centers(tenant_id,id), FOREIGN KEY(tenant_id,supplier_id) REFERENCES mg_suppliers(tenant_id,id),
 FOREIGN KEY(tenant_id,recurring_id) REFERENCES mg_recurring_expenses(tenant_id,id), CHECK(currency='BRL'), CHECK(amount>0), CHECK(status IN ('open','paid','canceled'))
) ENGINE=InnoDB;

-- ---------- Repasses ----------
CREATE TABLE IF NOT EXISTS mg_payout_rules (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL, service_id BIGINT UNSIGNED NULL,
 kind VARCHAR(10) NOT NULL, value DECIMAL(12,4) NOT NULL, base VARCHAR(10) NOT NULL, deduct_fees TINYINT(1) NOT NULL DEFAULT 0, valid_from DATE NOT NULL, valid_until DATE NULL,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,valid_from),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), FOREIGN KEY(tenant_id,service_id) REFERENCES mg_services(tenant_id,id),
 CHECK(kind IN ('fixed','percent')), CHECK(base IN ('gross','net','received')), CHECK(value>=0), CHECK(kind<>'percent' OR value<=100), CHECK(valid_until IS NULL OR valid_until>=valid_from)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_payout_batches (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NULL, period_from DATE NOT NULL, period_to DATE NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'open', total DECIMAL(12,2) NOT NULL DEFAULT 0, closed_by BIGINT UNSIGNED NULL, closed_at DATETIME NULL, approved_by BIGINT UNSIGNED NULL, approved_at DATETIME NULL,
 paid_on DATE NULL, expense_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX(tenant_id,professional_id,period_from), FOREIGN KEY(tenant_id,professional_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id),
 CHECK(period_to>=period_from), CHECK(status IN ('open','closed','approved','paid','canceled'))
) ENGINE=InnoDB;
-- Item de repasse com a regra congelada (rule_snapshot). source_key único evita duplicidade em reprocessamentos.
CREATE TABLE IF NOT EXISTS mg_payout_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, source_key VARCHAR(80) NOT NULL,
 appointment_id BIGINT UNSIGNED NULL, entry_id BIGINT UNSIGNED NULL, payment_id BIGINT UNSIGNED NULL, rule_id BIGINT UNSIGNED NULL, rule_snapshot JSON NOT NULL, reference_date DATE NOT NULL,
 base_amount DECIMAL(12,2) NOT NULL, amount DECIMAL(12,2) NOT NULL, batch_id BIGINT UNSIGNED NULL, note VARCHAR(300) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,source_key), INDEX(tenant_id,professional_id,reference_date), INDEX(tenant_id,batch_id),
 FOREIGN KEY(tenant_id,professional_id) REFERENCES mg_memberships(tenant_id,user_id), FOREIGN KEY(tenant_id,batch_id) REFERENCES mg_payout_batches(tenant_id,id)
) ENGINE=InnoDB;

-- ---------- Estoque ----------
CREATE TABLE IF NOT EXISTS mg_inventory_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, sku VARCHAR(40) NOT NULL, name VARCHAR(160) NOT NULL, measure_unit VARCHAR(20) NOT NULL,
 min_qty DECIMAL(12,3) NOT NULL DEFAULT 0, tracks_lots TINYINT(1) NOT NULL DEFAULT 0, supplier_id BIGINT UNSIGNED NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,sku), FOREIGN KEY(tenant_id,supplier_id) REFERENCES mg_suppliers(tenant_id,id), CHECK(min_qty>=0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_inventory_balances (
 tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, lot VARCHAR(40) NOT NULL DEFAULT '', expires_on DATE NULL, qty DECIMAL(12,3) NOT NULL DEFAULT 0,
 PRIMARY KEY(tenant_id,item_id,unit_id,lot), FOREIGN KEY(tenant_id,item_id) REFERENCES mg_inventory_items(tenant_id,id), FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_stock_movements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, item_id BIGINT UNSIGNED NOT NULL, unit_id BIGINT UNSIGNED NOT NULL, lot VARCHAR(40) NOT NULL DEFAULT '',
 kind VARCHAR(20) NOT NULL, qty DECIMAL(12,3) NOT NULL, unit_cost DECIMAL(12,2) NULL, reason VARCHAR(300) NOT NULL DEFAULT '', origin VARCHAR(120) NOT NULL DEFAULT '', transfer_key CHAR(26) NULL,
 idempotency_key VARCHAR(80) NULL, actor_id BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,idempotency_key), INDEX(tenant_id,item_id,created_at), FOREIGN KEY(tenant_id,item_id) REFERENCES mg_inventory_items(tenant_id,id),
 FOREIGN KEY(tenant_id,unit_id) REFERENCES mg_units(tenant_id,id), CHECK(kind IN ('in','out','transfer_out','transfer_in','adjust')), CHECK(qty<>0)
) ENGINE=InnoDB;

-- ---------- Notificações, exportações e alertas ----------
CREATE TABLE IF NOT EXISTS mg_notification_jobs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(40) NOT NULL, channel VARCHAR(20) NOT NULL DEFAULT 'internal', dedupe_key VARCHAR(120) NOT NULL,
 payload_json JSON NOT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending', attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_error VARCHAR(300) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, sent_at DATETIME NULL,
 UNIQUE(tenant_id,id), UNIQUE(tenant_id,dedupe_key), INDEX(status,next_attempt_at), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK(channel IN ('internal','email','whatsapp')), CHECK(status IN ('pending','sent','failed','skipped'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_exports (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(40) NOT NULL, format VARCHAR(5) NOT NULL, params_json JSON NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
 expires_at DATETIME NOT NULL, downloads TINYINT UNSIGNED NOT NULL DEFAULT 0, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(created_by) REFERENCES users(id), CHECK(format IN ('csv','pdf'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS mg_alert_dismissals (
 tenant_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL, alert_key VARCHAR(160) NOT NULL, dismissed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id,user_id,alert_key), FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;
