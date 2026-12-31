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
