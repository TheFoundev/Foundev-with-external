-- Local/staff-provisioned learning test access. This is separate from payment orders.
CREATE TABLE external_student_learning_test_access (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    label VARCHAR(100) NOT NULL DEFAULT 'Test access',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_learning_test_access (user_id, project_id),
    KEY idx_external_learning_test_expiry (user_id, expires_at),
    CONSTRAINT fk_external_test_access_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_test_access_project FOREIGN KEY (project_id) REFERENCES project_catalogue (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
