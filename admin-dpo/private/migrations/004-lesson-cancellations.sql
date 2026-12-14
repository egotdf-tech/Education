CREATE TABLE IF NOT EXISTS lesson_cancellations (
    lesson_id BIGINT UNSIGNED PRIMARY KEY,
    cancelled_by SMALLINT UNSIGNED NOT NULL,
    cancelled_at DATETIME NOT NULL,
    FOREIGN KEY (lesson_id) REFERENCES group_lessons(id),
    FOREIGN KEY (cancelled_by) REFERENCES administrators(id)
) ENGINE=InnoDB;
