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
