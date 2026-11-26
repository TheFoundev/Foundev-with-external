-- Three assessment attempts, outcome based progression, and immutable certificate details.
ALTER TABLE external_assessment_settings
    MODIFY max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 3;

UPDATE external_assessment_settings SET max_attempts = 3, show_score_on_submit = 1;

ALTER TABLE external_student_certificates
    ADD COLUMN final_score DECIMAL(5,2) DEFAULT NULL AFTER issued_at,
    ADD COLUMN student_name VARCHAR(255) NOT NULL DEFAULT '' AFTER final_score,
    ADD COLUMN project_title VARCHAR(255) NOT NULL DEFAULT '' AFTER student_name;
