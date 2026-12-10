-- 0.41.0: CA certificates file of the agents installed with a package (set ssl { cacertificatefile }),
-- e.g. /etc/pki/tls/certs/ca-bundle.crt on CentOS/RHEL; empty = Monit's default.
ALTER TABLE agent_packages ADD COLUMN IF NOT EXISTS ca_file VARCHAR(200) NOT NULL DEFAULT '' AFTER httpd_port;
