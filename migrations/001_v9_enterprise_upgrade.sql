-- Миграция v8 -> v9: денормализация hot_score, черновики/отложенные/закреплённые посты,
-- мут/теневой бан/стоп-слова/апелляции, Passkeys, OAuth, REST API токены, WebRTC и реакции чата.
SET NAMES utf8mb4;

ALTER TABLE `users` MODIFY COLUMN `totp_secret` VARCHAR(255) DEFAULT NULL;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'oauth_provider'), 'DO 0', 'ALTER TABLE `users` ADD COLUMN `oauth_provider` VARCHAR(32) DEFAULT NULL AFTER `totp_backup_codes`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'oauth_id'), 'DO 0', 'ALTER TABLE `users` ADD COLUMN `oauth_id` VARCHAR(191) DEFAULT NULL AFTER `oauth_provider`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'muted_until'), 'DO 0', 'ALTER TABLE `users` ADD COLUMN `muted_until` TIMESTAMP NULL DEFAULT NULL AFTER `ban_reason`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'is_shadowbanned'), 'DO 0', 'ALTER TABLE `users` ADD COLUMN `is_shadowbanned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `muted_until`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;

SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'video_poster'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `video_poster` VARCHAR(255) DEFAULT NULL AFTER `video_path`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'is_pinned'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `is_pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `repost_of_id`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'status'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `status` ENUM(''published'', ''draft'', ''scheduled'') NOT NULL DEFAULT ''published'' AFTER `is_pinned`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'published_at'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `published_at` TIMESTAMP NULL DEFAULT NULL AFTER `status`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'likes_count'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `likes_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `published_at`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'comments_count'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `comments_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `likes_count`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'reposts_count'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `reposts_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `comments_count`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'hot_score'), 'DO 0', 'ALTER TABLE `posts` ADD COLUMN `hot_score` DOUBLE NOT NULL DEFAULT 0 AFTER `reposts_count`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;

SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stories' AND COLUMN_NAME = 'video_path'), 'DO 0', 'ALTER TABLE `stories` ADD COLUMN `video_path` VARCHAR(255) DEFAULT NULL AFTER `image_path`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;

SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'reply_to_id'), 'DO 0', 'ALTER TABLE `messages` ADD COLUMN `reply_to_id` INT UNSIGNED DEFAULT NULL AFTER `receiver_id`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'is_deleted'), 'DO 0', 'ALTER TABLE `messages` ADD COLUMN `is_deleted` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_read`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;
SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME = 'updated_at'), 'DO 0', 'ALTER TABLE `messages` ADD COLUMN `updated_at` TIMESTAMP NULL DEFAULT NULL AFTER `created_at`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;

SET @pulse_ddl = IF(EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'group_chat_members' AND COLUMN_NAME = 'last_read_msg_id'), 'DO 0', 'ALTER TABLE `group_chat_members` ADD COLUMN `last_read_msg_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `user_id`');
PREPARE pulse_stmt FROM @pulse_ddl;
EXECUTE pulse_stmt;
DEALLOCATE PREPARE pulse_stmt;

CREATE TABLE IF NOT EXISTS `user_passkeys` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `credential_id` VARCHAR(255) NOT NULL,
  `public_key` TEXT NOT NULL,
  `sign_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `label` VARCHAR(100) NOT NULL DEFAULT 'Passkey',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_passkey_cred` (`credential_id`),
  KEY `idx_passkey_user` (`user_id`),
  CONSTRAINT `fk_passkey_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_tokens` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `name` VARCHAR(100) NOT NULL DEFAULT 'Mobile App',
  `token_hash` CHAR(64) NOT NULL,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  `expires_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_api_token_hash` (`token_hash`),
  KEY `idx_api_token_user` (`user_id`),
  CONSTRAINT `fk_api_token_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `banned_words` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `word` VARCHAR(100) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_banned_word` (`word`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ban_appeals` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `message` TEXT NOT NULL,
  `status` ENUM('open', 'approved', 'rejected') NOT NULL DEFAULT 'open',
  `admin_note` VARCHAR(255) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_appeals_status` (`status`, `created_at`),
  CONSTRAINT `fk_appeals_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_reactions` (
  `message_id` INT UNSIGNED NOT NULL,
  `user_id` INT UNSIGNED NOT NULL,
  `emoji` VARCHAR(16) NOT NULL DEFAULT '❤️',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`message_id`, `user_id`),
  CONSTRAINT `fk_mr_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_mr_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webrtc_signals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sender_id` INT UNSIGNED NOT NULL,
  `receiver_id` INT UNSIGNED NOT NULL,
  `call_id` VARCHAR(64) NOT NULL,
  `type` ENUM('offer', 'answer', 'candidate', 'hangup', 'ring') NOT NULL,
  `payload` MEDIUMTEXT NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rtc_receiver` (`receiver_id`, `id`),
  KEY `idx_rtc_created` (`created_at`),
  CONSTRAINT `fk_rtc_sender` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rtc_receiver` FOREIGN KEY (`receiver_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE `posts` p LEFT JOIN (SELECT repost_of_id,COUNT(*) AS n FROM posts WHERE status='published' GROUP BY repost_of_id) r ON r.repost_of_id=p.id SET
  p.likes_count = (SELECT COUNT(*) FROM likes l WHERE l.post_id = p.id),
  p.comments_count = (SELECT COUNT(*) FROM comments c WHERE c.post_id = p.id),
  p.reposts_count = COALESCE(r.n,0);

UPDATE `posts` SET hot_score = (likes_count + 2 * comments_count + 3 * reposts_count + 0.5)
  / POW(GREATEST(0, TIMESTAMPDIFF(HOUR, created_at, NOW())) + 2, 1.5);
