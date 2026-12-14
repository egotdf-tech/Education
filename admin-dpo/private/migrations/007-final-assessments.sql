CREATE TABLE IF NOT EXISTS final_assessments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    attempt_no INT UNSIGNED NOT NULL,
    assessed_on DATE NOT NULL,
    result ENUM('passed', 'failed', 'absent') NOT NULL,
    basis VARCHAR(180) NOT NULL,
    recorded_by SMALLINT UNSIGNED NOT NULL,
    recorded_at DATETIME NOT NULL,
    request_key CHAR(48) CHARACTER SET ascii NOT NULL,
    UNIQUE (enrollment_id, attempt_no),
    UNIQUE (request_key),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    FOREIGN KEY (recorded_by) REFERENCES administrators(id)
) ENGINE=InnoDB;
