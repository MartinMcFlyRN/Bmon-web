-- 0.34.0: agents whose checks are not managed from Bmon-web (written by hand on the host).
CREATE TABLE IF NOT EXISTS agent_unmanaged (
  host_id  BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  since    DATETIME(3)  NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  set_by   VARCHAR(64)  NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
