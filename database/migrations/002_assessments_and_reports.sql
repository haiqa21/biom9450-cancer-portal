-- 002: tables used by the oncologist workflow (assign -> assess -> AI prediction -> report -> release)
-- and read by the researcher pages.
--
-- Run once on an existing database, after schema.sql and 001_appointments_and_ai_consent.sql:
--     C:\xampp\mysql\bin\mysql -u root cancerinsight < database\migrations\002_assessments_and_reports.sql
--
-- The oncologist pages (public/pages/oncologist/*.php) already query these three tables, but no
-- SQL file in the repository created them. The columns below are the ones those pages read and
-- write, including the report links added in the oncologist report workflow:
--     oncologist_reports.assessment_id, prediction_id (where applicable) and released_at,
--     report_status 'draft' (being prepared) -> 'released' (released to the patient).
-- Every CREATE uses IF NOT EXISTS, so on a database that already has a table this file changes nothing.
-- If yours is an older oncologist_reports without assessment_id / prediction_id / released_at,
-- run the ALTER TABLE at the bottom instead.

USE cancerinsight;

-- Which oncologist looks after which patient (set when an oncologist registers a patient)
CREATE TABLE IF NOT EXISTS oncologist_patients (
    user_id            INT UNSIGNED NOT NULL,
    patient_id         INT UNSIGNED NOT NULL,
    assignment_status  ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    assigned_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, patient_id),
    CONSTRAINT fk_op_user
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_op_patient
        FOREIGN KEY (patient_id) REFERENCES patients(patient_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- The oncologist's own initial call and reasoning, recorded before looking at the AI prediction
CREATE TABLE IF NOT EXISTS clinician_assessments (
    assessment_id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id            INT UNSIGNED NOT NULL,
    user_id               INT UNSIGNED NOT NULL,
    cancer_type_id        INT UNSIGNED NOT NULL,
    assessment_reasoning  TEXT NOT NULL,
    supporting_findings   TEXT NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ca_patient_user (patient_id, user_id),
    CONSTRAINT fk_ca_patient
        FOREIGN KEY (patient_id) REFERENCES patients(patient_id) ON DELETE CASCADE,
    CONSTRAINT fk_ca_user
        FOREIGN KEY (user_id) REFERENCES users(user_id),
    CONSTRAINT fk_ca_cancer_type
        FOREIGN KEY (cancer_type_id) REFERENCES cancer_types(cancer_type_id)
) ENGINE=InnoDB;

-- The oncologist's report: drafted, then released to the patient.
-- Linked to the clinical assessment and the AI prediction where applicable
-- (prediction_id stays NULL when the patient said no to AI).
CREATE TABLE IF NOT EXISTS oncologist_reports (
    report_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id         INT UNSIGNED NOT NULL,
    patient_id      INT UNSIGNED NOT NULL,
    assessment_id   INT UNSIGNED NULL,
    prediction_id   INT UNSIGNED NULL,
    report_title    VARCHAR(200) NOT NULL,
    report_summary  TEXT NULL,
    report_status   ENUM('draft', 'released') NOT NULL DEFAULT 'draft',
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    released_at     TIMESTAMP NULL,
    INDEX idx_or_prediction (prediction_id),
    INDEX idx_or_patient (patient_id),
    CONSTRAINT fk_or_user
        FOREIGN KEY (user_id) REFERENCES users(user_id),
    CONSTRAINT fk_or_patient
        FOREIGN KEY (patient_id) REFERENCES patients(patient_id) ON DELETE CASCADE,
    CONSTRAINT fk_or_assessment
        FOREIGN KEY (assessment_id) REFERENCES clinician_assessments(assessment_id) ON DELETE SET NULL,
    CONSTRAINT fk_report_prediction
        FOREIGN KEY (prediction_id) REFERENCES predictions(prediction_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- For an older oncologist_reports created without the links (run only if you need it):
-- ALTER TABLE oncologist_reports
--     ADD COLUMN assessment_id INT UNSIGNED NULL AFTER patient_id,
--     ADD COLUMN prediction_id INT UNSIGNED NULL AFTER assessment_id,
--     ADD COLUMN released_at TIMESTAMP NULL AFTER created_at,
--     ADD CONSTRAINT fk_or_assessment
--         FOREIGN KEY (assessment_id) REFERENCES clinician_assessments(assessment_id) ON DELETE SET NULL,
--     ADD CONSTRAINT fk_report_prediction
--         FOREIGN KEY (prediction_id) REFERENCES predictions(prediction_id) ON DELETE SET NULL;
