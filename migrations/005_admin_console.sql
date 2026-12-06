CREATE TABLE IF NOT EXISTS admin_controls (
 id INT PRIMARY KEY, settings_json JSON NOT NULL, version INT UNSIGNED NOT NULL DEFAULT 1,
 updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(updated_by) REFERENCES users(id)
) ENGINE=InnoDB;
INSERT IGNORE INTO admin_controls(id,settings_json) VALUES (1,'{}');
CREATE TABLE IF NOT EXISTS admin_content (
 page VARCHAR(40) PRIMARY KEY, draft_json JSON NOT NULL, published_json JSON NULL,
 version INT UNSIGNED NOT NULL DEFAULT 1, updated_by BIGINT UNSIGNED NULL, published_by BIGINT UNSIGNED NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, published_at DATETIME NULL,
 FOREIGN KEY(updated_by) REFERENCES users(id), FOREIGN KEY(published_by) REFERENCES users(id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS managed_systems (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, slug VARCHAR(60) NOT NULL UNIQUE,
 name VARCHAR(100) NOT NULL, description VARCHAR(500) NOT NULL DEFAULT '',
 launch_url VARCHAR(500) NOT NULL, landing_url VARCHAR(500) NOT NULL DEFAULT '',
 status VARCHAR(20) NOT NULL DEFAULT 'active', visible TINYINT(1) NOT NULL DEFAULT 1,
 maintenance_message VARCHAR(300) NOT NULL DEFAULT 'Estamos realizando uma atualização. Tente novamente em breve.',
 version INT UNSIGNED NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 CHECK(status IN ('active','maintenance'))
) ENGINE=InnoDB;
INSERT IGNORE INTO managed_systems(slug,name,description,launch_url,landing_url) VALUES ('clinic','Sistema para Terapeutas','Agenda, pacientes, registros e financeiro em um só lugar.','sistema/','sistema-para-terapeutas/');
CREATE TABLE IF NOT EXISTS admin_invites (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, email VARCHAR(254) NOT NULL, name VARCHAR(100) NOT NULL,
 token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, accepted_at DATETIME NULL, revoked_at DATETIME NULL,
 created_by BIGINT UNSIGNED NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(created_by) REFERENCES users(id), INDEX(email,expires_at)
) ENGINE=InnoDB;
