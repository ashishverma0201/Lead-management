USE demo;

ALTER TABLE leads
    ADD COLUMN follow_up_at DATETIME NULL DEFAULT NULL AFTER status,
    ADD INDEX idx_leads_follow_up_at (follow_up_at);

CREATE TABLE IF NOT EXISTS lead_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lead_id INT NOT NULL,
    author_id INT(10) UNSIGNED NULL,
    note_type ENUM('Note', 'Call', 'Email', 'WhatsApp', 'Meeting', 'Follow-up') NOT NULL DEFAULT 'Note',
    body TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_lead_notes_lead_id (lead_id, id),
    CONSTRAINT fk_lead_notes_lead
        FOREIGN KEY (lead_id) REFERENCES leads(id) ON DELETE CASCADE,
    CONSTRAINT fk_lead_notes_author
        FOREIGN KEY (author_id) REFERENCES signup(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
