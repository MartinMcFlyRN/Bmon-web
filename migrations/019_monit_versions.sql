-- 0.35.0: library of Monit binaries (one per version and architecture) and Monit updates of agents.
CREATE TABLE IF NOT EXISTS monit_binaries (
  id           INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
  version      VARCHAR(32)   NOT NULL,              -- e.g. 5.34.4
  arch         VARCHAR(16)   NOT NULL,              -- x86_64, aarch64, arm, i686, riscv64, ppc64le, s390x
  filename     VARCHAR(200)  NOT NULL DEFAULT '',   -- name of the uploaded file
  info         VARCHAR(255)  NOT NULL DEFAULT '',   -- ELF class, linking
  size         INT UNSIGNED  NOT NULL,
  sha256       CHAR(64)      NOT NULL,
  binary_data  MEDIUMBLOB    NOT NULL,
  notes        VARCHAR(255)  NOT NULL DEFAULT '',
  uploaded_by  VARCHAR(64)   NOT NULL DEFAULT '',
  uploaded_at  DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY monit_bin_version_arch (version, arch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The last Monit update asked for each agent (one at a time).
CREATE TABLE IF NOT EXISTS agent_monit_updates (
  host_id        BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  binary_id      INT UNSIGNED  NULL,                -- NULL once the binary is deleted
  target_version VARCHAR(32)   NOT NULL,
  target_arch    VARCHAR(16)   NOT NULL,
  from_version   VARCHAR(32)   NOT NULL DEFAULT '',
  status         VARCHAR(16)   NOT NULL,            -- pending | sent | installed | done | failed | cancelled
  message        TEXT          NULL,
  requested_by   VARCHAR(64)   NOT NULL DEFAULT '',
  requested_at   DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  updated_at     DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What the auto-update script of each agent can do (sent with each request since 0.35.0: "ports,monit").
ALTER TABLE agent_update_state ADD COLUMN IF NOT EXISTS caps VARCHAR(64) NOT NULL DEFAULT '';
