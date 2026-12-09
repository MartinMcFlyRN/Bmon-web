-- 0.40.0: load of the server running Bmon-web (bin/bmon-web sample, every minute from cron).
-- One row per minute for 2 days, one per 15 minutes (averages, max CPU) for 90 days.
CREATE TABLE IF NOT EXISTS server_samples (
  ts          DATETIME     NOT NULL PRIMARY KEY,    -- UTC, to the minute
  cpu_busy    BIGINT UNSIGNED NOT NULL,             -- /proc/stat counters, for the next sample
  cpu_total   BIGINT UNSIGNED NOT NULL,
  cpu_pct     DECIMAL(5,2) NULL,                    -- since the previous sample; NULL after a reboot or a gap
  load1       DECIMAL(7,2) NOT NULL,
  mem_pct     DECIMAL(5,2) NOT NULL,                -- (MemTotal - MemAvailable) / MemTotal
  disk_used   BIGINT UNSIGNED NOT NULL,             -- bytes, filesystem of /
  disk_total  BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS server_samples_15m (
  ts          DATETIME     NOT NULL PRIMARY KEY,    -- UTC, start of the 15 minutes
  cpu_pct     DECIMAL(5,2) NULL,
  cpu_max     DECIMAL(5,2) NULL,
  load1       DECIMAL(7,2) NOT NULL,
  mem_pct     DECIMAL(5,2) NOT NULL,
  disk_used   BIGINT UNSIGNED NOT NULL,
  disk_total  BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
