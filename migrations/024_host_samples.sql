-- 0.44.0: load of every agent (CPU, load, memory, swap) from the system check reported by Monit,
-- sampled by bin/bmon-web sample (cron, every minute). One row per host and minute for 2 days,
-- one per host and 15 minutes (averages, max CPU) for 90 days.
CREATE TABLE IF NOT EXISTS host_samples (
  host_id   BIGINT UNSIGNED NOT NULL,            -- bmon_collector.hosts.id
  ts        DATETIME     NOT NULL,               -- UTC, to the minute
  cpu_pct   DECIMAL(5,2) NULL,
  load1     DECIMAL(7,2) NULL,
  mem_pct   DECIMAL(5,2) NULL,
  swap_pct  DECIMAL(5,2) NULL,
  PRIMARY KEY (host_id, ts),
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS host_samples_15m (
  host_id   BIGINT UNSIGNED NOT NULL,
  ts        DATETIME     NOT NULL,               -- UTC, start of the 15 minutes
  cpu_pct   DECIMAL(5,2) NULL,
  cpu_max   DECIMAL(5,2) NULL,
  load1     DECIMAL(7,2) NULL,
  mem_pct   DECIMAL(5,2) NULL,
  swap_pct  DECIMAL(5,2) NULL,
  PRIMARY KEY (host_id, ts),
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
