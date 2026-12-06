CREATE TABLE IF NOT EXISTS patient_notes (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, patient_id BIGINT UNSIGNED NOT NULL, professional_id BIGINT UNSIGNED NOT NULL,
 note_date DATE NOT NULL, encrypted_payload MEDIUMTEXT NOT NULL, deleted_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(tenant_id,id), INDEX patient_notes_patient (tenant_id,patient_id,note_date),
 FOREIGN KEY(tenant_id,patient_id) REFERENCES patients(tenant_id,id), FOREIGN KEY(tenant_id,professional_id) REFERENCES tenant_users(tenant_id,user_id)
) ENGINE=InnoDB;
