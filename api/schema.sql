
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `category_map` (
  `ebay_category_id` varchar(32) NOT NULL,
  `smart_category` varchar(80) NOT NULL,
  `hostinger_collection_id` varchar(64) NOT NULL,
  `note` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`ebay_category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fulfillments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `source_fulfillment_id` varchar(128) DEFAULT NULL,
  `status` varchar(80) NOT NULL DEFAULT 'pending',
  `carrier` varchar(120) DEFAULT NULL,
  `tracking_number` varchar(160) DEFAULT NULL,
  `shipping_error_code` varchar(80) DEFAULT NULL,
  `shipping_error_message` varchar(500) DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_fulfillment_order` (`order_id`),
  CONSTRAINT `fk_fulfillment_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `hostinger_catalog_links` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `store_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `channel_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `inventory_unit_id` bigint(20) unsigned NOT NULL,
  `product_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `variant_id` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `ownership` varchar(16) NOT NULL DEFAULT 'outbound',
  `state` varchar(32) NOT NULL DEFAULT 'new',
  `attached_images` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`attached_images`)),
  `remote_updated_at` datetime(6) DEFAULT NULL,
  `last_synced_at` datetime(6) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `collection_id` varchar(64) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hostinger_channel_unit` (`store_id`,`channel_id`,`inventory_unit_id`),
  UNIQUE KEY `uq_hostinger_product` (`store_id`,`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `hostinger_sync_operations` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `direction` varchar(16) NOT NULL,
  `payload_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `inventory_unit_id` bigint(20) unsigned DEFAULT NULL,
  `state` varchar(32) NOT NULL,
  `result` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`result`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_hostinger_request` (`direction`,`request_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `inventory_media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `inventory_unit_id` bigint(20) unsigned NOT NULL,
  `media_hash` char(64) NOT NULL,
  `filename` varchar(255) DEFAULT NULL,
  `media_type` varchar(100) DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_media_unit_hash` (`inventory_unit_id`,`media_hash`),
  KEY `wdbi_inventory_unit_id_id_966c1ca045ef` (`inventory_unit_id`,`id`),
  CONSTRAINT `fk_media_unit` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `inventory_units` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `unit_id` varchar(128) DEFAULT NULL,
  `source` varchar(32) NOT NULL DEFAULT 'ebay',
  `source_item_id` varchar(128) NOT NULL,
  `sku` varchar(128) DEFAULT NULL,
  `ebay_sku` varchar(100) DEFAULT NULL,
  `ebay_offer_id` varchar(64) DEFAULT NULL,
  `ebay_item_id` varchar(32) DEFAULT NULL,
  `title` varchar(500) NOT NULL,
  `description_html` mediumtext DEFAULT NULL,
  `category` varchar(160) DEFAULT NULL,
  `category_id` varchar(32) DEFAULT NULL,
  `condition_raw` varchar(160) DEFAULT NULL,
  `condition_normalized` varchar(80) DEFAULT NULL,
  `item_specifics` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`item_specifics`)),
  `status` varchar(80) NOT NULL DEFAULT 'review',
  `qty_on_hand` int(11) DEFAULT NULL,
  `price_minor` bigint(20) DEFAULT NULL,
  `list_price` decimal(12,2) DEFAULT NULL,
  `currency` char(3) DEFAULT NULL,
  `sold_at` datetime DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `ebay_inventory_item` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`ebay_inventory_item`)),
  `ebay_offer` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`ebay_offer`)),
  `ebay_offer_listing` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`ebay_offer_listing`)),
  `ebay_product_compatibility` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`ebay_product_compatibility`)),
  `ebay_sync_meta` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`ebay_sync_meta`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_source_item` (`source`,`source_item_id`),
  KEY `ix_inventory_status` (`status`),
  KEY `ix_inventory_sku` (`sku`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `order_items` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `order_id` bigint(20) unsigned NOT NULL,
  `inventory_unit_id` bigint(20) unsigned DEFAULT NULL,
  `source_line_id` varchar(128) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL DEFAULT 1,
  `unit_price_minor` bigint(20) DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_line` (`order_id`,`source_line_id`),
  KEY `fk_order_item_unit` (`inventory_unit_id`),
  CONSTRAINT `fk_order_item_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_order_item_unit` FOREIGN KEY (`inventory_unit_id`) REFERENCES `inventory_units` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `orders` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source` varchar(32) NOT NULL DEFAULT 'ebay',
  `source_order_id` varchar(128) NOT NULL,
  `order_status` varchar(80) DEFAULT NULL,
  `buyer_reference` varchar(160) DEFAULT NULL,
  `ordered_at` datetime DEFAULT NULL,
  `currency` char(3) DEFAULT NULL,
  `total_minor` bigint(20) DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_order_source_id` (`source`,`source_order_id`),
  KEY `ix_order_status` (`order_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `repair_cases` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `service_tag` varchar(40) NOT NULL,
  `model` varchar(200) DEFAULT NULL,
  `status` varchar(40) NOT NULL DEFAULT 'diagnosing',
  `summary` text DEFAULT NULL,
  `discord_thread_id` varchar(32) DEFAULT NULL,
  `created_by` varchar(80) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `flags` varchar(200) NOT NULL DEFAULT '',
  `sent_to_intake_at` datetime DEFAULT NULL,
  `card_message_id` varchar(32) DEFAULT NULL,
  `resources` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_repair_tag` (`service_tag`),
  KEY `idx_repair_thread` (`discord_thread_id`),
  KEY `idx_repair_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `repair_notes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` bigint(20) unsigned NOT NULL,
  `author` varchar(80) DEFAULT NULL,
  `body` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_note_case` (`case_id`),
  CONSTRAINT `fk_note_case` FOREIGN KEY (`case_id`) REFERENCES `repair_cases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `repair_parts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` bigint(20) unsigned NOT NULL,
  `part_name` varchar(200) NOT NULL,
  `part_number` varchar(100) DEFAULT NULL,
  `part_number_confirmed` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(30) NOT NULL DEFAULT 'needed',
  `vendor` varchar(100) DEFAULT NULL,
  `listing_url` varchar(500) DEFAULT NULL,
  `ebay_item_id` varchar(32) DEFAULT NULL,
  `price_minor` bigint(20) DEFAULT NULL,
  `order_ref` varchar(100) DEFAULT NULL,
  `carrier` varchar(60) DEFAULT NULL,
  `tracking_number` varchar(100) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_part_case` (`case_id`),
  CONSTRAINT `fk_part_case` FOREIGN KEY (`case_id`) REFERENCES `repair_cases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `repair_media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `case_id` bigint(20) unsigned NOT NULL,
  `media_hash` char(64) NOT NULL,
  `filename` varchar(255) DEFAULT NULL,
  `media_type` varchar(100) DEFAULT NULL,
  `url` varchar(500) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_repair_media` (`case_id`, `media_hash`),
  CONSTRAINT `fk_media_case` FOREIGN KEY (`case_id`) REFERENCES `repair_cases` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `review_alerts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `alert_type` varchar(100) NOT NULL,
  `source_item_id` varchar(128) DEFAULT NULL,
  `source_order_id` varchar(128) DEFAULT NULL,
  `status` enum('open','resolved','dismissed') NOT NULL DEFAULT 'open',
  `reason` varchar(1000) NOT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `resolved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_alert_status` (`status`),
  KEY `ix_alert_item` (`source_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `sync_events` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `source` varchar(32) NOT NULL DEFAULT 'ebay',
  `event_type` varchar(100) NOT NULL,
  `source_item_id` varchar(128) DEFAULT NULL,
  `source_order_id` varchar(128) DEFAULT NULL,
  `severity` enum('info','warning','error') NOT NULL DEFAULT 'info',
  `error_code` varchar(100) DEFAULT NULL,
  `message` varchar(1000) DEFAULT NULL,
  `retryable` tinyint(1) NOT NULL DEFAULT 0,
  `resolved_at` datetime DEFAULT NULL,
  `source_payload` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`source_payload`)),
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `ix_sync_severity_created` (`severity`,`created_at`),
  KEY `ix_sync_source_item` (`source_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

