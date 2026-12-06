CREATE TABLE IF NOT EXISTS billing_orders (
 id CHAR(32) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, plan VARCHAR(10) NOT NULL,
 method VARCHAR(10) NOT NULL, amount_cents INT UNSIGNED NOT NULL, months SMALLINT NOT NULL,
 status VARCHAR(30) NOT NULL DEFAULT 'creating', provider_id VARCHAR(100) NULL UNIQUE,
 checkout_url TEXT NULL, pix_code TEXT NULL, pix_image MEDIUMTEXT NULL, expires_at DATETIME NULL,
 payer_email VARCHAR(254) NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, provider_updated_at DATETIME NULL,
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), INDEX(tenant_id,created_at),
 CHECK(plan IN ('monthly','annual')), CHECK(method IN ('pix','card')), CHECK(amount_cents>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS billing_payments (
 provider_id VARCHAR(100) PRIMARY KEY, order_id CHAR(32) NOT NULL, tenant_id BIGINT UNSIGNED NOT NULL,
 amount_cents INT UNSIGNED NOT NULL, status VARCHAR(30) NOT NULL, provider_updated_at DATETIME NOT NULL,
 period_start DATETIME NULL, period_end DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(order_id) REFERENCES billing_orders(id), FOREIGN KEY(tenant_id) REFERENCES tenants(id), INDEX(tenant_id,period_end)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS billing_tokens (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, token_hash CHAR(64) NOT NULL UNIQUE, prefix VARCHAR(16) NOT NULL,
 label VARCHAR(100) NOT NULL, duration VARCHAR(10) NOT NULL, max_uses INT UNSIGNED NOT NULL DEFAULT 1,
 uses INT UNSIGNED NOT NULL DEFAULT 0, redeem_until DATETIME NULL, revoked_at DATETIME NULL,
 created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(created_by) REFERENCES users(id), CHECK(duration IN ('monthly','annual','lifetime')), CHECK(max_uses>0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS billing_redemptions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, token_id BIGINT UNSIGNED NOT NULL, tenant_id BIGINT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NULL,
 UNIQUE(token_id,tenant_id), FOREIGN KEY(token_id) REFERENCES billing_tokens(id),
 FOREIGN KEY(tenant_id) REFERENCES tenants(id), FOREIGN KEY(user_id) REFERENCES users(id), INDEX(tenant_id,ends_at)
) ENGINE=InnoDB;
