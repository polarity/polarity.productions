-- MySQL schema for Bandcamp code dispenser

CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `patreon_id` varchar(255) DEFAULT NULL,
  `youtube_channel_id` varchar(255) DEFAULT NULL,
  `auth_provider` varchar(50) DEFAULT 'patreon',
  `email` varchar(255) DEFAULT NULL,
  `name` varchar(255) DEFAULT NULL,
  `tier` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `patreon_id` (`patreon_id`),
  UNIQUE KEY `youtube_channel_id` (`youtube_channel_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `releases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `bandcamp_url` varchar(2048) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `codes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `release_id` int(11) NOT NULL,
  `code` varchar(255) NOT NULL,
  `status` enum('available','claimed','deleted') NOT NULL DEFAULT 'available',
  `claimed_by` int(11) DEFAULT NULL,
  `claimed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`),
  KEY `status` (`status`),
  KEY `claimed_by` (`claimed_by`),
  KEY `release_id` (`release_id`),
  CONSTRAINT `codes_ibfk_1` FOREIGN KEY (`claimed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `codes_ibfk_2` FOREIGN KEY (`release_id`) REFERENCES `releases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `session_id` varchar(128) NOT NULL,
  `data` text,
  `last_accessed` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`session_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `youtube_members` (
  `channel_id` varchar(255) NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `tier` varchar(255) DEFAULT NULL,
  `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`channel_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `slug` varchar(191) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `url` varchar(2048) DEFAULT NULL,
  `download_label` varchar(120) DEFAULT NULL,
  `additional_downloads` json,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `youtube_url` varchar(2048) DEFAULT NULL,
  `video_required_tier` varchar(255) DEFAULT NULL,
  `patreon_post_url` varchar(2048) DEFAULT NULL,
  `blog_post_url` varchar(2048) DEFAULT NULL,
  `category` enum('Link','Course','Project','Preset','Samples','Scripts','Video','Software','Plugin','Music','Tool') NOT NULL DEFAULT 'Link',
  `required_tier` varchar(255) NOT NULL,
  `release_id` int(11) DEFAULT NULL,
  `featured_order` SMALLINT UNSIGNED,
  `version_label` VARCHAR(40),
  `bumped_at` DATETIME,
  `direct_link` TINYINT(1) NOT NULL DEFAULT 0,
  `content_date` date DEFAULT NULL,
  `shortlink_id` int(11) DEFAULT NULL,
  `short_code` varchar(32) DEFAULT NULL,
  `short_url` varchar(2048) DEFAULT NULL,
  `image_path` varchar(512) DEFAULT NULL,
  `image_thumb_path` varchar(512) DEFAULT NULL,
  `image_original_name` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `release_id` (`release_id`),
  KEY `content_date` (`content_date`),
  CONSTRAINT `links_ibfk_1` FOREIGN KEY (`release_id`) REFERENCES `releases` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tags` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `slug` varchar(120) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `link_tags` (
  `link_id` int(11) NOT NULL,
  `tag_id` int(11) NOT NULL,
  PRIMARY KEY (`link_id`, `tag_id`),
  KEY `tag_id` (`tag_id`),
  CONSTRAINT `link_tags_ibfk_1` FOREIGN KEY (`link_id`) REFERENCES `links` (`id`) ON DELETE CASCADE,
  CONSTRAINT `link_tags_ibfk_2` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
