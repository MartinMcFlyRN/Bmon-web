# Changelog

## 0.44.4 — 2026-12-11

No migrations.

- **Auto-refresh more reliable** (Dashboard, Status, host page): the time of the next reload is measured on the clock and checked every second, instead of one long timer that browsers slow down or freeze in background tabs and while the computer sleeps; a page coming back to the foreground is reloaded at once if it is overdue. A page shown again by Back/Forward from the browser's back/forward cache (old content) is reloaded. Next to the selector: the time the page was loaded, or *paused (typing / panel open)* when the reload is waiting; only panels inside the page pause it

## 0.44.3 — 2026-12-11

No migrations.

- Status → host: a **gear** at the top right (administrators) opens the configuration of the agent (`/agentconf/<id>`)

## 0.44.2 — 2026-12-11

No migrations.

- The **Reports** tab ("coming soon") is removed from the menu
- Status → host: the charts are opened from a **Charts** row in the *Host* box (instead of the button at the top)
- Agent → Manage: columns *Reported services* and *Bmon checks* renamed **Services** and **Checks**

## 0.44.1 — 2026-12-11

No migrations.

- Status: the chart icon has its own **Charts** column, between Status and Host
- Agent → Manage: new **Charts** column: chart icon (link to the charts) when the agent has the system check `bmon-system.conf` (enabled check from the "System" template; for unmanaged agents, the system check reported by Monit), crossed-out red chart when it is missing (link to Add check → System). *Without system check (N)* uses the same rule; the *no system check* badge next to the name is gone
- Agent → Manage: the *updated to X* badge of the Monit column is no longer shown (the version says it); the badges of updates in progress or failed stay

## 0.44.0 — 2026-12-11

**Run `bin/bmon-web migrate` after upgrading** (tables `host_samples`, `host_samples_15m`). The cron line of `bin/bmon-web sample` (0.40.0) is needed.

- **Agent charts**: Status → chart icon next to the host (or *Charts* on the host page): CPU usage, load average (1 minute, CPUs as a dashed line), memory and swap over 6 hours, 24 hours, 7 days, 30 days, from the system check reported by Monit. `bin/bmon-web sample` copies the current values of every agent with a fresh system check each minute (one INSERT … SELECT); kept per minute for 2 days and per 15 minutes for 90 days. Hosts without a system check have no icon and no charts
- **Agent list**: *Without system check (N)* lists only the agents whose Monit does not report a system check; they are also marked *no system check*

## 0.43.0 — 2026-12-11

**Run `bin/bmon-web migrate` after upgrading** (columns `agent_packages.monitrc_*`).

- **Monit Installer → Duplicate**: copy of a package with its own link (name "… (copy)"); binary, certificate, httpd credentials (encrypted again for the copy), CA file and monitrc are copied, downloads start from zero
- **Monit Installer → edit conf/monitrc** for one package (*Contents of the package* → conf/monitrc): saved only if it keeps `include <dir>/conf.d/*.conf` and `monit -t` accepts it together with the checks of the package. Shown as *edited*, with who and when, the generated version for comparison, a notice when the generated one has changed since the edit, and *Restore generated*. Saving text identical to the generated one keeps the generated monitrc

## 0.42.1 — 2026-12-10

No migrations.

- **AgentConf**: *Download* and the download links for the servers give a **tar.gz** (`bmon-agentconf-<host>-<date>.tar.gz`) instead of a zip, with the same files (`bmon-<name>.conf`, `bmon-scripts/`, `README.txt`). The install commands (in the download dialog and in the README) use `tar -xzf` into a temporary directory and `cp`: `unzip` is not needed anywhere any more

## 0.42.0 — 2026-12-10

No migrations. **Redeploy the *Bmon auto-update* check** to the agents (Agent list → Deploy configuration, selecting that check) to give them the new `bmon-update.sh`.

- **Monit Installer**: the package is a **tar.gz** (`bmon-<name>.tar.gz`) instead of a zip, so `unzip` is no longer needed on the new server. *Install on a new server*: `wget -q -O bmon-pkg.tar.gz '…' && tar -xzf bmon-pkg.tar.gz && rm -f bmon-pkg.tar.gz`. Permissions as before (bin/monit and scripts 0755, monitrc, monit.pem and checks 0600), owner root
- **Auto-update**: `bmon-update.sh` asks for the configuration as a tar.gz (capability `tar`) and extracts it with `gzip`/`tar`: it needs `curl`, `tar`, `gzip`, `openssl`, `od`, no more `unzip`. The tar.gz is signed with its own SHA-256 together with the release version. Scripts already on the agents keep receiving the zip until the check is redeployed
- AgentConf → *Download zip* / download links are still zips (tar.gz since 0.42.1)

## 0.41.1 — 2026-12-10

No migrations.

- Monit Installer: the *CA certificates file* of a package is written in `conf/monitrc` as a `set ssl { cacertificatefile: … }` block (before it was only in the Reporting to Bmon check of the zip); the preview of monitrc on the package page shows it too. The Reporting check of the package no longer repeats it

## 0.41.0 — 2026-12-10

**Run `bin/bmon-web migrate` after upgrading** (column `agent_packages.ca_file`).

- **Reporting to Bmon**: new optional field **CA certificates file**, written as `set ssl { cacertificatefile: … }`. Monit 6.1 always verifies the collector's certificate, and the Monit binary from mmonit.com does not find the CA certificates of CentOS/RHEL by itself ("unable to get local issuer certificate"): there set `/etc/pki/tls/certs/ca-bundle.crt`. Empty = Monit's default, as before
- **Monit Installer**: the same setting per package (*CA certificates file*), written in conf/monitrc of the zip (since 0.41.1)
- Monit Installer → *Install on a new server*: the zip is removed with `rm -f`, so `rm` never asks for confirmation (e.g. with the `rm -i` alias of CentOS/RHEL root)

## 0.40.0 — 2026-12-09

**Run `bin/bmon-web migrate` after upgrading** (tables `server_samples`, `server_samples_15m`), then **add the cron line** below.

- Dashboard → **Monitoring server**: line charts of the server running Bmon-web: CPU usage, load average (with the number of CPUs), memory used, disk of `/` used (with its size); periods 6 hours, 24 hours, 7 days, 30 days; crosshair and value on hover or touch; a line with the current values (also GB free). Gaps where no sample was taken
- New command `bin/bmon-web sample`, every minute from cron (`* * * * *  bmon-web  BMON_WEB_CONFIG=/etc/bmon-web/config.php php /opt/bmon-web/bin/bmon-web sample`): one small row per minute, kept 2 days; averages per 15 minutes kept 90 days. Each run takes a few tens of milliseconds
- Charts drawn as SVG by Bmon-web itself: no library, nothing loaded from outside

## 0.39.1 — 2026-12-07

No migrations.

- Status → host → Host: copy icon next to the address; a click puts the IP in the clipboard (a check mark confirms it)

## 0.39.0 — 2026-12-07

No migrations.

- **Phones** (screens up to 640 px wide):
  - every table becomes a list of cards, one per row, with the column name before each value (no more sideways scrolling); applies to Dashboard, Status, host pages, Agent lists and pages, Inventory, templates, audit log, Monit versions
  - Agent and Admin menus open under the bar at full width, by tap (no more accidental taps on the first item)
  - filter buttons (All / OK / Failing / …), toolbars and page buttons wrap instead of leaving the screen; service details and the Action menu fit the width; the user name in the bar shows only the initial
- Desktop and tablets unchanged

## 0.38.2 — 2026-12-07

No migrations.

- Dashboard → Failing services: 🔕 next to the services whose notifications are off (the tooltip says until when)

## 0.38.1 — 2026-12-07

No migrations.

- Dashboard → Services: line *N with notifications off* (services muted with No notify), linking to Status → Muted services

## 0.38.0 — 2026-12-07

**Run `bin/bmon-web migrate` after upgrading** (table `service_mutes`). Needs **Bmon-collector 0.9.0** with `BMON_MUTES_TABLE=<database of Bmon-web>.service_mutes` and `GRANT SELECT ON <database of Bmon-web>.service_mutes TO <collector user>`.

- **No notify** on services: in the Action menu of each service (Status → host), *No notify for 1 hour / 4 hours / 24 hours / 7 days / until enabled again* and *Notify again*. It needs no Monit httpd and works on offline hosts too. A muted service shows "No notify until …" under its status
- Status: link *N services with notifications off* to the new page **Muted services** (Status → muted), with *Notify again*
- The collector sends no "service failed" for a muted service, nor the "service OK" of a failure it did not send; a failure notified before the mute still gets its recovery. Events are recorded and shown as usual
- Audit log: `service.mute`, `service.notify`; deleting a host removes its mutes

## 0.37.0 — 2026-12-06

No migrations.

- Dashboard → Services: new line **unmonitored** (services of online hosts that Monit does not monitor; the ones also failing are counted as failing and noted); OK no longer counts them. Every line (OK, failing, unmonitored, on offline hosts) links to Status filtered by that state
- Status: new filter **Unmonitored** (online hosts with at least one service not monitored); the Services column shows how many of a host's services are unmonitored

## 0.36.0 — 2026-12-04

No migrations. **Deploy the agents** to give them the new auto-update script (the new bulk deploy does it in one go).

- Auto-update check: when Bmon-web cannot be reached (network error or timeout, HTTP 502/503/504) the script ends with status 0 and says it will try again, instead of failing: an outage of Bmon-web or of its network no longer makes every agent alert at once. The last contact of each agent stays on its page in Bmon-web. Other errors (signature, refused version, Monit update failures) still fail the check
- Agent list: **Deploy configuration (N)** on the selected agents, with a page listing them (unmanaged agents and agents missing required checks are skipped with the reason); up to 25 agents are started at once through Monit httpd, the others install at their next auto-update run

## 0.35.5 — 2026-12-03

No migrations. **Deploy the agents again** to give them the updated auto-update script.

- `monit -t` messages: when the error names a line after the end of a file (Monit read past it into the next included file), the message says so and shows the start of the next file of that directory or, for the last one, the lines of monitrc after its `include`

## 0.35.4 — 2026-12-03

No migrations. **Deploy the agents again** to give them the updated auto-update script.

- When `monit -t` rejects the configuration (a new Monit version during *Update Monit*, or a deployed configuration), the message sent to Bmon-web now shows the lines it complains about: for each `file:line` of the error (up to three), that line marked with `>`, the three before and the one after, numbered. Passwords of `allow user:password` and of URLs are masked. For a rejected deploy the lines are the ones of the new files, read before the previous ones are put back
- Note: Monit 6.1 requires programs with arguments to be quoted (`stop program = "/etc/init.d/foo stop"`), also in hand-written files

## 0.35.3 — 2026-12-03

No migrations. Existing checks are not changed: edit them (or create them again) to get the new lines.

- Templates ready for **Monit 6.1**, which verifies the TLS certificate of every outgoing connection and fails with "hostname mismatch" when the test address (127.0.0.1, an IP) is not the name in the certificate:
  - port tests over TLS now write `with ssl options {verify: disable|enable}` explicitly, so they behave the same on every Monit version
  - *Any service (PID file)* and *TCP port*: new field **TLS certificate** (do not verify / verify; default: do not verify on 127.0.0.1, verify for remote hosts)
  - new protocols for port tests: POP3S, SMTPS and TLS (TCP connect with TLS)
  - **Dovecot**: optional IMAPS (default 993), POP3 and POP3S ports, tested on 127.0.0.1 without verifying the certificate
  - **Postfix**: optional SMTPS port

## 0.35.2 — 2026-12-03

No migrations. **Deploy the agents again** to give them the fixed auto-update script.

- Fix: after a Monit update, the restart was judged with `monit summary`, which talks to Monit httpd from localhost: with the usual Bmon configuration (httpd allows Bmon-web, not localhost) it always failed, so every update was rolled back, and the quit/start of Monit could overlap. Now the daemon is watched as a process (pid file of `set pidfile` or the defaults, else the process running the binary): Monit is stopped and waited for (killed after 30 s), started with the new binary, and must still be running it 30 seconds later
- The restart writes a log next to the binary (`.bmon-monit-restart.log`); after a roll back the failure message sent to Bmon-web includes it

## 0.35.1 — 2026-12-03

No migrations. **Deploy the agents again** to give them the updated auto-update script.

- Monit update: the new binary is written at the `--monit` path of the auto-update check (Configuration → *Monit binary on the agents*, e.g. `/usr/local/monit/bin/monit`), also when that path is a symlink, and Monit restarts with it. Everything stays in that directory: the download being checked (`.bmon-monit.new`), the previous binary (`monit.previous`), the restart helper and the failure note (`.bmon-monit-*`); nothing in `/var/lib/bmon-update` or `/tmp`
- Update Monit page: column *Installed as* with the path of each agent

## 0.35.0 — 2026-12-03

**Run `bin/bmon-web migrate` after upgrading** (tables `monit_binaries`, `agent_monit_updates`, column `agent_update_state.caps`), then **deploy each agent once** to give it the new auto-update script.

- **Agent → Monit versions**: upload Monit binaries (the mmonit.com tarball or the executable), one per version and architecture; architecture read from the ELF header, version from the binary
- **Update Monit** on the agents selected in Agent → Manage (and *Update Monit…* on the agent page): the newest uploaded version above the current one is preselected for each agent's architecture; agents without a matching binary or with an old auto-update script are listed with the reason
- The auto-update script takes the task `monit`: downloads the binary (signed, SHA-256), checks `monit -V` and `monit -t` with it, keeps the old binary, replaces it and restarts Monit detached; if the new Monit does not answer within a minute it puts the old one back and reports it. New endpoints `GET /agent/v1/monit`, `POST /agent/v1/monit-result`
- **Monit binary** panel on the agent page (refreshed every 5 s) and status badge in the Monit column of the list: waiting, downloading, restarting, updated, failed (with the reason); a waiting update can be cancelled
- Agent list: every agent can be selected; *Delete offline agents* deletes only the offline ones among them
- Menu: *Installer* is now **Monit Installer**
- Audit log: `agentconf.monit_bin_upload`, `agentconf.monit_bin_delete`, `agentconf.monit_update`, `agentconf.monit_update_cancel`, and from the agents `agentconf.monit_download`, `agentconf.monit_installed`, `agentconf.monit_failed`, `agentconf.monit_rolled_back`

## 0.34.0 — 2026-12-02

**Run `bin/bmon-web migrate` after upgrading** (table `agent_unmanaged`).

- **Unmanaged agents**: *Unmanage* on the agent page (Agent → Manage → the agent) stops Bmon from preparing and deploying the checks of that agent; they are written by hand as files in the Monit directory of the host. In this mode the page hides Add check, Add group checks, Download zip, the checks prepared in Bmon, the required-checks warnings and the auto-update / Deploy panel; it keeps inventory, listening ports and the services Monit reports (marked "by hand"). The actions that change or publish checks are refused, the download link is revoked, and the auto-update script finds nothing to install (Bmon-web answers "up to date"), so the hand-written files are never replaced. *Manage from Bmon* goes back: the checks prepared before are kept and shown again, and the next deploy replaces the hand-written files
- Agent list: *Unmanaged* badge in the Bmon checks column
- Audit log: `agentconf.unmanage`, `agentconf.manage`

## 0.33.0 — 2026-11-17

No migrations.

- Agent list: **Export CSV** under the list downloads the agents listed (same search, advanced search, offline filter and order) with **Agent** name, **Kernel** and **Public IP**: the public IPv4 and then IPv6 addresses from the OS information check, or the report address when that is public; several are separated by spaces. UTF-8 with BOM, comma separated; one audit entry per export

## 0.32.0 — 2026-11-17

No migrations.

- Agent list: **Advanced search** flag next to the search box; it shows fields for **OS**, **Kernel**, **Inventory**, **Check** and **Monit version**. Each matches part of the text, and every filled field must match (together with the simple search):
  - OS: name, id, version or codename from the OS information check, or Monit's platform name
  - Kernel: the kernel release reported by Monit
  - Inventory: the name of an item of the host
  - Check: the name of a check prepared in Bmon or of a service reported by Monit
- Agent list: under the name, the distribution from the OS information check (when present) and the kernel

## 0.31.1 — 2026-11-16

No migrations.

- Agent page → Inventory: one **search-and-add** field instead of search box, list and *Add*: typing shows the matching items under the field; arrows choose, Enter or a click adds, Esc clears or closes

## 0.31.0 — 2026-11-16

No migrations.

- Agent page → Inventory: a search box next to the list of items to add; it keeps only the items whose name or description contains the words typed, selects the first one (Enter adds it, Esc clears) and shows how many match
- Agent → Inventory: search the items by name or description

## 0.30.0 — 2026-11-16

No migrations.

- **Inventory** moved into the Agent menu, after *Manage* (the top-level Inventory tab is gone; the pages keep their addresses)
- Inventory items are added to and removed from a host only in the new **Inventory** panel of its agent page (Agent → Manage → the agent); the status page of a host shows them read-only, with a link to the agent page for administrators

## 0.29.0 — 2026-11-16

No migrations.

- **Delete checks in bulk**: on the page of an agent (and of a Group Check) a checkbox on each check, one in the header to select them all, and *Delete selected checks (N)*, confirmed in a dialog with the number. On an agent the checks go away from the host with the next deploy; if a required check was among them, the message says that download and deploy are blocked until it is added again. One audit entry with the names

## 0.28.0 — 2026-11-16

No migrations.

- **Delete agents in bulk** from the Agent list: a checkbox on each offline agent (and one in the header to select all the offline agents listed, also after a search), then *Delete selected agents*. A confirmation page lists them with services, checks and since when they are offline, and asks to type how many they are; each is then deleted as with Status → host → *Delete host* (collector host with services and events, name and notes, inventory, checks, published versions, auto-update state, download links), one audit entry per agent. Agents still reporting cannot be selected; one that reports again meanwhile is left alone
- Deleting a host also removes its listening-ports scan

## 0.27.2 — 2026-11-16

No migrations.

- Listening ports: the result of the last scan stays closed on the agent page and opens with **Show results** (and closes with *Hide results*); the line with time and counts stays visible. After *Scan listening ports* the result opens by itself when it arrives

## 0.27.1 — 2026-11-16

No migrations.

- Listening ports: the panel groups the sockets **By port** (one row per port: protocols such as TCP+UDP, usual service, processes with PID, all addresses, widest reachability) or **By service** (one row per process: PIDs, its ports such as `80/tcp, 443/tcp`, usual services, addresses, reachability), or lists **All sockets** as before. The choice survives the automatic refresh and is remembered in the browser

## 0.27.0 — 2026-11-16

**Run `bin/bmon-web migrate` after upgrading** (table `agent_ports`), then **deploy each agent once** to give it the new auto-update script.

- **Listening ports on demand**: on the agent page, *Scan listening ports* asks the agent (through the auto-update script, started at once via Monit httpd) for the TCP/UDP ports in listening state; the panel shows port, protocol, address, reachability (all interfaces / this host only), process, PID and usual service name. Uses `ss -tulpn`, or `netstat -tulpn` when `ss` is missing. No periodic scan: only when asked; the last result is kept with its time
- New signed endpoint `POST /agent/v1/ports`; `GET /agent/v1/config` sends `X-Bmon-Tasks` when a scan is pending
- The zip always carries the **bundled** `bmon-update.sh` and OS information script, not the copy stored in the check: new versions of the scripts reach the agents with the next deploy
- Audit log: scans requested and received

## 0.26.0 — 2026-11-16

**Run `bin/bmon-web migrate` after upgrading** (table `trusted_devices`).

- **Remember this computer** after the two-factor code: that browser then asks only for the password for 30 days (Admin → Configuration → *Remember a computer after the two-factor code*, 0 = off). A random HttpOnly cookie, stored as SHA-256; never enough without the password
- Remembered computers are forgotten on expiry, password change, two-factor reset, role change or disabled account; *My account* lists them (browser, when and from where remembered and last used, expiry) with *Forget* / *Forget all*; Admin → Users → the user: *Forget remembered computers*
- Audit log: sign-ins with a remembered computer, computers remembered and forgotten

## 0.25.0 — 2026-11-16

**Run `bin/bmon-web migrate` after upgrading** (columns `totp_secret`, `totp_enabled_at`, `totp_last_step` of `users`). Sessions opened before the upgrade end: everybody signs in again and sets up the second factor.

- **Two-factor authentication (TOTP) for every user**: after the password, a 6-digit code of an authenticator app; at the first sign-in the app is set up with a QR code (drawn in the browser with the bundled qrcode-generator, MIT) or by entering the key, confirmed by a first code
- A code is accepted once, within ±30 s; wrong codes count for the sign-in throttling and 5 of them end the attempt; the step between password and code lasts at most 5 minutes and gives no access
- Seeds stored encrypted with `monit.credentials_key` (new `Secrets` class, also used by the Installer)
- Admin → Users: *Two-factor* column and, on the user page, *Reset two-factor* (ends the user's sessions; set up again at the next sign-in); CLI `user:reset-2fa <username>`; `user:list` shows the state
- Audit log: password accepted, two-factor set up, wrong codes, resets

## 0.24.0 — 2026-11-16

No migrations.

- **Variables** in checks, Group Checks and Custom Templates, filled in by Bmon-web for each agent when its zip is built (download, deploy) and when it is checked with `monit -t`: `{{agent.name}}` (Monit host name), `{{agent.display_name}}`, `{{agent.id}}`, `{{agent.monit_id}}`, `{{agent.report_ip}}`, `{{agent.ip1}}`… (public IPv4), `{{agent.ipv6_1}}`…, `{{agent.private_ip1}}`…, `{{agent.monit_address}}`, `{{agent.os_id}}`, `{{agent.os_version}}`, `{{agent.arch}}`, `{{bmon.url}}`, `{{bmon.web_address}}`. Unknown names are refused when saving; a variable without a value blocks download and deploy of that agent, with a notice. The check editor and the custom template form list the variables (with the agent's values)
- The **OS information** script also reports the global IP addresses of the interfaces (`ips="…"`). Existing OS information checks are copies with the old script: delete the check and use *Add the required checks* (or paste the new script) to get the addresses; packages of the Installer have the new script already

## 0.23.3 — 2026-11-14

- Agent → Custom Templates: an actions column with three icons — edit, clone (a copy named “… (copy)”, opened for editing) and delete (asks for confirmation)

## 0.23.2 — 2026-11-14

- Installer: the install commands make the install directory `chmod 700` right after creating it, so only root can enter it (it holds the private key, the httpd password and the collector credentials)

## 0.23.1 — 2026-11-13

- Search box (filters as you type, by name and description) in *Add check* and in Agent → Custom Templates
- Removed the old built-in “Custom” template at the end of *Add check*: Agent → Custom Templates replaces it (checks already made from it are kept)
- Breadcrumbs say “Agent” like the menu

## 0.23.0 — 2026-11-13

- Agent page, Auto-update: **Deploy configuration to host** replaces *Publish* and *Update now*. It publishes the enabled checks (when they changed) and runs the auto-update check of the agent at once through Monit httpd; if the agent is offline or its httpd cannot be reached, the version stays published and the agent takes it at its next periodic run. It also re-sends a version that is published but not installed (e.g. after a rollback), and is disabled when the agent already runs the current configuration. *Changes not published* is now *Changes not deployed*

## 0.22.2 — 2026-11-13

- Installer: the `@reboot` line is added with `crontab -` (keeps the other entries, sets the right owner and mode, works on every distribution, not added twice when the commands are run again) instead of appending to /var/spool/cron/crontabs/root

## 0.22.1 — 2026-11-13

- Installer: the Monit ID file is `<install directory>/monit.id` (was `/var/lib/monit/id`), so everything is in one directory; the install commands add `@reboot <dir>/bin/monit -c <dir>/conf/monitrc` to root's crontab to start Monit at boot

## 0.22.0 — 2026-11-13

**Run `bin/bmon-web migrate` after upgrading** (table `agent_packages`). For the uploads, raise nginx `client_max_body_size` (40m) and PHP `upload_max_filesize` (32M) / `post_max_size` (34M), as in `deploy/nginx.conf` and `deploy/php-fpm-pool.conf`.

- The AgentConf menu is now **Agent**
- **Agent → Installer**: packages to set up Monit on new servers — Monit binary (checked to be an ELF executable) and monit.pem (key and certificate, checked to match) uploaded and stored in the database, private key and httpd password encrypted; a permanent link `/pkg/<token>` gives a zip with `bin/monit`, `conf/monitrc`, `conf/monit.pem`, `conf.d/bmon-00-bmon.conf`, `conf.d/bmon-bmon-update.conf`, `conf.d/bmon-os-info.conf` and `script/` with their scripts, rendered for the install directory; install commands, download counter, *New link*, warning when Admin → Configuration does not match the package layout
- A request too big for PHP now gives a clear message instead of an expired-form error

## 0.21.1 — 2026-11-13

- *Add group checks* adds the whole group (all its checks, enabled or disabled as in the group) with one button, all or nothing: if any of its checks is already on the agent (same name or script), nothing is added and the clashes are listed. The button is always available, so a group can be added again after its checks were deleted from the agent

## 0.21.0 — 2026-11-13

**Run `bin/bmon-web migrate` after upgrading**: it turns the group assignments made with 0.20.0 into copies (so the agents keep their checks) and drops `check_group_hosts`.

- Group Checks are no longer linked to the agents: on the agent page, **Add group checks** (next to *Add check*) copies the chosen checks of a group into the agent at once, as independent checks (same names, scripts and service groups; checks whose name or script the agent already has are skipped). Changing or deleting a group no longer affects the agents
- Group pages: no agents section and no file prefix any more

## 0.20.0 — 2026-11-13

**Run `bin/bmon-web migrate` after upgrading** (tables `check_groups`, `check_group_hosts`, `custom_templates`; `agent_checks.host_id` becomes signed).

- AgentConf menu is a dropdown: **Manage** (the previous AgentConf page), **Group Checks**, **Custom Templates**
- **Custom Templates**: templates with fields (key, label, type, default, required, help), a configuration with `{{key}}` / `?key` lines and an optional script; preview with the default values checked by `monit -t`; they appear in *Add check* under “Custom templates”
- **Group Checks**: sets of checks assigned to several agents; checks added and edited like those of an agent (templates, custom templates, scripts, service groups); included in the zip and publications of their agents as `bmon-<prefix>.<check>.conf`, validated together with the agent's checks, and flagged as *Changes not published* on the agents when the group changes; assign them from the group or from the agent page; clashing script names refuse download and Publish
- The agent list counts the checks coming from groups; deleting a host removes its group assignments

## 0.19.1 — 2026-11-13

- AgentConf agent page: the Auto-update status (published version, version on the agent, last install and its output, refused requests) refreshes by itself every 5 seconds while the page is visible, so after Publish / Update now you see when the agent has finished without reloading

## 0.19.0 — 2026-11-13

No migrations.

- AgentConf required checks: **Reporting to Bmon**, **Bmon auto-update** and **OS information** must be present and enabled. They are added automatically to an agent without checks (Reporting to Bmon with the httpd user, password, port and HTTPS the agent reports); when one is missing or disabled the agent page says so, and the zip download, download links (new and existing) and Publish are refused until *Add the required checks* puts it back

## 0.18.0 — 2026-11-13

No migrations. **To delete hosts, grant:** `GRANT DELETE ON bmon_collector.hosts TO 'bmon_web'@'localhost';`

- *Delete host* on the page of an offline host (administrators, confirmed by typing the host name): removes the host from the collector database (services, events and service groups follow by cascade) and its Bmon-web data — name, notes, Monit address, inventory, AgentConf checks with their service groups, published versions, auto-update state, download links — in one transaction; refused if the host reports meanwhile. Logged in the audit log. Without the grant, the dialog and the error show the GRANT to run
- AgentConf list: offline agents are shown by default (marked *Offline*), so their zip can be downloaded and installed by hand; *Hide offline agents* hides them

## 0.17.0 — 2026-11-13

- Admin → Configuration → AgentConf: *Monit binary on the agents* (default `monit`, from the PATH). The install commands of the zip README and of the download links use it with the full monitrc path (`/usr/local/bin/monit -c /etc/monit/monitrc -t && … reload`, plus the restart commands for when `set httpd` changes), and the "Bmon auto-update" template passes it to `bmon-update.sh` (new `--monit` option) for `monit -t`, reload and restart. Existing auto-update checks are copies: add `--monit /path/to/monit` to both their commands, or create them again

## 0.16.2 — 2026-11-13

- Validation flags `every N cycles` (refused by newer Monit) in any check, with the file, the line and the cron-style replacement, even when the monit of the Bmon-web server is older or missing; publishing is refused until it is changed

## 0.16.1 — 2026-11-13

- Templates "Bmon auto-update", "OS information" and "Custom script": the interval is now in minutes and written as `every "0,5,10,… * * * *"` instead of `every N cycles`, which newer Monit versions reject as deprecated (the explicit list, rather than `*/N`, also works with Monit 5.33 and older). Checks already created are copies: change their `every` line by hand
- Validation: the stub of `check program` paths could swallow the quotes of the next line (e.g. `every "…"`), giving a false syntax error

## 0.16.0 — 2026-11-13

**Run `bin/bmon-web migrate` after upgrading** (new tables `agent_releases`, `agent_update_state`).

- AgentConf auto-update: **Publish** freezes the enabled checks of an agent as the version it installs; the new template **Bmon auto-update** (Monit settings) adds `bmon-update.sh`, which downloads the published version, installs it, checks it with `monit -t` (restoring the previous files on error) and reloads Monit, or restarts it when `set httpd` changed
- Requests are signed with HMAC-SHA256 keyed with the Monit httpd password read from the installed Bmon configuration (accepted if it matches the reported password or the one in the AgentConf checks), with a 5-minute timestamp window, replay guard and, by default, the address of the reports (*Auto-update only from the address of the reports* in Admin → Configuration); the zip is signed back and its SHA-256 checked
- **Update now**: runs the auto-update check at once through Monit httpd ("start")
- Agent page: published version, version on the agent, last install with its output, last refused request; agent list: Auto-update column (sortable)
- The include and script directories are now used only by Bmon: the manual install commands and the auto-update empty them; Admin → Configuration refuses system directories and the monitrc one for them
- Publishing is refused when `monit -t` fails or nothing changed, and warns when the auto-update check or the httpd password is missing

## 0.15.0 — 2026-11-13

No migrations.

- Admin → Configuration → AgentConf: *Collector user* and *Collector password* (secret), put into the collector URL of the "Reporting to Bmon" template (replacing any user:password already in the URL), so new checks come with the right `set mmonit`
- *Monit directory on the agents* (default `/etc/monit`): where monitrc and monit.pem are; the template's HTTPS certificate defaults to `<directory>/monit.pem` (was `/etc/monit/ssl/monit.pem`) and the zip README names `<directory>/monitrc`
- AgentConf agent list: search (name, address, OS, Monit version) and sortable columns

## 0.14.0 — 2026-11-13

No migrations.

- HTTPS to Monit httpd with your own CA: in Admin → Configuration → Monit actions, *CA certificate* (PEM, shown with subject, expiry and fingerprint) — with *Verify the certificate of Monit httpd* on, only certificates issued by that CA are accepted, not the public CAs of the server
- *Check the name in the certificate*: the certificate must contain the address Bmon-web connects to (on by default)
- *Require HTTPS to Monit httpd*: no actions or reachability checks toward hosts whose Monit httpd is still plain HTTP
- Clear reasons when the connection fails: certificate not from the CA or expired, address not in the certificate, port not speaking HTTPS, host not on HTTPS
- AgentConf "Reporting to Bmon": optional *HTTPS certificate (pemfile)* adds `with ssl { pemfile: … }` to `set httpd`; `monit -t` validation uses a stub for SSL files, which exist only on the agents
- README: how to create the CA and the host certificates

## 0.13.1 — 2026-11-12

- Host page layout: Host, Monit and Inventory + Notes side by side on wide screens (three columns), Host and Monit with Inventory and Notes below on medium screens, one column on phones; tighter card padding, smaller empty Notes field, so the services table starts much higher
- Wider page container (1440 px)
- Phones: event and compact tables keep a readable message column and scroll horizontally instead of growing very tall

## 0.13.0 — 2026-11-12

No migrations.

- AgentConf: new template **OS information** (System), a `check program` with an attached script `bmon-osinfo.sh` (shipped in `resources/agentconf/`) that reports the distribution and version from `/etc/os-release` as a `BMON_OS …` line; it never alerts
- Templates can now ship a script, attached automatically when the check is created
- The OS reported by that check is shown on the host page ("OS", with codename) and in the Status list instead of the kernel; the service summary shows "OS" and "Arch"
- OS icon next to it: the distribution's logo from `public/assets/os/<id>.svg|png|webp` when the administrator provides it (no logos shipped: they are trademarks), otherwise a neutral badge with the initials

## 0.12.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new tables `service_group_defs`, `agent_check_groups`).

- New **Admin → Service groups**: create, edit (rename, description) and delete Monit service groups; for each group the AgentConf checks using it and the services Monit reports in it; groups reported by the agents but not defined yet can be added with one click
- AgentConf: service groups chosen with checkboxes when adding a check and on its edit page, shown in the agent's check list
- The `group <name>` lines are added to the files of the zip (and to the `monit -t` check) after the check statement, not stored in the text: renaming or deleting a group updates every check using it
- Audit log entries for groups and group changes of checks

## 0.11.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new table `settings`). Nothing to change in `config.php`: its values become the initial values of the new page.

- The Admin menu is now a drop-down: **Users**, **Configuration**, **Audit log** (the Admin sub-navigation bar is gone)
- New **Admin → Configuration** page with the settings of `config.php` except the database connection and the deployment/secret ones (`collector_db`, `app.base_path`, `app.debug`, `monit.credentials_key`, `agentconf.monit_binary`): general, sign-in and sessions, Monit actions, Slack report, AgentConf. Each field is validated and shows its source (set here / config.php / default) with a reset; the Slack webhook is write-only. Changes in the audit log
- Precedence: saved setting > `config.php` > default; the CLI applies the same settings
- `config/config.example.php` reduced to what belongs in the file

## 0.10.1 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new columns in `host_meta`).

- Host page, Monit box: "Edit address" under Service monit sets the address (IP or host name) and optionally the port used to reach Monit httpd, e.g. the public IP instead of the private one Monit reports; used for actions and the reachability check. The reported address stays visible ("httpd (reported)", "Reports from"); empty = automatic
- Audit log entry for each change; administrators only

## 0.10.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new table `host_meta`).

- Host page: the host name can be edited (administrators). The name set in Bmon replaces the one sent by Monit everywhere in Bmon-web — Status list, search (both names), sorting, dashboard, Inventory, AgentConf, Slack report — and is never overwritten by the reports; the page also shows the name in Monit. Empty restores Monit's name
- Host page: **Notes** box under Inventory, free text (max 10000 characters), editable by administrators and visible to every user, with who/when
- Renames and notes changes in the audit log
- AgentConf keeps matching `$HOST` with the name Monit uses

## 0.9.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new table `download_links`). Set `app.url` to the address the agents use to reach Bmon-web.

- AgentConf: the Download button opens a dialog with "Download zip now" and a **download link for the servers**: `/dl/<token>`, usable without signing in (e.g. curl on the agent), shown with ready-to-paste download + install commands
- Tokens: 256 random bits, only the SHA-256 stored (the link is shown once), valid `agentconf.link_ttl_hours` (default 24), a new link revokes the previous one, "Revoke link" button; the dialog shows when the active link was created, when it expires and when it was last used
- `/dl/<token>` runs without session or cookies, answers plain text for expired/revoked/unknown links (410/404), is not cached nor indexed; every download is in the audit log with the IP address
- Router: `{token}` placeholder; routes with access `public`

## 0.8.2 — 2026-11-12

No migrations.

- AgentConf: the directory of the attached scripts on the agents is configurable, `agentconf.script_dir` (default `<monit_dir>/bmon-scripts`); invalid values (relative path, `..`, the Monit include directory itself) are reported on the AgentConf pages and the default is used
- The zip lists the scripts it installs (`bmon-scripts/.bmon-files`) and its README removes only those files before installing the new ones, so the script directory can be shared with other files; scripts and checks are installed by separate `unzip` commands
- Warning (agent page and on save) when an enabled check uses a file of the script directory that no enabled check attaches: Monit on the agent would refuse it

Changing `script_dir`: existing checks keep the path they were written with (they are copies), so update the path in their configuration. Scripts installed by 0.8.1 in `<monit_dir>/bmon-scripts/` can be removed from the agents once.

## 0.8.1 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new columns `agent_checks.script_name`, `agent_checks.script`).

- AgentConf: each check can have an attached script (file name + text), installed by the zip in `<monit_dir>/bmon-scripts/` with mode 0755; shell scripts checked with `sh -n` / `bash -n`, CRLF converted, file names unique per agent
- Zip layout changed: files at the root (`bmon-<name>.conf`, `bmon-scripts/…`, `README.txt`), installed with `unzip -o … -x README.txt -d /etc/monit/conf.d/` (see the README in the zip)
- Validation: `check program` paths are replaced by a stub for `monit -t` (the programs exist on the agents, not on the Bmon-web server), and "Program does not exist" warnings are ignored — before, a "Custom script" check whose script was not on the Bmon-web server could not be saved
- The UI states that a check is a copy of its template ("Created from"): editing a check never affects other checks
- New config key `agentconf.monit_dir`

## 0.8.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new table `agent_checks`). Optional: install `monit` on the Bmon-web server (not running) to validate the checks.

- New **AgentConf** menu (administrators), between Reports and Admin
- Agent list (active agents, optionally offline ones) with reported services and prepared checks
- Agent page: checks prepared in Bmon, and the checks currently on the agent from the reports, with "Create check" for those not managed yet
- 27 check templates based on the Monit manual (system, filesystem, common services, remote checks, files, programs, network, Monit settings for Bmon, custom); each one verified with `monit -t` 5.33
- Checks editable after creation (file name, enabled, configuration), validated with `monit -t` together with the agent's other enabled checks; `include` not allowed
- Download of a zip with `conf.d/bmon-<name>.conf` files and a README with the install commands; no php-zip extension needed
- Config section `agentconf` (`monit_binary`, `collector_url`, `web_address`); audit log entries for every change and download

## 0.7.1 — 2026-11-12

- `report:slack`: new compact format, one numbered line per alert (`N) host: message`), like M/Monit's summary; offline hosts are lines of the same list ("No report from Monit … Last report was …"), everything sorted by host name
- New config keys `slack.title` (default `Active alerts summary:`) and `slack.no_alerts`

## 0.7.0 — 2026-11-12

No migrations.

- New CLI command `report:slack`: posts the failing services of this moment to a Slack channel through an Incoming Webhook (header with totals, offline hosts, one section per host with failing checks, duration and last error message); options `--webhook`, `--only-if-failing`, `--no-offline`, `--dry-run`
- New config keys `app.url` (links in the report) and `slack.webhook_url`, `slack.proxy`, `slack.timeout`
- Dashboard and Slack report share the same queries (`Overview`)

## 0.6.0 — 2026-11-12

**Upgrade:** the database user needs the `DROP` privilege (RENAME TABLE requires it), then run the migration:

```sql
GRANT DROP ON bmon_web.* TO 'bmon_web'@'localhost';
```
```sh
BMON_WEB_CONFIG=/etc/bmon-web/config.php php bin/bmon-web migrate
```

- Renamed: the Labels menu is now **Inventory**; its entries are "items". URLs `/labels…` → `/inventory…` (old URLs redirect)
- Renamed: tables `labels` → `inventory`, `host_labels` → `host_inventory` (column `label_id` → `item_id`); existing items and host assignments are kept
- Renamed: on the host page the Labels box is now the Inventory box
- Audit log actions `label.*` / `host.label_*` are now `inventory.*` / `host.inventory_*` (older entries keep their names)
- Migrations can now be PHP files; 003 checks the current schema at each step, so it resumes if interrupted
- `bin/bmon-web migrate` explains which GRANT is needed when a privilege is missing

## 0.5.1 — 2026-11-12

- Host page, Monit box: "Service monit" row with a green/red dot showing whether Monit httpd (port 2812) answers and accepts the credentials; checked in the background (`GET /status/{id}/monit-check`, 4 s timeout), reason in the tooltip

## 0.5.0 — 2026-11-12

Requires **bmon-collector 0.5.0** (it stores the Monit httpd credentials). No migrations.
If the collector has `BMON_CREDENTIALS_KEY`, set the same value in `monit.credentials_key`.

- Host page: Action column (administrators) with Start, Stop, Restart, Monitor / Unmonitor for every service, sent to the host's Monit httpd like M/Monit
- Clear messages when an action cannot be sent (httpd disabled, no credentials, wrong key, unreachable, 401, 403, Monit errors) and a note on the page when actions are not available
- Actions disabled for offline hosts; every action is written to the audit log
- New config section `monit` (`credentials_key`, `tls_verify`, `timeout`)

## 0.4.0 — 2026-11-12

**Run `bin/bmon-web migrate` after upgrading** (new tables `labels`, `host_labels`).

- Labels menu (replaces the Events placeholder): list with description and host count, create, edit, delete
- Label page: lists the hosts that carry the label
- Host page: Labels box under the Host box, to add labels chosen from the list and remove them
- Label changes and assignments are written to the audit log; only administrators can change labels
- Router: routes can have several numeric parameters

## 0.3.1 — 2026-11-11

- Host page: services table sortable by Status, Service, Type, Since and Checked (click the column header; click again to reverse)
- Auto-refresh: selectable interval (off, 5 s, 10 s, 30 s, 1 min) instead of the fixed 30 s; the 0.3.0 setting carries over as 30 s

## 0.3.0 — 2026-11-11

- Status page: all hosts with state, CPU, memory, load, services and last report; filters with counts, search, sortable columns, pagination (100 per page)
- Host page: host and Monit details, services with decoded state and a per-type summary, all raw values, service groups, last 30 events
- Auto-refresh toggle (30 s) on Dashboard, Status and host pages
- Dashboard: host names link to the host page

## 0.2.0 — 2026-11-11

- Dashboard: list of offline hosts (offline for, last report) under the Hosts box
- Dashboard: list of hosts with at least one failing service (failing / total)
- Dashboard: list of failing services under the Services box, with host name, service type, failing checks decoded from the Monit status bitmask, last error message and time since the status changed
- Service totals now cover online hosts only; services of offline hosts are shown apart
- Lists are capped at 100 rows ("and N more")

## 0.1.0 — 2026-11-11

First release: authentication and user management.

- Sign-in with Argon2id password hashes, login throttling per IP and per username+IP, constant-time response for unknown users
- Sessions with idle and absolute timeout; changing password, role or disabling an account ends that user's sessions
- Admin → Users: create, edit, disable, delete, reset password; roles Administrator and User; safeguards for self-edit and the last admin
- My account: details and password change
- Admin → Audit log
- Dashboard with host/service totals from the bmon-collector database
- CSRF protection, Content-Security-Policy and security headers
- `bin/bmon-web` CLI (migrate, user:create, user:passwd, user:enable, user:list)
- nginx and PHP-FPM pool examples
