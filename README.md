# Bmon-web

Version **0.13.0**. License: [AGPL-3.0](LICENSE). Web interface of Bmon, a replacement for M/Monit. It reads
the data that [Bmon collector](https://github.com/MartinMcFlyRN/Bmon-collector)
stores in MySQL/MariaDB and presents it with a layout inspired by M/Monit.

Stack: **nginx + PHP-FPM (PHP ≥ 8.2) + MariaDB/MySQL**. No framework and no
Composer dependencies: copy the files, configure, run the migrations.

## What it does

- **Sign-in** with username and password, then a **two-factor code** (TOTP)
  - every user sets up an authenticator app (Google/Microsoft Authenticator, FreeOTP, Aegis, 1Password, Bitwarden…) at the first sign-in, by scanning a QR code (drawn in the browser, no external service) or entering the key; then a 6-digit code is asked at each sign-in
  - a code is accepted once (±30 s for clock drift); wrong codes count as failed sign-ins for the throttling, and 5 of them end the attempt; the password step alone gives no access (5 minutes to enter the code)
  - the seeds are stored encrypted with `monit.credentials_key` (when set)
  - administrators reset the two-factor of a user (Admin → Users → the user → *Reset two-factor*, or `bin/bmon-web user:reset-2fa`): the user's sessions end and they set it up again at the next sign-in
  - sessions opened before 0.25.0 end at the upgrade: everybody signs in again with the second factor
  - **Remember this computer**: ticked when entering the code, that browser asks only for the password for 30 days (Admin → Configuration → *Remember a computer after the two-factor code*; 0 turns it off). A random cookie whose hash is in the database; it never signs in without the password. Forgotten on expiry, on a password change, a two-factor reset, a role change or when the account is disabled; listed in My account (*Forget*, *Forget all*), and an administrator can forget them for a user (Admin → Users → the user)
  - passwords hashed with Argon2id (bcrypt if PHP lacks Argon2), rehashed transparently when the algorithm changes
  - login throttling: per IP (20 failures / 15 min) and per username+IP (5 / 15 min), so an attacker cannot lock a known account out from everywhere
  - same response time for existing and non-existing usernames
  - session id regenerated at sign-in, idle timeout (1 h) and absolute timeout (12 h)
  - `HttpOnly`, `SameSite=Lax`, `Secure` session cookie
- **Users** (Admin → Users): create, edit, disable, delete, reset password
  - two roles as in M/Monit: **Administrator** and **User**
  - changing a password, disabling an account or changing its role ends all of that user's sessions immediately
  - an admin cannot delete/disable/demote their own account, and the last active admin cannot be removed
- **My account**: full name, e-mail, password change (ends the other sessions)
- **Audit log** (Admin → Audit log): sign-ins, failures, throttling, user changes
- **Dashboard**: host and service totals read from the collector database, with the lists of offline hosts, hosts with failing services, and failing services (host, service, failing checks, last error message, failing since). Services of offline hosts are counted apart, since their state is stale.
- CSRF token on every form, strict Content-Security-Policy (no inline scripts or styles), only `public/` exposed by nginx
- `bin/bmon-web` CLI: migrations and user management (first admin, password reset)

- **Status**: list of all hosts with state (OK / N failing / offline), CPU, memory, load, failing/total services and last report
- **Deleting a host** (administrators): on the page of an offline host, *Delete host* (confirmed by typing its name) removes it with everything about it — services, events and service groups in the collector database, name, notes, Monit address, inventory, AgentConf checks, published versions, auto-update state and download links. The audit log keeps a line about it. If its Monit reports again, it comes back as a new host. Several offline hosts at once: select them in the Agent list and press *Delete offline agents* (confirmed by typing how many they are). Needs `GRANT DELETE ON bmon_collector.hosts`.
  - filters All / OK / Failing / Offline with counts, search by host name or address, sortable columns, 100 hosts per page
- **Host page** (click a host): host and Monit details, every service with its state (failing checks decoded from the Monit status, not monitored, initializing, pending action) and a summary per type: load/CPU/memory/swap for the system, space and inodes for filesystems, PID/uptime/CPU/memory for processes, response time for remote host ports and ping, size and modification time for files, exit status and output for programs, link and traffic for network interfaces; "All values" shows every metric Monit sent. Plus service groups and the last 30 events. The services table can be sorted by status, name, type, "since" and last check.
- **Auto-refresh** (off, 5 s, 10 s, 30 s, 1 min) on Dashboard, Status and host pages, remembered per browser; it pauses while the tab is hidden, you are typing or an "All values" panel is open. The sort order is kept across refreshes.

- **Host name and notes** (host page, administrators): the name sent by Monit can be replaced by a name set in Bmon, used everywhere in Bmon-web (lists, search, sorting, dashboard, AgentConf, Slack report) while the page still shows the name in Monit; empty it to go back to Monit's name. Monit's reports never overwrite it. A **Notes** box keeps free text about the host (customer, contacts, procedures…), visible to every user.
- **Inventory**: define inventory items (name and description) in Agent → Inventory (searchable), edit or delete them; each item page lists the hosts that carry it. Items are added to a host (one field: type to search the defined items, Enter or click to add) or removed in the Inventory panel of its agent page (Agent → Manage → the agent); a host's status page shows its items read-only. Deleting an item removes it from every host. Only administrators can change the inventory.
- **Service actions** (administrators): on the host page every service has Start, Stop, Restart and Monitor/Unmonitor, sent to the Monit agent of the host like M/Monit does. See [Service actions](#service-actions).
- **No notify** (administrators): in the same Action menu, mute the Slack notifications of a service for 1 hour, 4 hours, 24 hours, 7 days or until enabled again; it is marked on the host page and listed in Status → *services with notifications off*. Bmon-collector 0.9.0 reads them with `BMON_MUTES_TABLE=<database of Bmon-web>.service_mutes` (and `GRANT SELECT` on that table to its database user): no "service failed" for a muted service, nor the "service OK" of a failure that was not notified. Events are still recorded and shown here.
- **Slack report** from the command line: `bin/bmon-web report:slack` posts the failing services of this moment to a Slack channel. See [Slack report](#slack-report).
- **AgentConf** (administrators): prepare the Monit checks of each agent from 27 templates, edit them, check them with `monit -t` and download them as a zip for `/etc/monit/conf.d/`. See [AgentConf](#agentconf).

Coming next: Reports.

## Layout

```
public/          web root: index.php (front controller) and assets/
src/             application code (namespace Bmon\Web)
templates/       plain-PHP templates
migrations/      SQL migrations, applied by bin/bmon-web migrate
config/          config.example.php
deploy/          nginx and PHP-FPM pool examples
bin/bmon-web     command line tool
```

## Database

Bmon-web keeps its own tables (`users`, `login_attempts`, `audit_log`, `inventory`, `host_inventory`, `agent_checks`, `download_links`, `host_meta`, `settings`, `service_group_defs`, `agent_check_groups`) in a
separate database and **reads** the collector database (it only deletes rows of
its `hosts` table, when an administrator deletes an offline host). Both must be
on the same MySQL/MariaDB server.

```sql
CREATE DATABASE bmon_web CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'bmon_web'@'localhost' IDENTIFIED BY '...';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
  ON bmon_web.* TO 'bmon_web'@'localhost';
GRANT SELECT ON bmon_collector.* TO 'bmon_web'@'localhost';
-- only to delete offline hosts (services, events and groups follow by cascade):
GRANT DELETE ON bmon_collector.hosts TO 'bmon_web'@'localhost';
```

## Installation (Debian 12/13)

```sh
apt install nginx php-fpm php-mysql php-mbstring

git clone https://github.com/MartinMcFlyRN/Bmon-web /opt/bmon-web
useradd --system --no-create-home --shell /usr/sbin/nologin bmon-web
install -d -o bmon-web -g bmon-web -m 700 /var/lib/bmon-web/sessions
install -d -o bmon-web -g bmon-web -m 750 /var/log/bmon-web

install -d -m 750 -g bmon-web /etc/bmon-web
install -m 640 -g bmon-web /opt/bmon-web/config/config.example.php /etc/bmon-web/config.php
editor /etc/bmon-web/config.php        # database password, timezone

# PHP-FPM pool (adjust the PHP version in the path)
cp /opt/bmon-web/deploy/php-fpm-pool.conf /etc/php/8.4/fpm/pool.d/bmon-web.conf
systemctl reload php8.4-fpm

# nginx vhost (set server_name and certificates)
cp /opt/bmon-web/deploy/nginx.conf /etc/nginx/sites-available/bmon-web
ln -s ../sites-available/bmon-web /etc/nginx/sites-enabled/
nginx -t && systemctl reload nginx

# tables and first administrator
cd /opt/bmon-web
BMON_WEB_CONFIG=/etc/bmon-web/config.php php bin/bmon-web migrate
BMON_WEB_CONFIG=/etc/bmon-web/config.php php bin/bmon-web user:create admin --admin --name="Your Name"
```

The pool runs as `bmon-web`, which only needs read access to `/opt/bmon-web`
and `/etc/bmon-web/config.php`. Publish the interface **over HTTPS only**; to try
it over plain HTTP set `'session' => ['secure' => false]`, otherwise the browser
will not send the session cookie back.

### Upgrading

```sh
cd /opt/bmon-web && git pull
BMON_WEB_CONFIG=/etc/bmon-web/config.php php bin/bmon-web migrate
```

`migrate` applies only what is missing and can be re-run safely. Read the
CHANGELOG for version-specific notes (e.g. 0.6.0 needs the `DROP` privilege).

## Service actions

Bmon-web sends the action to Monit's httpd on the host
(`POST /_doaction`, the same request as `monit restart nginx`), using the address,
port, SSL flag and credentials that the host puts in its reports and that
**bmon-collector ≥ 0.5.0** stores. Monit accepts the action at once and runs it in
the background; the result shows up with the next report (the service shows
"pending: …" meanwhile, and the action appears in Recent events).

Requirements on each host (details in the Bmon-collector README):

- `set mmonit` without `and register without credentials`;
- `set httpd` listening on an address the Bmon-web server can reach, with
  `allow <Bmon-web server address>`;
- the host must be online in Bmon (actions are disabled for offline hosts).

Bmon-web connects to the httpd address Monit reports, or to the address the
reports come from when httpd listens on all interfaces or on loopback. When that
is not reachable — typically a private IP while Bmon-web must use the public one
— set the address (and, if a NAT changes it, the port) with **Edit address**
under "Service monit" in the Monit box of the host page. It is used for the
actions and for the reachability dot; the reported address stays visible as
"httpd (reported)". Empty = automatic again.

If bmon-collector encrypts the passwords (`BMON_CREDENTIALS_KEY`), put the same
key in `monit.credentials_key`. Every action, successful or not, is written to the
audit log. When something is missing, the host page says what (no httpd, no
credentials, key mismatch, Monit unreachable, credentials refused, address not
in the `allow` list).

The Monit box of the host page has a **Service monit** row: green dot when
Monit httpd answers `GET /_ping` and accepts the stored credentials, red when it
is unreachable, refuses the credentials or does not allow this server (the
reason is in the tooltip). The check runs in the background after the page has
loaded, with a 4-second timeout, so an unreachable host does not slow the page.

### HTTPS to Monit with your own CA

By default Monit httpd speaks plain HTTP, so the httpd password and the actions
travel in clear. To use HTTPS with certificates you issue, and have Bmon-web
accept only those:

1. **Create the CA** once, on a safe machine (keep `ca.key` offline):

   ```sh
   openssl req -x509 -newkey rsa:4096 -sha256 -days 3650 -nodes \
     -keyout ca.key -out ca.crt -subj "/O=Example/CN=Bmon Monit CA" \
     -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign"
   ```

2. **Issue a certificate for each host.** The subjectAltName must contain the
   address Bmon-web connects to: the reported httpd address, or the one set with
   **Edit address** (e.g. the public IP), as `IP:` or `DNS:`.

   ```bash
   H=web1; ADDR="IP:203.0.113.10,DNS:web1.example.com"
   openssl req -newkey rsa:2048 -nodes -keyout $H.key -out $H.csr -subj "/CN=$H"
   openssl x509 -req -in $H.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 825 -sha256 -out $H.crt \
     -extfile <(printf "subjectAltName=$ADDR\nextendedKeyUsage=serverAuth\nbasicConstraints=CA:FALSE\n")
   cat $H.key $H.crt > $H-monit.pem      # Monit wants key + certificate in one file
   ```

3. **On the host**: copy the pem as `/etc/monit/monit.pem`, next to monitrc
   (`chown root:root`, `chmod 600`; the directory is *Monit directory on the
   agents* in Admin → Configuration), and enable SSL in `set httpd` — the
   AgentConf template "Reporting to Bmon" does it when *HTTPS certificate* is
   filled in:

   ```
   set httpd port 2812 and
       with ssl {
           pemfile: /etc/monit/monit.pem
       }
       use address 0.0.0.0
       allow 203.0.113.5
       allow admin:"…"
   ```

   then `monit -t && monit reload` (if httpd does not switch to HTTPS, `monit quit`
   and start it again). With the next report Bmon-web uses `https://`.

4. **In Admin → Configuration → Monit actions**: paste `ca.crt` in *CA
   certificate* (only the certificate, never `ca.key`) and turn on *Verify the
   certificate of Monit httpd*. With a CA set, only certificates issued by it are
   accepted, not the public CAs of the server. *Check the name in the
   certificate* (on by default) also requires the address to be in the
   subjectAltName: turn it off only if the certificates do not carry the
   addresses. *Require HTTPS to Monit httpd* refuses actions and the
   reachability check toward hosts still on plain HTTP.

When the check fails, the tooltip of the Service monit dot and the action
message say why: certificate not issued by the configured CA or expired,
address not in the certificate, port not speaking HTTPS, host not on HTTPS
while it is required. Several CAs can be pasted one after the other (e.g. while
replacing one).

## Slack report

`bin/bmon-web report:slack` posts to a Slack channel the active alerts of that
moment, one numbered line each, like M/Monit's summary:

```
Active alerts summary:
1) db1.example.it: failed protocol test [MYSQL] at [localhost]:3306 [TCP/IP] -- MYSQL: Access denied
2) mail.example.it: process is not running
3) old.example.it: No report from Monit: the network, the host or Monit is down. Last report was 10 Nov 2026 14:49:59 +0100
```

A line is a failing service of an online host (the message of its last failure
event, as Monit wrote it) or an offline host. Lines are sorted by host name;
host names link to their page in Bmon when `app.url` is set. The title and the
"no alerts" text are configurable (`slack.title`, `slack.no_alerts`), e.g.
`'title' => 'Riepilogo Allarmi Attivi:'`.

1. In Slack, create an app with an **Incoming Webhook** for the channel
   (<https://api.slack.com/messaging/webhooks>) and copy its URL.
2. In the config:

   ```php
   'app'   => ['url' => 'https://bmon.example.com'],   // host names become links
   'slack' => [
       'webhook_url' => 'https://hooks.slack.com/services/T…/B…/…',
       'title'       => 'Active alerts summary:',
   ],
   ```
3. Try it: `bin/bmon-web report:slack --dry-run` prints the message without
   sending it; without `--dry-run` it is posted.

Options:

| | |
|---|---|
| `--webhook=URL` | use this webhook instead of `slack.webhook_url` (e.g. another channel) |
| `--only-if-failing` | send nothing when no service is failing and no host is offline |
| `--no-offline` | leave out the offline hosts |
| `--dry-run` | print the Slack payload (JSON) instead of sending it |

Exit status 0 when sent (or nothing to send with `--only-if-failing`), 1 on
error, with the reason on stderr; the webhook URL is never printed. For
periodic reports use cron, as the user that can read the config:

```
# every morning at 8:00, and every 15 minutes only if something is failing
0 8 * * *     bmon-web  BMON_WEB_CONFIG=/etc/bmon-web/config.php php /opt/bmon-web/bin/bmon-web report:slack
*/15 * * * *  bmon-web  BMON_WEB_CONFIG=/etc/bmon-web/config.php php /opt/bmon-web/bin/bmon-web report:slack --only-if-failing
```

Very long lists: Slack truncates messages over 40000 characters, so the list
stops before that with "…and N more alerts" (a few hundred lines).

## Monitoring server charts

The dashboard shows the load of the server running Bmon-web (and usually the
collector and MariaDB): CPU usage, load average (1 minute, with the number of
CPUs as a dashed line), memory used and the disk of `/` (used, with its size),
over 6 hours, 24 hours, 7 days or 30 days; hovering (or touching) a chart shows
the time and value of a point. The data comes from `bin/bmon-web sample`, run
every minute from cron:

```
# /etc/cron.d/bmon-web
* * * * *  bmon-web  BMON_WEB_CONFIG=/etc/bmon-web/config.php php /opt/bmon-web/bin/bmon-web sample
```

Each run reads `/proc/stat`, `/proc/loadavg`, `/proc/meminfo` and the free space
of `/` and writes one row (a few tens of milliseconds). One row per minute is
kept for 2 days, one per 15 minutes (averages; the CPU maximum too) for 90 days:
about 3000 + 8600 small rows. `sample --verbose` prints what it recorded. Until
the first samples arrive, the dashboard shows the cron line to add.


## Agent charts

Status → the *Charts* column (or *Charts* on the host page) shows
CPU usage, load average (1 minute, with its CPUs as a dashed line), memory and
swap used of the agent over 6 hours, 24 hours, 7 days or 30 days. The values
come from the **system check** that its Monit reports (template "System"):
the collector keeps only the current values, so the same `bin/bmon-web sample`
of the cron job above also copies them, with one `INSERT … SELECT` for all the
agents whose system check is fresh (reported in the last 3 poll intervals,
at least 3 minutes). No system check, no charts and no icon. Retention as for
the monitoring server: one row per agent and minute for 2 days, one per 15
minutes for 90 days (tables `host_samples`, `host_samples_15m`).

Measured with 400 agents: about 10 ms per minute, 0.2 s every 15 minutes for
the averages and the clean-up, about 100 MB for the 2 days of minutes and
250 MB for the 90 days of averages. Deleting an offline host deletes its samples.

Agent → Manage has a *Charts* column: the chart icon when the agent has the
system check (`bmon-system.conf`: a check from the "System" template, enabled,
for the agents managed in Bmon; the system check reported by Monit for the
unmanaged ones), linking to the charts; a crossed-out red chart when it is
missing, linking to Add check → System. **Without system check (N)** lists
only those.

## AgentConf

The **AgentConf** menu (administrators only) prepares Monit configurations for
the agents, to install on each node with all its checks ready.

- **Menu**: **Agent** is a dropdown with **Manage** (the agents and their
  checks), **Inventory**, **Group Checks**, **Custom Templates**, **Monit Installer**
  and **Monit versions**.
- **Searching agents**: the box of the Manage list searches name, address, OS
  and Monit version; the **Advanced search** flag adds fields for **OS**
  (distribution name, version or codename from the OS information check),
  **Kernel**, **Inventory** (item name), **Check** (a check prepared in Bmon or
  a service reported by Monit) and **Monit version**. Each field matches part
  of the text, and every filled field must match.
- **Deploy configuration** (several agents): select them in the Manage list
  and press *Deploy configuration*; each is published as with *Deploy
  configuration to host* (unmanaged agents and agents missing required checks
  are skipped); up to 25 are started at once, the others install the new
  version at their next auto-update run.
- When Bmon-web cannot be reached (network error, HTTP 502/503/504) the
  auto-update check ends with status 0, so its Monit does not alert: the agent
  page shows the last contact instead.
- **Unmanaged agents**: *Unmanage* on the agent page leaves the checks of
  that agent to files written by hand on the host. Bmon then hides and refuses
  everything that prepares or deploys checks (Add check, groups, zip, Deploy),
  and answers "nothing to install" to its auto-update script, so the files are
  never replaced; inventory, listening ports and the services Monit reports
  stay. *Manage from Bmon* goes back (the checks prepared before are kept).
- **Export CSV** (under the Manage list): the agents listed, with the same
  search and order, as a CSV with agent name, kernel and public IP (public
  IPv4 then IPv6 addresses from the OS information check, or the report
  address when that is public; separated by spaces).
- **Monit Installer**: packages to set up Monit on a new server. *Add package* asks
  for a name, the install directory (default `/usr/local/monit`), the **Monit
  binary** and the **monit.pem** (private key + certificate for HTTPS), the
  httpd user, password and port; the binary and the pem are stored in the
  database (key and password encrypted with `monit.credentials_key`). Each
  package has a **permanent link** `/pkg/<64 hex>` (it does not expire; *New
  link* replaces it) giving a tar.gz to extract in the install directory (only
  `tar` is needed on the server, not `unzip`):

  ```
  bin/monit                      the uploaded binary
  conf/monitrc                   set daemon 60, log syslog, pid and state files,
                                 id file <dir>/monit.id, event queue,
                                 include <dir>/conf.d/*.conf
  conf/monit.pem                 the uploaded certificate
  conf.d/bmon-00-bmon.conf       Reporting to Bmon (set mmonit, set httpd with ssl)
  conf.d/bmon-bmon-update.conf   Bmon auto-update
  conf.d/bmon-os-info.conf       OS information
  script/bmon-update.sh, script/bmon-osinfo.sh
  ```

  **Duplicate** (on the package page) makes a copy with its own link: binary,
  certificate, httpd user and password, CA file and monitrc are copied, so a
  variant needs only the changes. **conf/monitrc can be edited** for one package
  under *Contents of the package*: the `include <dir>/conf.d/*.conf` line is
  required and `monit -t` must accept it with the checks of the package. An
  edited monitrc no longer follows the install directory and the CA file (the
  page says when the generated one changed); *Restore generated* goes back.
  The deploys of the agents never change monitrc.

  The checks are rendered when the package is downloaded, from the required
  templates and Admin → Configuration (collector URL and credentials, Bmon-web
  address, interval), with the paths of the install directory. The package page
  shows the link, the install commands
  (`mkdir -p <dir>; chmod 700 <dir>; cd <dir> && wget … && tar -xzf …;
  bin/monit -c conf/monitrc -t; bin/monit -c conf/monitrc`, and an `@reboot`
  line added to root's crontab with `crontab -` to start Monit at boot), the files with
  their content and `monit -t`, the number of downloads, and warns when the
  Configuration (Monit include, script and monitrc directories, Monit binary)
  does not match the layout, since later zips and publications use it. Uploads
  need `client_max_body_size 40m` in nginx and `upload_max_filesize = 32M`,
  `post_max_size = 34M` in PHP (as in `deploy/`).
- **Custom Templates**: your own templates, with fields like the built-in ones.
  Each field has a key, a label, a type (text, whole number, number, name,
  path, host/IP, URL, password/token — the type decides the accepted values,
  never quotes, spaces or new lines), a default, required/optional and a help
  text. The configuration uses `{{key}}` (and `{{name}}`, the check name);
  a line starting with `?key ` is kept only when that optional field is filled;
  `$HOST` is the agent name, as in Monit. An optional script is attached to the
  checks made from it. The page shows the result with the default values,
  checked with `monit -t`. Custom templates appear in *Add check* (agents and
  groups) under “Custom templates”; checks made from them are copies. The list
  has icons to edit, clone (“… (copy)”) and delete each template.
- **Group Checks**: a group is a set of checks to add to an agent in one go
  (e.g. “Web server” = nginx, php-fpm, certificate). Its checks are added and
  edited like the checks of an agent (templates, custom templates, scripts,
  service groups). On the agent page, **Add group checks** (next to *Add check*)
  lists the groups with their checks: *Add the group* copies all of them into
  the agent with the same names, enabled state, scripts and service groups. It
  is all or nothing: if even one of them (same name or same script) is already
  on the agent, nothing is added and the clashing checks are listed. A group can
  be added again any time, e.g. after deleting its checks from the agent. The
  copies are independent — changing or deleting the group later does not change
  the agents.
- **Variables**: checks, Group Checks and Custom Templates can use values that
  Bmon-web fills in for each agent when it builds its zip (download, deploy) and
  when it validates it with `monit -t`:

  | Variable | Value |
  |---|---|
  | `{{agent.name}}` | host name reported by Monit (like `$HOST`) |
  | `{{agent.display_name}}` | name in Bmon (custom name; may contain spaces) |
  | `{{agent.id}}`, `{{agent.monit_id}}` | id in Bmon, Monit ID |
  | `{{agent.report_ip}}` | address the reports come from |
  | `{{agent.ip1}}`, `{{agent.ip2}}`, … | public IPv4 addresses, in interface order |
  | `{{agent.ipv6_1}}`, … | public IPv6 addresses |
  | `{{agent.private_ip1}}`, … | private IPv4 addresses (10/8, 172.16/12, 192.168/16, 100.64/10) |
  | `{{agent.monit_address}}` | address Bmon-web uses for the Monit httpd |
  | `{{agent.os_id}}`, `{{agent.os_version}}`, `{{agent.arch}}` | from the OS information check |
  | `{{bmon.url}}`, `{{bmon.web_address}}` | Bmon-web URL and address (Configuration) |

  The IP addresses come from the **OS information** check (its script reports
  the global addresses of the interfaces, `ips="…"`); without them,
  `{{agent.ip1}}` is the report address when that is public. A variable name
  Bmon-web does not know is refused when the check is saved; a variable without
  a value for the agent (e.g. `{{agent.ip2}}` on a host with one public IP)
  blocks its download and deploy, with a notice on the agent page. The check
  editor lists the variables with the values of the agent.
- **Required checks**: every agent must have, enabled, **Reporting to Bmon**,
  **Bmon auto-update** and **OS information**. The first time the page of an
  agent without checks is opened they are added automatically (Reporting to
  Bmon keeps the httpd user, password, port and HTTPS the agent reports, or
  generates a password); if one is deleted or disabled, the page says so, the
  zip cannot be downloaded (also through download links) and nothing can be
  published until *Add the required checks* puts it back (it re-enables a
  disabled one, or creates it from the template).
- **Agents**: the list shows all agents, offline ones included (marked
  *Offline*: their zip can still be downloaded and installed by hand; a button
  hides them), with the services they report and the checks prepared in Bmon. Search by name, address, OS or Monit version; click a
  column title to sort by it (again to reverse).
- **Agent page**: the checks prepared in Bmon (one file each), and the checks
  currently on the agent as Monit reports them, marked *managed* when a Bmon
  file defines them. For those not managed, **Create check** opens the closest
  template with the same name.
- **Add check**: a gallery of templates based on the Monit manual, with the
  paths of Debian/Ubuntu packages and systemd units: system resources,
  OS information, filesystem; nginx, Apache, MariaDB/MySQL, PHP-FPM, OpenSSH, Postfix, Dovecot,
  Redis, Memcached, cron, any service by PID file or command line; HTTPS website
  with certificate expiry, HTTP page, TCP port, ping; file integrity, freshness,
  size and content, directory freshness; custom script, network interface;
  "Reporting to Bmon" (`set mmonit` + `set httpd` for actions; its collector URL
  comes from *Collector URL*, *Collector user* and *Collector password* in Admin →
  Configuration, the HTTPS certificate from *Monit directory on the agents*,
  default `/etc/monit`, as `<directory>/monit.pem`); your own ones from Agent → Custom Templates.
  Port tests over TLS (HTTPS, IMAPS, POP3S, SMTPS, TLS) say explicitly whether
  Monit verifies the certificate (*TLS certificate*): Monit 6.1 verifies it by
  default and fails when the test address (127.0.0.1, an IP) is not the name in
  the certificate, so tests on 127.0.0.1 are written with `verify: disable`. A
  template asks for a few values (checked, so they cannot break the syntax) and
  produces the configuration. The check is a **copy**: from then on it is plain
  text, edited freely for that service only — templates are never linked to the
  checks made from them, so no change elsewhere ever alters an existing check.
  Checks can be renamed, disabled or deleted, also several at once: select them
  in the list of the agent (or of a Group Check) and press *Delete selected checks*.
- **OS information**: Monit reports only the kernel ("Linux 6.12…"). The
  "OS information" template (System category) adds a `check program` with an
  attached script, `bmon-osinfo.sh`, that reads `/etc/os-release` (parsed, never
  executed; fallbacks for lsb_release, redhat/debian/alpine release files,
  macOS and BSD) and prints one line, `BMON_OS pretty="Debian GNU/Linux 12
  (bookworm)" id="debian" version="12" …`. It always exits 0, so it never
  alerts. Bmon-web reads that line from the reports and shows the OS on the
  host page and in the Status list instead of the kernel. The value appears
  after about two runs of the check (Monit reads a program's result at the
  following run).
  Next to it Bmon-web shows the distribution's logo when
  `public/assets/os/<id>.svg|png|webp` exists (`<id>` as in `/etc/os-release`,
  e.g. `debian.svg`); no logos are shipped, as they are trademarks of their
  owners — put there the official files you may use. Otherwise a neutral badge
  with the initials is shown. Those files are ignored by git.
- **Service groups**: Monit groups (`group <name>`) are defined in Admin →
  Service groups and chosen with checkboxes when adding or editing a check. They
  are not written in the editable text: the zip (and `monit -t`) adds a
  `group <name>` line after the check statement, so renaming or deleting a group
  updates every check that uses it. The Admin page also lists the groups the
  agents already report but that are not defined in Bmon, with an "Add" button.
- **Attached script**: each check can carry one script (file name + text), for
  example the program run by a "Custom script" check. The zip installs it in
  the script directory, `agentconf.script_dir` (default
  `<monit_dir>/bmon-scripts/`), with mode 0755. It must not be the Monit include
  directory itself: Monit would read the scripts as configuration. Shell
  scripts are checked with `sh -n` / `bash -n` when saved, Windows line endings
  are converted, and Bmon warns when a check uses a file of the script
  directory that no check attaches. The zip carries the list of the scripts it
  installs (`.bmon-files`), so the next install removes exactly those files and
  never anything else in that directory.
- **Validation**: when `monit` is installed on the Bmon-web server, every save
  runs `monit -t` on the agent's enabled checks together, so syntax errors and
  duplicate service names are caught before the download (with "Save anyway"
  for syntax that only a newer Monit on the agents understands). Programs and
  scripts exist on the agents, not on the Bmon-web server, so for the check the
  path of a `check program` is replaced by a stub, and "Program does not exist"
  warnings are ignored. `include` is not allowed in a check.
- **Download tar.gz**: `bmon-<name>.conf` for each enabled check, the attached
  scripts in `bmon-scripts/`, and a `README.txt` with the commands to install it
  (only `tar` and `gzip` are needed on the agent, not `unzip`):

  ```sh
  # both directories belong to Bmon: emptied, so deleted checks and scripts go away
  mkdir -p /etc/monit/conf.d SCRIPT_DIR
  find /etc/monit/conf.d SCRIPT_DIR -mindepth 1 -maxdepth 1 -exec rm -rf {} +
  T=$(mktemp -d) && tar -xzf FILE.tar.gz -C $T
  cp $T/bmon-*.conf /etc/monit/conf.d/ && chmod 600 /etc/monit/conf.d/bmon-*.conf
  cp -pR $T/bmon-scripts/. SCRIPT_DIR/
  rm -rf $T
  MONIT -c MONITRC -t && MONIT -c MONITRC reload
  ```

  `MONIT` is *Monit binary on the agents* in Admin → Configuration (default
  `monit`, from the PATH; set the full path, e.g. `/usr/local/bin/monit`, when
  it is not in the PATH) and `MONITRC` is `<Monit directory on the agents>/monitrc`.
  The "Bmon auto-update" check gets the same binary (`--monit`), for `monit -t`,
  reload and restart.

  The README inside the tar.gz has these commands with the real directories.
  **The include directory and the script directory are used only by Bmon**:
  anything else in them is deleted at each install (Admin → Configuration
  refuses system directories and the monitrc one). Keep your own checks in
  another directory included by monitrc.
- **Download link for the servers**: the Download button opens a dialog with
  "Download tar.gz now" (to your computer) and **Create link**: a URL that works
  without signing in, to download the tar.gz directly on the agent, shown together
  with the commands to paste there (curl + install):

  ```
  https://bmon.example.com/dl/<43 random characters>
  ```

  The token has 256 random bits and only its SHA-256 is stored, so the link is
  shown once, when it is created. It expires after `agentconf.link_ttl_hours`
  (24); creating a new link disables the previous one, and it can be revoked.
  The tar.gz is built at download time, with the current checks. Every download
  is in the audit log with its IP address. Expired, revoked or unknown links
  answer `410`/`404` with a plain-text message. Links are built on `app.url`,
  which must be reachable from the agents; note that the token is also written
  in the web server's access log.

  If a check has the same name as a service defined in another file on the
  host, Monit refuses the configuration ("Service name conflict"): remove the
  old definition when you move a check to Bmon.

### Auto-update

Once installed by hand (or with a package of Agent → Monit Installer), an agent can
update itself: on its page, **Deploy configuration to host** makes the current
enabled checks the version the agent downloads, and the **Bmon auto-update**
check (template in "Monit settings") installs it.

1. Add to the agent the checks **Reporting to Bmon** (its `set httpd` password
   is the key of the auto-update) and **Bmon auto-update** (Bmon-web URL as the
   agent reaches it, how often to ask).
2. Install the zip by hand once, as above, and restart Monit if `set httpd`
   moved into the Bmon files.
3. From then on: edit the checks and press **Deploy configuration to host**. It
   publishes the version and sends "start" to the auto-update check through
   Monit httpd, so the agent installs it at its next Monit cycle. If the agent
   cannot be reached (offline, httpd not reachable), the version stays
   published and the agent takes it at its next periodic run (every N
   minutes). The button also works when nothing changed but the agent is not
   up to date (e.g. after a rollback), and is disabled when the agent already
   runs the current configuration.

What `bmon-update.sh` does at each run:

- reads the Monit ID (from `set idfile`) and the first `allow user:password`
  of the Bmon file with `set httpd` (else of monitrc): changing the password in
  the "Reporting to Bmon" check changes the key too, once installed;
- asks `GET /agent/v1/config`, signed with HMAC-SHA256 keyed with that password
  (the password never travels and never appears on a command line). Bmon-web
  accepts the signature if it matches the password Monit reports or the one of
  the agent's AgentConf checks, the timestamp is within 5 minutes and not older
  than the previous request, and — unless *Auto-update only from the address of
  the reports* is off — the request comes from the address of the reports;
- answers `204` when the published version is already installed; otherwise
  receives the zip, checks its SHA-256 and the HMAC signature Bmon-web put on
  it (a zip from anyone else is refused);
- backs up the include and script directories, **empties them**, installs the
  zip, runs `monit -t`: if it fails, restores the backup and reports
  *Rolled back* with the output (that version is not retried by the periodic
  runs; *Deploy configuration to host* tries again);
- reports *Installed* and reloads Monit, or restarts it (detached, through
  systemd when Monit runs under it) when the `set httpd` settings changed —
  a reload would keep the old certificate and password.

The agent page shows the published version, the one on the agent (*Up to
date*, *Update pending*), the last install with its output, and the reason of
the last refused request, refreshed every 5 seconds; the agent list has an Auto-update column. State is
kept on the agent in `/var/lib/bmon-update/`. Requirements on the agent: `sh`,
`curl`, `tar`, `gzip`, `openssl`, `od` (all standard; `unzip` is no longer
needed since 0.42.0: the script receives the configuration as a tar.gz). A deploy is refused when
`monit -t` rejects the checks on the Bmon-web server or required checks are
missing; it warns when the set has no auto-update check (the agent would stop
updating itself) or no httpd password. Every deploy, download, install and
rollback is in the audit log.

The scripts of **Bmon auto-update** and **OS information** always go in the
zip in the version bundled with Bmon-web (`resources/agentconf/`), whatever
the copy stored in the check: upgrading Bmon-web and deploying each agent once
brings every agent the new scripts.

#### Monit versions and Monit updates

**Agent → Monit versions** keeps Monit binaries, one per version and
architecture: upload the tarball from mmonit.com
(`monit-5.34.4-linux-x64.tar.gz`, its `bin/monit` is taken) or the `monit`
executable. The architecture (x86_64, aarch64, arm, i686, riscv64, ppc64le,
s390x) comes from the ELF header and the version from the binary (or type it).
Uploading the same version and architecture again replaces the binary.

To update agents, select them in **Agent → Manage** and press **Update Monit**
(or *Update Monit…* in the **Monit binary** panel of an agent). The next page
lists the agents with their architecture (from Monit's report or the OS
information check), current version and the path the binary is written to, and preselects the newest uploaded
version above it; agents without a binary for their architecture, or whose
auto-update script is too old, are shown with the reason. The update goes
through the Bmon auto-update check, started at once via Monit httpd (or at
its next run):

1. Bmon-web answers with `X-Bmon-Tasks: monit`; the script downloads the
   binary from `/agent/v1/monit`, signed with the httpd password like the zip,
   and checks the signature and the SHA-256;
2. the new binary must run (`monit -V` says the expected version: a wrong
   architecture or missing libraries stop here) and accept the configuration
   (`monit -t`);
3. the binary is written at the `--monit` path of the auto-update check
   (Configuration → *Monit binary on the agents*, e.g.
   `/usr/local/monit/bin/monit`): downloaded and checked in that directory,
   the current one kept next to it as `monit.previous`, then renamed over it;
   Monit restarts with it (systemd, or quit and start with that binary),
   detached; the restart helper and the failure note stay in that directory
   too (`.bmon-monit-*`);
4. if the new Monit daemon is not running that binary 30 seconds after the
   restart (watched as a process through its pid file or `/proc`, not
   through httpd, which usually does not allow localhost), the old binary
   goes back and Monit restarts again; the next run reports it with the
   restart log (`.bmon-monit-restart.log` next to the binary). After a roll
   back `monit` and `monit.previous` are the same (old) binary.

The **Monit binary** panel of the agent page and the Monit column of the list
follow the update: *waiting*, *downloading*, *restarting*, *updated to …*
(when Monit reports the new version) or *failed* with the reason. A waiting
update can be cancelled. The auto-update script needs Bmon-web 0.35.0 or later:
deploy each agent once.

#### Listening ports (on demand)

The **Listening ports** panel of the agent page lists the TCP and UDP ports
that have something listening on the server, with address, whether it is
reachable from outside (*All interfaces*, *This host only*, a specific
address), process name and PID, and the usual service of the port
(`/etc/services`). Nothing runs on a schedule: **Scan listening ports** marks
a scan as requested and sends "start" to the auto-update check; at its next
request Bmon-web answers with `X-Bmon-Tasks: ports`, the script runs
`ss -tulpn` (or `netstat -tulpn`) and posts the output to `/agent/v1/ports`,
signed like the other requests. The list opens a few seconds later (otherwise it stays closed: **Show results** opens the last scan), grouped **By port** (protocols, processes and addresses of each port) or **By service** (the ports of each process), or as **All sockets**; if the
agent cannot be reached the scan is done at its next periodic run. The last
scan is kept with its time; the button needs the auto-update check and a
deploy with Bmon-web 0.27.0 or later. Monit runs the script as root, so the
process names of every user are visible.

To enable the validation, install Monit on the Bmon-web server without running
it (`apt install monit && systemctl disable --now monit`); PHP-FPM must allow
`proc_open` (it is enabled by default). Set `agentconf.monit_binary` if it is
not in the PATH, or to `'none'` to disable the checks.

## Configuration

Most settings are edited in **Admin → Configuration** (administrators): name,
public URL, time zone, sessions and sign-in limits, trusted proxies, Monit
actions, Slack report, AgentConf. Each field shows where its value comes from —
*set here*, *from config.php* or *default* — and can be reset. Precedence:
value saved in Admin → Configuration > `config.php` > default; a value equal to
the `config.php` one is not stored, so it keeps following the file. The Slack
webhook is a secret: it is never shown again, only whether it is set.

`/etc/bmon-web/config.php` (PHP array; lookup: `$BMON_WEB_CONFIG`,
`/etc/bmon-web/config.php`, `config/config.php`) keeps what must not be changed
from the browser:

| Key | Default | |
|---|---|---|
| `db.dsn` / `db.user` / `db.password` | `bmon_web` on localhost | PDO DSN of the Bmon-web database |
| `collector_db` | `bmon_collector` | database of bmon-collector |
| `app.base_path` | `''` | e.g. `/bmon` when published in a subdirectory |
| `app.debug` | `false` | shows stack traces: never in production |
| `monit.credentials_key` | `''` | same value as `BMON_CREDENTIALS_KEY` of bmon-collector (a key must not be stored next to what it protects) |
| `agentconf.monit_binary` | `''` | monit used for `monit -t` (`''` = search PATH, `'none'` = no validation) — a program run by the server |

The keys of Admin → Configuration can also be set in `config.php`, as initial
values (see `config/config.example.php`); the CLI (`report:slack`) uses the same
values as the web interface.

## Command line

```
bin/bmon-web migrate                          create or update the tables
bin/bmon-web user:create <username> [--admin] [--name=NAME] [--email=EMAIL]
bin/bmon-web user:passwd <username>           new password, ends the user's sessions
bin/bmon-web user:enable <username>           re-enable a disabled account
bin/bmon-web user:reset-2fa <username>        reset two-factor (set up again at the next sign-in)
bin/bmon-web user:list
bin/bmon-web report:slack [--webhook=URL] [--only-if-failing] [--no-offline] [--dry-run]
bin/bmon-web version
```

The password is asked on the terminal (twice, not echoed) or read from the
first line of stdin, e.g. for provisioning scripts.

If every administrator is locked out: `bin/bmon-web user:passwd admin`,
`bin/bmon-web user:enable admin` and, for a lost phone, `bin/bmon-web user:reset-2fa admin`. Throttling clears by itself after
`login_window` seconds, or with `DELETE FROM login_attempts`.

## License

Bmon-web is free software, released under the **GNU Affero General Public
License, version 3** (AGPL-3.0). The full text is in [LICENSE](LICENSE), from
<https://www.gnu.org/licenses/agpl-3.0.txt>.

It includes `public/assets/vendor/qrcode.js` (QR Code Generator for JavaScript,
© 2009 Kazuhiko Arase, MIT license, see the header of the file).

In short: you may use, study, modify and redistribute it. If you distribute it,
or let other people use a modified version over a network, you must make the
corresponding source code available to them under the same license.
