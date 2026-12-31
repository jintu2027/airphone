-- Persist the smallest-claim winner for the next-round candidate.
ALTER TABLE red_packets
  ADD COLUMN next_round_candidate_telegram_user_id VARCHAR(32) NULL AFTER expires_at,
  ADD COLUMN next_round_candidate_amount DECIMAL(20,4) NULL AFTER next_round_candidate_telegram_user_id;
