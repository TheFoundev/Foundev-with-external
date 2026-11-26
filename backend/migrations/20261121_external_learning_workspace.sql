-- External student learning workspace.
-- Apply after 20261119_external_student_project_orders.sql.

ALTER TABLE external_student_project_orders
    ADD COLUMN access_starts_at DATETIME DEFAULT NULL AFTER payment_verified_at,
    ADD COLUMN access_expires_at DATETIME DEFAULT NULL AFTER access_starts_at,
    ADD KEY idx_external_order_access (user_id, project_id, payment_status, access_expires_at);

UPDATE external_student_project_orders
SET access_starts_at = COALESCE(payment_verified_at, created_at),
    access_expires_at = DATE_ADD(COALESCE(payment_verified_at, created_at), INTERVAL 6 MONTH)
WHERE payment_status = 'paid'
  AND access_expires_at IS NULL;

ALTER TABLE project_catalogue
    ADD COLUMN learning_sequential_lock TINYINT(1) NOT NULL DEFAULT 1;

ALTER TABLE learning_content_packages
    ADD COLUMN sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER original_filename,
    ADD COLUMN extracted_path VARCHAR(500) DEFAULT NULL AFTER storage_path,
    ADD COLUMN indexed_at DATETIME DEFAULT NULL AFTER extracted_path;

CREATE TABLE learning_package_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    package_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    module_key VARCHAR(255) DEFAULT NULL,
    module_title VARCHAR(255) DEFAULT NULL,
    relative_path VARCHAR(500) NOT NULL,
    display_title VARCHAR(255) NOT NULL,
    item_kind VARCHAR(40) NOT NULL DEFAULT 'file',
    content_type VARCHAR(120) NOT NULL DEFAULT 'application/octet-stream',
    estimated_minutes SMALLINT UNSIGNED DEFAULT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    is_protected TINYINT(1) NOT NULL DEFAULT 0,
    is_available TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_learning_package_path (package_id, stable_key),
    KEY idx_learning_package_outline (package_id, module_key, sort_order),
    CONSTRAINT fk_learning_item_package FOREIGN KEY (package_id)
        REFERENCES learning_content_packages (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_item_progress (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    status ENUM('not_started','in_progress','completed') NOT NULL DEFAULT 'not_started',
    completed_at DATETIME DEFAULT NULL,
    last_position_seconds INT UNSIGNED NOT NULL DEFAULT 0,
    last_opened_at DATETIME DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_progress_item (user_id, project_id, stable_key),
    KEY idx_external_progress_project (user_id, project_id, status),
    CONSTRAINT fk_external_progress_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_progress_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_learning_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    completed_at DATETIME NOT NULL,
    minutes_learned SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_activity_item (user_id, project_id, stable_key),
    KEY idx_external_activity_date (user_id, completed_at),
    CONSTRAINT fk_external_activity_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_activity_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_learning_goals (
    user_id BIGINT UNSIGNED NOT NULL,
    daily_item_target TINYINT UNSIGNED NOT NULL DEFAULT 1,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_external_goal_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_learning_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    body TEXT NOT NULL,
    video_timestamp_seconds INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_external_note_item (user_id, project_id, stable_key(191)),
    CONSTRAINT fk_external_note_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_note_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_assignment_submissions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    submission_type ENUM('file','link','text') NOT NULL,
    file_path VARCHAR(500) DEFAULT NULL,
    original_filename VARCHAR(255) DEFAULT NULL,
    response_text TEXT DEFAULT NULL,
    status ENUM('submitted','under_review','reviewed') NOT NULL DEFAULT 'submitted',
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_assignment_submission (user_id, project_id, stable_key),
    CONSTRAINT fk_external_submission_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_submission_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_student_certificates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    certificate_code CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    issued_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_certificate_project (user_id, project_id),
    UNIQUE KEY uq_external_certificate_code (certificate_code),
    CONSTRAINT fk_external_certificate_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_certificate_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_assessment_settings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id BIGINT UNSIGNED NOT NULL,
    stable_key VARCHAR(500) NOT NULL,
    duration_minutes SMALLINT UNSIGNED DEFAULT NULL,
    deadline_at DATETIME DEFAULT NULL,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 1,
    max_violations TINYINT UNSIGNED NOT NULL DEFAULT 3,
    show_score_on_submit TINYINT(1) NOT NULL DEFAULT 0,
    log_resume_as_violation TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_assessment_key (project_id, stable_key),
    CONSTRAINT fk_external_assessment_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_assessment_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    started_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    submitted_at DATETIME DEFAULT NULL,
    status ENUM('in_progress','submitted','under_review','auto_submitted_timeout','auto_submitted_violations','closed') NOT NULL DEFAULT 'in_progress',
    submission_reason VARCHAR(40) DEFAULT NULL,
    score DECIMAL(7,2) DEFAULT NULL,
    violation_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
    active_slot BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'in_progress' THEN setting_id ELSE NULL END) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_active_attempt (user_id, active_slot),
    KEY idx_external_attempt_assessment (setting_id, user_id, started_at),
    CONSTRAINT fk_external_attempt_setting FOREIGN KEY (setting_id) REFERENCES external_assessment_settings (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_attempt_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_attempt_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_assessment_answers (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    attempt_id BIGINT UNSIGNED NOT NULL,
    question_id VARCHAR(191) NOT NULL,
    answer_json LONGTEXT NOT NULL CHECK (JSON_VALID(answer_json)),
    flagged TINYINT(1) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_attempt_question (attempt_id, question_id),
    CONSTRAINT fk_external_answer_attempt FOREIGN KEY (attempt_id) REFERENCES external_assessment_attempts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE external_assessment_violations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    attempt_id BIGINT UNSIGNED NOT NULL,
    violation_type VARCHAR(40) NOT NULL,
    occurred_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_external_violation_attempt (attempt_id, occurred_at),
    CONSTRAINT fk_external_violation_attempt FOREIGN KEY (attempt_id) REFERENCES external_assessment_attempts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
