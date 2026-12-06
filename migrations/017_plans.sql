-- Planos personalizados: preços versionados, política de descontos, orçamentos, assinaturas combinadas, faturas e direitos de acesso.
-- Aditiva: não altera tokens, pagamentos do Therapy nem tabelas dos produtos. Nenhum preço é inserido aqui (aprovação comercial obrigatória).
CREATE TABLE IF NOT EXISTS plan_prices (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product VARCHAR(30) NOT NULL, monthly_cents INT UNSIGNED NOT NULL,
 currency CHAR(3) NOT NULL DEFAULT 'BRL', visible TINYINT(1) NOT NULL DEFAULT 1, eligible TINYINT(1) NOT NULL DEFAULT 1,
 valid_from DATETIME NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(created_by) REFERENCES users(id), INDEX(product,valid_from),
 CHECK(monthly_cents>0), CHECK(currency='BRL')
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_policies (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, annual_bp SMALLINT UNSIGNED NOT NULL, valid_from DATETIME NOT NULL,
 quote_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60, renewal_days SMALLINT UNSIGNED NOT NULL DEFAULT 7, grace_days SMALLINT UNSIGNED NOT NULL DEFAULT 7,
 renewal_text VARCHAR(1000) NOT NULL, note VARCHAR(300) NOT NULL DEFAULT '', created_by BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(created_by) REFERENCES users(id), INDEX(valid_from),
 CHECK(annual_bp<=3000), CHECK(quote_minutes BETWEEN 10 AND 10080), CHECK(renewal_days BETWEEN 1 AND 30), CHECK(grace_days<=30)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_policy_tiers (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, policy_id BIGINT UNSIGNED NOT NULL, min_qty TINYINT UNSIGNED NOT NULL,
 max_qty TINYINT UNSIGNED NOT NULL, discount_bp SMALLINT UNSIGNED NOT NULL,
 FOREIGN KEY(policy_id) REFERENCES plan_policies(id), UNIQUE(policy_id,min_qty),
 CHECK(min_qty>=1), CHECK(max_qty>=min_qty), CHECK(max_qty<=10), CHECK(discount_bp<=1500)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_quotes (
 id CHAR(32) PRIMARY KEY, owner_user_id BIGINT UNSIGNED NOT NULL, period VARCHAR(10) NOT NULL, policy_id BIGINT UNSIGNED NOT NULL,
 purpose VARCHAR(10) NOT NULL DEFAULT 'new', subscription_id BIGINT UNSIGNED NULL,
 items_count TINYINT UNSIGNED NOT NULL, subtotal_cents INT UNSIGNED NOT NULL, combo_bp SMALLINT UNSIGNED NOT NULL, annual_bp SMALLINT UNSIGNED NOT NULL,
 combo_discount_cents INT UNSIGNED NOT NULL, annual_discount_cents INT UNSIGNED NOT NULL, total_cents INT UNSIGNED NOT NULL,
 list_cents INT UNSIGNED NOT NULL, savings_cents INT UNSIGNED NOT NULL, monthly_equivalent_cents INT UNSIGNED NOT NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'open', expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(owner_user_id) REFERENCES users(id), FOREIGN KEY(policy_id) REFERENCES plan_policies(id), INDEX(owner_user_id,created_at),
 CHECK(period IN ('monthly','annual')), CHECK(purpose IN ('new','change')), CHECK(status IN ('open','used','expired')), CHECK(total_cents>0), CHECK(items_count BETWEEN 1 AND 10)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_quote_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quote_id CHAR(32) NOT NULL, product VARCHAR(30) NOT NULL, price_id BIGINT UNSIGNED NOT NULL,
 monthly_cents INT UNSIGNED NOT NULL, list_cents INT UNSIGNED NOT NULL, amount_cents INT UNSIGNED NOT NULL,
 FOREIGN KEY(quote_id) REFERENCES plan_quotes(id), FOREIGN KEY(price_id) REFERENCES plan_prices(id), UNIQUE(quote_id,product)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_subscriptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_user_id BIGINT UNSIGNED NOT NULL, org_name VARCHAR(160) NOT NULL,
 org_document VARCHAR(20) NOT NULL DEFAULT '', billing_email VARCHAR(254) NOT NULL, period VARCHAR(10) NOT NULL,
 status VARCHAR(20) NOT NULL DEFAULT 'pending', amount_cents INT UNSIGNED NOT NULL, quote_id CHAR(32) NOT NULL, policy_id BIGINT UNSIGNED NOT NULL,
 provider VARCHAR(20) NOT NULL, current_period_start DATETIME NULL, current_period_end DATETIME NULL,
 cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0, canceled_at DATETIME NULL, terms_version VARCHAR(20) NOT NULL, terms_accepted_at DATETIME NOT NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(owner_user_id) REFERENCES users(id), FOREIGN KEY(quote_id) REFERENCES plan_quotes(id), FOREIGN KEY(policy_id) REFERENCES plan_policies(id),
 INDEX(owner_user_id,status), INDEX(status,current_period_end),
 CHECK(period IN ('monthly','annual')), CHECK(status IN ('pending','active','past_due','cancel_scheduled','expired','refunded','canceled')), CHECK(amount_cents>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_subscription_items (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, subscription_id BIGINT UNSIGNED NOT NULL, product VARCHAR(30) NOT NULL,
 monthly_cents INT UNSIGNED NOT NULL, amount_cents INT UNSIGNED NOT NULL, active TINYINT(1) NOT NULL DEFAULT 1,
 added_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, removed_at DATETIME NULL,
 FOREIGN KEY(subscription_id) REFERENCES plan_subscriptions(id), INDEX(subscription_id,active), INDEX(product)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_changes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, subscription_id BIGINT UNSIGNED NOT NULL, quote_id CHAR(32) NOT NULL,
 status VARCHAR(10) NOT NULL DEFAULT 'scheduled', effective_at DATETIME NOT NULL, requested_by BIGINT UNSIGNED NOT NULL,
 accepted_at DATETIME NOT NULL, applied_at DATETIME NULL, canceled_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(subscription_id) REFERENCES plan_subscriptions(id), FOREIGN KEY(quote_id) REFERENCES plan_quotes(id), FOREIGN KEY(requested_by) REFERENCES users(id),
 INDEX(subscription_id,status), CHECK(status IN ('scheduled','applied','canceled'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_invoices (
 id CHAR(32) PRIMARY KEY, subscription_id BIGINT UNSIGNED NOT NULL, kind VARCHAR(10) NOT NULL, period_start DATETIME NULL, months TINYINT UNSIGNED NOT NULL,
 amount_cents INT UNSIGNED NOT NULL, items_json JSON NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', provider VARCHAR(20) NOT NULL,
 provider_ref VARCHAR(100) NULL, checkout_url TEXT NULL, provider_updated_at DATETIME NULL, paid_at DATETIME NULL, covered_start DATETIME NULL, covered_end DATETIME NULL,
 due_at DATETIME NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(subscription_id) REFERENCES plan_subscriptions(id), UNIQUE(provider,provider_ref), INDEX(subscription_id,status),
 CHECK(kind IN ('initial','renewal')), CHECK(months IN (1,12)), CHECK(amount_cents>0),
 CHECK(status IN ('pending','paid','failed','refunded','canceled','expired'))
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_entitlements (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, owner_user_id BIGINT UNSIGNED NOT NULL, product VARCHAR(30) NOT NULL,
 subscription_id BIGINT UNSIGNED NOT NULL, tenant_id BIGINT UNSIGNED NULL, source VARCHAR(20) NOT NULL DEFAULT 'subscription',
 valid_from DATETIME NOT NULL, valid_until DATETIME NOT NULL, revoked_at DATETIME NULL, revoke_reason VARCHAR(100) NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(owner_user_id) REFERENCES users(id), FOREIGN KEY(subscription_id) REFERENCES plan_subscriptions(id), FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 UNIQUE(subscription_id,product), INDEX(owner_user_id,product), INDEX(tenant_id), CHECK(valid_until>valid_from)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS plan_webhook_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, provider VARCHAR(20) NOT NULL, event_id VARCHAR(120) NOT NULL, event_type VARCHAR(60) NOT NULL,
 resource_id VARCHAR(100) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'received', received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, processed_at DATETIME NULL,
 UNIQUE(provider,event_id), CHECK(status IN ('received','processed','ignored','failed'))
) ENGINE=InnoDB;
-- Provedor de testes (somente environment=development): estado do lado do provedor, consultado pelo servidor como faria com o gateway real.
CREATE TABLE IF NOT EXISTS plan_sandbox_payments (
 id VARCHAR(40) PRIMARY KEY, invoice_id CHAR(32) NOT NULL, amount_cents INT UNSIGNED NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending',
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(invoice_id) REFERENCES plan_invoices(id),
 CHECK(status IN ('pending','approved','rejected','refunded'))
) ENGINE=InnoDB;
-- Política comercial inicial proposta (editável no painel): 1 sistema 0%, 2 sistemas 10%, 3 sistemas 12%, 4 a 10 sistemas 15%, anual +10%.
INSERT INTO plan_policies(annual_bp,valid_from,renewal_text,note)
 SELECT 1000,'2026-01-01 00:00:00','Mensal: renova a cada mês. Anual: valor integral a cada 12 meses. A fatura de renovação é gerada antes do vencimento e o pagamento é feito pelo link enviado. Cancelamento a qualquer momento, com acesso até o fim do período pago.','Política inicial proposta'
 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM plan_policies);
INSERT INTO plan_policy_tiers(policy_id,min_qty,max_qty,discount_bp)
 SELECT p.id,x.mn,x.mx,x.bp FROM plan_policies p JOIN (SELECT 1 mn,1 mx,0 bp UNION ALL SELECT 2,2,1000 UNION ALL SELECT 3,3,1200 UNION ALL SELECT 4,10,1500) x
 WHERE p.id=(SELECT MIN(id) FROM plan_policies) AND NOT EXISTS (SELECT 1 FROM plan_policy_tiers)
