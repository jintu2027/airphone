CREATE DATABASE IF NOT EXISTS airphone CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE airphone;

CREATE TABLE IF NOT EXISTS tenants (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(120) NOT NULL,
 status ENUM('active','suspended') NOT NULL DEFAULT 'active',
 created_at DATETIME NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS telegram_bots (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 bot_username VARCHAR(64) NOT NULL,
 bot_token_encrypted TEXT NOT NULL,
 webhook_path_secret VARCHAR(128) NOT NULL,
 webhook_secret_hash CHAR(64) NOT NULL,
 status ENUM('active','disabled') NOT NULL DEFAULT 'active',
 created_at DATETIME NOT NULL,
 UNIQUE KEY uq_bot_username(bot_username),
 UNIQUE KEY uq_webhook_path(webhook_path_secret),
 CONSTRAINT fk_bot_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS telegram_groups (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 bot_id BIGINT UNSIGNED NOT NULL,
 chat_id VARCHAR(32) NOT NULL,
 title VARCHAR(255) NOT NULL DEFAULT '',
 status ENUM('active','disabled') NOT NULL DEFAULT 'active',
 bound_by_telegram_user_id VARCHAR(32) NOT NULL,
 bound_at DATETIME NOT NULL,
 UNIQUE KEY uq_tenant_group(tenant_id,chat_id),
 CONSTRAINT fk_group_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CONSTRAINT fk_group_bot FOREIGN KEY(bot_id) REFERENCES telegram_bots(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_wallets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 chat_id VARCHAR(32) NOT NULL,
 telegram_user_id VARCHAR(32) NOT NULL,
 available DECIMAL(20,4) NOT NULL DEFAULT 0,
 frozen DECIMAL(20,4) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_wallet(tenant_id,chat_id,telegram_user_id),
 CONSTRAINT fk_wallet_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id),
 CHECK (available >= 0),
 CHECK (frozen >= 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS red_packets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 chat_id VARCHAR(32) NOT NULL,
 owner_telegram_user_id VARCHAR(32) NOT NULL,
 total_amount DECIMAL(20,4) NOT NULL,
 remaining_amount DECIMAL(20,4) NOT NULL,
 total_count INT UNSIGNED NOT NULL,
 remaining_count INT UNSIGNED NOT NULL,
 status ENUM('active','completed','expired','cancelled') NOT NULL,
 idempotency_key VARCHAR(160) NULL,
 expires_at DATETIME NOT NULL,
 next_round_candidate_telegram_user_id VARCHAR(32) NULL,
 next_round_candidate_amount DECIMAL(20,4) NULL,
 created_at DATETIME NOT NULL,
 updated_at DATETIME NULL,
 UNIQUE KEY uq_packet_idempotency(tenant_id,idempotency_key),
 KEY idx_packet_chat_status(tenant_id,chat_id,status),
 CONSTRAINT fk_packet_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS red_packet_claims (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 red_packet_id BIGINT UNSIGNED NOT NULL,
 tenant_id BIGINT UNSIGNED NOT NULL,
 telegram_user_id VARCHAR(32) NOT NULL,
 amount DECIMAL(20,4) NOT NULL,
 claimed_at DATETIME NOT NULL,
 UNIQUE KEY uq_packet_user(red_packet_id,telegram_user_id),
 CONSTRAINT fk_claim_packet FOREIGN KEY(red_packet_id) REFERENCES red_packets(id),
 CONSTRAINT fk_claim_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ledger_entries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 wallet_id BIGINT UNSIGNED NOT NULL,
 entry_type VARCHAR(48) NOT NULL,
 available_delta DECIMAL(20,4) NOT NULL,
 frozen_delta DECIMAL(20,4) NOT NULL,
 reference_type VARCHAR(32) NOT NULL,
 reference_id BIGINT UNSIGNED NOT NULL,
 idempotency_key VARCHAR(160) NOT NULL,
 created_at DATETIME NOT NULL,
 UNIQUE KEY uq_ledger_idempotency(tenant_id,idempotency_key),
 KEY idx_ledger_wallet(wallet_id,created_at),
 CONSTRAINT fk_ledger_wallet FOREIGN KEY(wallet_id) REFERENCES user_wallets(id),
 CONSTRAINT fk_ledger_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS telegram_updates (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 bot_id BIGINT UNSIGNED NOT NULL,
 update_id BIGINT UNSIGNED NOT NULL,
 status ENUM('received','processing','processed','failed') NOT NULL DEFAULT 'received',
 attempts INT UNSIGNED NOT NULL DEFAULT 0,
 processed_at DATETIME NULL,
 last_error VARCHAR(1000) NULL,
 received_at DATETIME NOT NULL,
 updated_at DATETIME NOT NULL,
 UNIQUE KEY uq_bot_update(bot_id,update_id),
 CONSTRAINT fk_update_bot FOREIGN KEY(bot_id) REFERENCES telegram_bots(id)
) ENGINE=InnoDB;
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

CREATE TABLE IF NOT EXISTS telegram_group_members (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 tenant_id BIGINT UNSIGNED NOT NULL,
 group_id BIGINT UNSIGNED NOT NULL,
 chat_id VARCHAR(32) NOT NULL,
 telegram_user_id VARCHAR(32) NOT NULL,
 username VARCHAR(64) NULL,
 first_name VARCHAR(255) NULL,
 last_name VARCHAR(255) NULL,
 is_bot TINYINT(1) NOT NULL DEFAULT 0,
 first_seen_at DATETIME NOT NULL,
 last_seen_at DATETIME NOT NULL,
 last_update_id BIGINT UNSIGNED NULL,
 UNIQUE KEY uq_group_member_seen(tenant_id,chat_id,telegram_user_id),
 KEY idx_group_member_seen(group_id,last_seen_at),
 CONSTRAINT fk_member_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
 CONSTRAINT fk_member_group FOREIGN KEY(group_id) REFERENCES telegram_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB;
