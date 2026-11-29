-- Run once on an existing database (fresh installs get this from schema.sql).

-- Consent history used by oncologist pages, prediction code and Settings.
CREATE TABLE IF NOT EXISTS patient_consents (
    consent_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id      INT UNSIGNED NOT NULL,
    consent_type    ENUM('ai_processing', 'research', 'ai_report') NOT NULL,
    consent_status  ENUM('granted', 'denied') NOT NULL,
    recorded_by     INT UNSIGNED NULL,
    recorded_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_consents_patient
        FOREIGN KEY (patient_id) REFERENCES patients(patient_id) ON DELETE CASCADE,
    CONSTRAINT fk_consents_recorded_by
        FOREIGN KEY (recorded_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS appointments (
    appointment_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id        INT UNSIGNED NOT NULL,
    professional_id   INT UNSIGNED NULL,
    appointment_date  DATE NOT NULL,
    appointment_time  TIME NULL,
    appointment_type  VARCHAR(100) NOT NULL,
    location          VARCHAR(255) NULL,
    status            ENUM('requested', 'confirmed', 'completed', 'cancelled') NOT NULL DEFAULT 'requested',
    requested_note    VARCHAR(500) NULL,
    CONSTRAINT fk_appointments_patient
        FOREIGN KEY (patient_id) REFERENCES patients(patient_id) ON DELETE CASCADE,
    CONSTRAINT fk_appointments_professional
        FOREIGN KEY (professional_id) REFERENCES professionals(professional_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- If you already ran the earlier version of this migration, remove the
-- two columns it added (they are not used any more):
-- ALTER TABLE patients DROP COLUMN ai_data_consent, DROP COLUMN ai_report_consent;
