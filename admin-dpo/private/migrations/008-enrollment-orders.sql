CREATE TABLE IF NOT EXISTS enrollment_order_sequences (
    order_year SMALLINT UNSIGNED PRIMARY KEY,
    last_number INT UNSIGNED NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS enrollment_orders (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    order_year SMALLINT UNSIGNED NOT NULL,
    sequence_number INT UNSIGNED NOT NULL,
    order_on DATE NOT NULL,
    status ENUM('registered', 'signed', 'cancelled') NOT NULL DEFAULT 'registered',
    snapshot JSON NOT NULL,
    request_key CHAR(48) CHARACTER SET ascii NOT NULL,
    created_by SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    signed_pdf MEDIUMBLOB NULL,
    UNIQUE (order_year, sequence_number),
    UNIQUE (request_key),
    FOREIGN KEY (group_id) REFERENCES training_groups(id),
    FOREIGN KEY (created_by) REFERENCES administrators(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS enrollment_order_members (
    order_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    active_enrollment_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (order_id, enrollment_id),
    UNIQUE (active_enrollment_id),
    FOREIGN KEY (order_id) REFERENCES enrollment_orders(id),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    FOREIGN KEY (active_enrollment_id) REFERENCES enrollments(id),
    CHECK (active_enrollment_id IS NULL OR active_enrollment_id = enrollment_id)
) ENGINE=InnoDB;
