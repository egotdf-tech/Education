CREATE TABLE IF NOT EXISTS enrollment_confirmations (
    enrollment_id BIGINT UNSIGNED PRIMARY KEY,
    basis_type ENUM('contract', 'bridge_document') NOT NULL,
    basis_number VARCHAR(80) NOT NULL,
    basis_on DATE NOT NULL,
    order_number VARCHAR(80) NOT NULL,
    order_on DATE NOT NULL,
    confirmed_by SMALLINT UNSIGNED NOT NULL,
    confirmed_at DATETIME NOT NULL,
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    FOREIGN KEY (confirmed_by) REFERENCES administrators(id)
) ENGINE=InnoDB;
