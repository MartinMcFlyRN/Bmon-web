-- 0.38.0: services whose notifications (Slack) are muted. Written by Bmon-web (Status → host →
-- Action → No notify), read by Bmon-collector (BMON_MUTES_TABLE=<this database>.service_mutes,
-- with GRANT SELECT on it to the collector's database user).
CREATE TABLE IF NOT EXISTS service_mutes (
  host_id   BIGINT UNSIGNED NOT NULL,
  service   VARCHAR(255)    NOT NULL,
  until     DATETIME(3)     NULL,                 -- UTC; NULL = until notifications are enabled again
  muted_by  VARCHAR(64)     NOT NULL DEFAULT '',
  muted_at  DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  PRIMARY KEY (host_id, service),
  KEY service_mutes_until (until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
