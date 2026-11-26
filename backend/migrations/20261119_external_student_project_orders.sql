CREATE TABLE IF NOT EXISTS external_student_project_orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_reference VARCHAR(64) NOT NULL,
    cashfree_order_id VARCHAR(128) DEFAULT NULL,
    cashfree_payment_id VARCHAR(128) DEFAULT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED DEFAULT NULL,
    project_title VARCHAR(200) NOT NULL,
    project_domain VARCHAR(80) NOT NULL,
    pricing_id BIGINT UNSIGNED DEFAULT NULL,
    amount DECIMAL(12,2) NOT NULL,
    currency CHAR(3) NOT NULL DEFAULT 'INR',
    payment_status ENUM('pending','paid','failed','cancelled','expired','refunded') NOT NULL DEFAULT 'pending',
    cashfree_payment_method VARCHAR(60) DEFAULT NULL,
    payment_verified_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_external_order_reference (order_reference),
    UNIQUE KEY uq_external_cashfree_order (cashfree_order_id),
    KEY idx_external_orders_user_status (user_id, payment_status, created_at),
    KEY idx_external_orders_project (project_id),
    CONSTRAINT fk_external_order_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_external_order_project FOREIGN KEY (project_id)
        REFERENCES project_catalogue (id) ON DELETE SET NULL,
    CONSTRAINT fk_external_order_pricing FOREIGN KEY (pricing_id)
        REFERENCES project_pricing (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
