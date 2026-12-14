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
