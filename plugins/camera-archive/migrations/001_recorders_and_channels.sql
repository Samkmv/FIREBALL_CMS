CREATE TABLE IF NOT EXISTS camera_archive_recorders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(190) NOT NULL,
    host VARCHAR(45) NOT NULL DEFAULT '',
    sdk_port SMALLINT UNSIGNED NOT NULL DEFAULT 37777,
    timezone VARCHAR(64) NOT NULL DEFAULT 'Europe/Moscow',
    username VARCHAR(63) NOT NULL DEFAULT '',
    password_encrypted TEXT NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 0,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS camera_archive_channels (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    recorder_id INT UNSIGNED NOT NULL,
    channel SMALLINT UNSIGNED NOT NULL,
    name VARCHAR(190) NOT NULL,
    local_archive_id INT UNSIGNED NULL,
    enabled TINYINT NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY camera_archive_channels_number (recorder_id, channel),
    UNIQUE KEY camera_archive_channels_local_id (local_archive_id),
    FOREIGN KEY (recorder_id) REFERENCES camera_archive_recorders(id) ON DELETE RESTRICT
) ENGINE=InnoDB AUTO_INCREMENT=1000001 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
