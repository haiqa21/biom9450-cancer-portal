
ALTER TABLE patients
    ADD COLUMN ai_data_consent   TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN ai_report_consent TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE appointments (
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
