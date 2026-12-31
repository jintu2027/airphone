-- Durable Telegram sendMessage outbox. Network-ambiguous sends are not retried automatically.
CREATE TABLE IF NOT EXISTS telegram_outbox (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 bot_id BIGINT UNSIGNED NOT NULL,
 idempotency_key VARCHAR(160) NOT NULL,
 method VARCHAR(40) NOT NULL,
 payload JSON NOT NULL,
 status ENUM('pending','sending','sent','unknown','failed') NOT NULL DEFAULT 'pending',
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 available_at DATETIME NOT NULL,
 sent_at DATETIME NULL,
 last_error VARCHAR(1000) NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_outbox_idempotency(bot_id,idempotency_key),
 KEY idx_outbox_pending(status,available_at,id),
 CONSTRAINT fk_outbox_bot FOREIGN KEY(bot_id) REFERENCES telegram_bots(id)
) ENGINE=InnoDB;
