-- Telegram webhook retry state and red-packet create idempotency.
-- Apply once to existing installations after backup.
ALTER TABLE telegram_updates
  ADD COLUMN status ENUM('received','processing','processed','failed') NOT NULL DEFAULT 'received' AFTER update_id,
  ADD COLUMN attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER status,
  ADD COLUMN processed_at DATETIME NULL AFTER attempts,
  ADD COLUMN last_error VARCHAR(1000) NULL AFTER processed_at,
  ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER received_at;

ALTER TABLE red_packets
  ADD COLUMN idempotency_key VARCHAR(160) NULL AFTER status,
  ADD UNIQUE KEY uq_packet_idempotency (tenant_id, idempotency_key);

-- Updates recorded by the pre-state-machine pilot were already handled; do not replay them.
UPDATE telegram_updates SET status='processed', processed_at=received_at WHERE status='received' AND attempts=0;
