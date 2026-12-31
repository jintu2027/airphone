-- Persist the smallest-claim winner for the next-round candidate.
ALTER TABLE red_packets
  ADD COLUMN next_round_candidate_telegram_user_id VARCHAR(32) NULL AFTER expires_at,
  ADD COLUMN next_round_candidate_amount DECIMAL(20,4) NULL AFTER next_round_candidate_telegram_user_id;

-- Backfill the candidate for packets completed before this migration.
UPDATE red_packets rp
SET
  next_round_candidate_telegram_user_id = (
    SELECT rpc.telegram_user_id
    FROM red_packet_claims rpc
    WHERE rpc.red_packet_id = rp.id
    ORDER BY rpc.amount ASC, rpc.claimed_at ASC, rpc.id ASC
    LIMIT 1
  ),
  next_round_candidate_amount = (
    SELECT rpc.amount
    FROM red_packet_claims rpc
    WHERE rpc.red_packet_id = rp.id
    ORDER BY rpc.amount ASC, rpc.claimed_at ASC, rpc.id ASC
    LIMIT 1
  )
WHERE rp.status = 'completed';
