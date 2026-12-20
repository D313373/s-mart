-- REVIEW ONLY. Not applied and intentionally not loaded by migrate.php.
-- Integration metadata, not another inventory database or synchronization engine.
-- Existing inventory_units, inventory_media, review_alerts, sync_events,
-- hostinger_catalog_links and hostinger_sync_operations remain unchanged.
CREATE TABLE IF NOT EXISTS hostinger_import_candidates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  identity_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  original_source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  scope_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  remote_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  variant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  state ENUM('pending_approval','held','rejected','approved_original','approved_both','applied') NOT NULL DEFAULT 'pending_approval',
  snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  snapshot JSON NOT NULL,
  remote_updated_at DATETIME(6) NOT NULL,
  observed_at DATETIME(6) NOT NULL,
  inventory_unit_id BIGINT UNSIGNED NULL,
  review_alert_id BIGINT UNSIGNED NULL,
  discord_review_ref VARCHAR(255) NULL,
  approval_outcome ENUM('original_only','both','hold','reject') NULL,
  approved_snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  reviewed_by VARCHAR(128) NULL,
  reviewed_at DATETIME(6) NULL,
  version BIGINT UNSIGNED NOT NULL DEFAULT 1,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_candidate_identity (identity_key),
  UNIQUE KEY uq_candidate_remote (original_source,scope_id,remote_id,variant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verified per-variant channel metadata; inventory quantities stay in inventory_units.
-- Hostinger single-variant products also retain their existing catalog_links row.
-- Existing catalog_links has UNIQUE(store_id,product_id): do not force multivariant
-- products into it. Live multivariant publication remains blocked.
CREATE TABLE IF NOT EXISTS hostinger_verified_marketplace_mappings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  scope_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  remote_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  variant_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  inventory_unit_id BIGINT UNSIGNED NOT NULL,
  candidate_id BIGINT UNSIGNED NULL,
  verification_ref VARCHAR(255) NOT NULL,
  verified_by VARCHAR(128) NOT NULL,
  verified_at DATETIME(6) NOT NULL,
  original_source VARCHAR(16) NOT NULL,
  original_ids JSON NOT NULL,
  field_policy_version VARCHAR(32) NOT NULL DEFAULT 'catalog-v1',
  last_snapshot JSON NOT NULL,
  last_snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  remote_updated_at DATETIME(6) NOT NULL,
  last_inventory_updated_at DATETIME NULL,
  last_written_quantity INT UNSIGNED NULL,
  last_write_echo_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_verified_remote (source,scope_id,remote_id,variant_id),
  KEY ix_verified_unit (inventory_unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Immutable observations and review decisions. Unique integration operation keys
-- and result plans reuse hostinger_sync_operations (direction='ingestion').
CREATE TABLE IF NOT EXISTS hostinger_import_observations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  candidate_id BIGINT UNSIGNED NOT NULL,
  snapshot_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  snapshot JSON NOT NULL,
  remote_updated_at DATETIME(6) NOT NULL,
  observed_at DATETIME(6) NOT NULL,
  decision JSON NULL,
  created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  UNIQUE KEY uq_candidate_observation (candidate_id,snapshot_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
