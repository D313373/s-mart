-- Additive only: existing inventory, orders, storefront and MCP schemas are unchanged.
CREATE TABLE IF NOT EXISTS hostinger_catalog_links (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  store_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  channel_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  inventory_unit_id BIGINT UNSIGNED NOT NULL,
  product_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  variant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ownership VARCHAR(16) NOT NULL DEFAULT 'outbound',
  state VARCHAR(32) NOT NULL DEFAULT 'new',
  attached_images JSON NULL,
  remote_updated_at DATETIME(6) NULL,
  last_synced_at DATETIME(6) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hostinger_channel_unit (store_id, channel_id, inventory_unit_id),
  UNIQUE KEY uq_hostinger_product (store_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS hostinger_sync_operations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  direction VARCHAR(16) NOT NULL,
  payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  inventory_unit_id BIGINT UNSIGNED NULL,
  state VARCHAR(32) NOT NULL,
  result JSON NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hostinger_request (direction, request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
