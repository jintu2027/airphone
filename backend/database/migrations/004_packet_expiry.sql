-- Add a 24-hour default lifetime and an idempotent expiry/refund worker.
ALTER TABLE red_packets ADD COLUMN expires_at DATETIME NULL AFTER idempotency_key;
UPDATE red_packets SET expires_at=DATE_ADD(created_at, INTERVAL 1 DAY) WHERE expires_at IS NULL;
ALTER TABLE red_packets MODIFY COLUMN expires_at DATETIME NOT NULL;
