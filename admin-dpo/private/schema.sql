CREATE TABLE administrators (
    id SMALLINT UNSIGNED PRIMARY KEY,
    login VARCHAR(60) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    bucket BINARY(32) PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX (expires_at)
) ENGINE=InnoDB;

CREATE TABLE students (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(180) NOT NULL,
    birth_date DATE NOT NULL,
    INDEX (full_name, birth_date)
) ENGINE=InnoDB;

CREATE TABLE education_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id BIGINT UNSIGNED NOT NULL,
    level ENUM('vocational', 'higher') NOT NULL,
    education_status ENUM('completed', 'in_progress') NOT NULL,
    verified_at DATETIME NOT NULL,
    verified_by SMALLINT UNSIGNED NOT NULL,
    FOREIGN KEY (student_id) REFERENCES students(id),
    FOREIGN KEY (verified_by) REFERENCES administrators(id),
    UNIQUE (student_id, id)
) ENGINE=InnoDB;

CREATE TABLE programs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE program_revisions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    program_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    kind ENUM('advanced', 'retraining') NOT NULL,
    hours SMALLINT UNSIGNED NOT NULL,
    approved_on DATE NOT NULL,
    UNIQUE (program_id, revision),
    FOREIGN KEY (program_id) REFERENCES programs(id)
) ENGINE=InnoDB;

CREATE TABLE training_groups (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    revision_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(40) NOT NULL UNIQUE,
    starts_on DATE NOT NULL,
    ends_on DATE NOT NULL,
    FOREIGN KEY (revision_id) REFERENCES program_revisions(id)
) ENGINE=InnoDB;

CREATE TABLE enrollments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id BIGINT UNSIGNED NOT NULL,
    group_id BIGINT UNSIGNED NOT NULL,
    education_record_id BIGINT UNSIGNED NOT NULL,
    financing ENUM('student', 'employer', 'bridge') NOT NULL,
    status ENUM('draft', 'review', 'enrolled', 'studying', 'completed', 'expelled') NOT NULL DEFAULT 'draft',
    UNIQUE (student_id, group_id),
    FOREIGN KEY (student_id, education_record_id) REFERENCES education_records(student_id, id),
    FOREIGN KEY (group_id) REFERENCES training_groups(id)
) ENGINE=InnoDB;

CREATE TABLE audit_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id SMALLINT UNSIGNED NOT NULL,
    action VARCHAR(40) NOT NULL,
    entity_id BIGINT UNSIGNED NOT NULL,
    occurred_at DATETIME NOT NULL,
    FOREIGN KEY (actor_id) REFERENCES administrators(id)
) ENGINE=InnoDB;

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

CREATE TABLE IF NOT EXISTS group_lessons (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    lesson_on DATE NOT NULL,
    starts_at TIME NOT NULL,
    ends_at TIME NOT NULL,
    topic VARCHAR(180) NOT NULL,
    academic_hours SMALLINT UNSIGNED NOT NULL,
    INDEX (group_id, lesson_on, starts_at),
    FOREIGN KEY (group_id) REFERENCES training_groups(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS lesson_cancellations (
    lesson_id BIGINT UNSIGNED PRIMARY KEY,
    cancelled_by SMALLINT UNSIGNED NOT NULL,
    cancelled_at DATETIME NOT NULL,
    FOREIGN KEY (lesson_id) REFERENCES group_lessons(id),
    FOREIGN KEY (cancelled_by) REFERENCES administrators(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS schedule_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    group_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    snapshot JSON NOT NULL,
    snapshot_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    created_by SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE (group_id, version),
    FOREIGN KEY (group_id) REFERENCES training_groups(id),
    FOREIGN KEY (created_by) REFERENCES administrators(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS lesson_attendance (
    lesson_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    mark ENUM('present', 'online', 'offline', 'absent') NOT NULL,
    source ENUM('manual', 'portal') NOT NULL,
    updated_by SMALLINT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (lesson_id, enrollment_id),
    FOREIGN KEY (lesson_id) REFERENCES group_lessons(id),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id),
    FOREIGN KEY (updated_by) REFERENCES administrators(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance_portal_lessons (
    lesson_id BIGINT UNSIGNED PRIMARY KEY,
    portal_course VARCHAR(40) NOT NULL,
    portal_lesson VARCHAR(40) NOT NULL,
    FOREIGN KEY (lesson_id) REFERENCES group_lessons(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS attendance_portal_students (
    enrollment_id BIGINT UNSIGNED NOT NULL,
    portal_course VARCHAR(40) NOT NULL,
    portal_user BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (enrollment_id, portal_course),
    FOREIGN KEY (enrollment_id) REFERENCES enrollments(id)
) ENGINE=InnoDB;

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
