USE demo;

CREATE TABLE IF NOT EXISTS chat_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sender_id INT(10) UNSIGNED NOT NULL,
    recipient_id INT(10) UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    read_at DATETIME NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chat_pair_id (sender_id, recipient_id, id),
    INDEX idx_chat_recipient_unread (recipient_id, read_at),
    CONSTRAINT fk_chat_sender
        FOREIGN KEY (sender_id) REFERENCES signup(id) ON DELETE CASCADE,
    CONSTRAINT fk_chat_recipient
        FOREIGN KEY (recipient_id) REFERENCES signup(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
