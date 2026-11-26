-- Assessment settings remain outside the uploaded ZIP package.
ALTER TABLE external_assessment_settings
    ADD COLUMN status ENUM('draft','upcoming','active','in_progress','submitted','under_review','completed','cancelled') NOT NULL DEFAULT 'draft' AFTER stable_key,
    ADD COLUMN available_from DATETIME DEFAULT NULL AFTER duration_minutes;

ALTER TABLE external_assessment_attempts
    MODIFY COLUMN status ENUM('in_progress','submitted','under_review','completed','auto_submitted_timeout','auto_submitted_violations','closed') NOT NULL DEFAULT 'in_progress',
    ADD COLUMN review_notes TEXT DEFAULT NULL AFTER score,
    ADD COLUMN reviewed_by_admin_id BIGINT UNSIGNED DEFAULT NULL AFTER review_notes,
    ADD COLUMN reviewed_at DATETIME DEFAULT NULL AFTER reviewed_by_admin_id,
    ADD KEY idx_external_attempt_status_time (status, ends_at);

ALTER TABLE external_assessment_violations
    ADD COLUMN details TEXT DEFAULT NULL AFTER violation_type;
