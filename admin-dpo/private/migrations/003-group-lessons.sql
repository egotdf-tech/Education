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
