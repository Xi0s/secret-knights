CREATE TABLE IF NOT EXISTS rooms (
    id CHAR(32) PRIMARY KEY,
    state JSON NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX (updated_at)
);

CREATE TABLE IF NOT EXISTS sessions (
    token_hash CHAR(64) PRIMARY KEY,
    room_id CHAR(32) NOT NULL,
    player_id CHAR(32) NOT NULL,
    INDEX (room_id, player_id),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS transfers (
    token_hash CHAR(64) PRIMARY KEY,
    room_id CHAR(32) NOT NULL,
    player_id CHAR(32) NOT NULL,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS chat_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    room_id CHAR(32) NOT NULL,
    name VARCHAR(96) NOT NULL,
    message TEXT NOT NULL,
    INDEX (room_id, id),
    FOREIGN KEY (room_id) REFERENCES rooms(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS rate_limits (
    id CHAR(64) PRIMARY KEY,
    count INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    INDEX (expires_at)
);
