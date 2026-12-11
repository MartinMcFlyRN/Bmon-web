-- Monit Installer: monitrc edited by hand for one package (NULL = generated)
ALTER TABLE agent_packages
  ADD COLUMN IF NOT EXISTS monitrc_custom MEDIUMTEXT NULL AFTER ca_file,
  ADD COLUMN IF NOT EXISTS monitrc_generated MEDIUMTEXT NULL AFTER monitrc_custom,
  ADD COLUMN IF NOT EXISTS monitrc_custom_at DATETIME(3) NULL AFTER monitrc_generated,
  ADD COLUMN IF NOT EXISTS monitrc_custom_by VARCHAR(64) NULL AFTER monitrc_custom_at;
