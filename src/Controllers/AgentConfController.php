<?php

declare(strict_types=1);

namespace Bmon\Web\Controllers;

use Bmon\Web\AgentChecks;
use Bmon\Web\AgentRequired;
use Bmon\Web\AgentRequiredException;
use Bmon\Web\AgentTemplates;
use Bmon\Web\AgentUpdate;
use Bmon\Web\CheckGroups;
use Bmon\Web\Audit;
use Bmon\Web\Auth;
use Bmon\Web\Db;
use Bmon\Web\DownloadLinks;
use Bmon\Web\AgentUnmanaged;
use Bmon\Web\AgentVars;
use Bmon\Web\HostDelete;
use Bmon\Web\OsInfo;
use Bmon\Web\HttpException;
use Bmon\Web\Monit;
use Bmon\Web\MonitClient;
use Bmon\Web\ServiceGroups;
use Bmon\Web\View;

/**
 * AgentConf (administrators): Monit checks prepared for each agent, created from
 * templates, editable, validated with `monit -t` and downloaded as a zip.
 */
class AgentConfController
{
    /** Sortable columns of the agent list => default direction. */
    private const SORTS = ['agent' => 'asc', 'address' => 'asc', 'monit' => 'desc', 'services' => 'desc',
        'checks' => 'desc', 'update' => 'desc', 'seen' => 'desc'];

    /** Auto-update state of an agent in the list: [key, label, badge class, rank for sorting]. */
    public static function updateBadge(?array $u): array
    {
        return match (true) {
            $u === null => ['none', '—', '', 0],
            $u['last_status'] === 'rolled_back' && $u['installed_version'] !== $u['version'] => ['rolled_back', 'Rolled back', 'badge-fail', 4],
            $u['last_poll_at'] === null => ['never', 'Not asked yet', 'badge-warn', 3],
            $u['installed_version'] === $u['version'] => ['ok', 'Up to date', 'badge-ok', 1],
            default => ['pending', 'Pending', 'badge-warn', 2],
        };
    }

    /** Fields of the advanced search of the agent list: name => label, placeholder. */
    public const ADVANCED = [
        'os' => ['OS', 'e.g. debian 12, ubuntu'],
        'kernel' => ['Kernel', 'e.g. 6.12, deb13'],
        'inventory' => ['Inventory', 'item name'],
        'check' => ['Check', 'check or service name'],
        'monit' => ['Monit version', 'e.g. 5.33'],
    ];

    public function index(): string
    {
        $l = $this->agentList();
        $offline = (int) Db::value('SELECT COUNT(*) FROM ' . Db::collector('hosts') . ' WHERE offline_since IS NOT NULL');
        return View::render('agentconf/index', ['title' => 'Agent', 'nav' => 'agentconf', 'offlineCount' => $offline] + $l);
    }

    /** GET /agentconf/export: the agents of the list (same search, filters and order) as CSV. */
    public function export(): never
    {
        $l = $this->agentList();
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");   // BOM: spreadsheets open the file as UTF-8
        fputcsv($out, ['Agent', 'Kernel', 'Public IP'], ',', '"', '');
        foreach ($l['agents'] as $a) {
            $ips = AgentVars::publicIps(OsInfo::parse($a['os_info']), (string) $a['remote_addr']);
            fputcsv($out, array_map([self::class, 'csvCell'], [(string) $a['hostname'], (string) $a['os_release'], implode(' ', $ips)]), ',', '"', '');
        }
        rewind($out);
        $csv = stream_get_contents($out);
        Audit::log('agentconf.export', count($l['agents']) . ' agents exported as CSV');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="bmon-agents-' . fmt_dt(gmdate('Y-m-d H:i:s'), 'Ymd-Hi') . '.csv"');
        header('Cache-Control: no-store');
        echo $csv;
        exit;
    }

    /** A cell that a spreadsheet would read as a formula gets a leading apostrophe. */
    private static function csvCell(string $v): string
    {
        return preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
    }

    /** The agents of the list page, from the query string (search, advanced search, offline, sort). */
    private function agentList(): array
    {
        // offline agents are listed too (their zip can be installed by hand); ?active=1 hides them
        $all = ($_GET['active'] ?? '') !== '1';
        $q = trim(is_string($_GET['q'] ?? null) ? $_GET['q'] : '');
        $where = [];
        $params = [];
        if (!$all) {
            $where[] = 'h.offline_since IS NULL';
        }
        $like = static fn (string $v): string => '%' . addcslashes($v, '%_\\') . '%';
        $osInfo = OsInfo::sql('h');
        if ($q !== '') {
            $where[] = '(h.hostname LIKE ? OR hm.display_name LIKE ? OR h.remote_addr LIKE ? OR h.os_name LIKE ? OR h.monit_version LIKE ?)';
            array_push($params, $like($q), $like($q), $like($q), $like($q), $like($q));
        }
        // Advanced search (shown by the "Advanced search" flag): every filled field must match, partially.
        $adv = ($_GET['adv'] ?? '') === '1';
        $advFields = [];
        foreach (array_keys(self::ADVANCED) as $f) {
            $advFields[$f] = trim(is_string($_GET[$f] ?? null) ? mb_substr($_GET[$f], 0, 100) : '');
        }
        if ($adv) {
            foreach ($advFields as $f => $v) {
                if ($v === '') {
                    continue;
                }
                $l = $like($v);
                switch ($f) {
                    case 'os':          // filtered below: Monit platform name or the OS information check
                        break;
                    case 'kernel':      // Monit platform release (uname -r)
                        $where[] = 'h.os_release LIKE ?';
                        $params[] = $l;
                        break;
                    case 'inventory':
                        $where[] = 'EXISTS (SELECT 1 FROM host_inventory hi JOIN inventory i ON i.id = hi.item_id
                                              WHERE hi.host_id = h.id AND i.name LIKE ?)';
                        $params[] = $l;
                        break;
                    case 'check':       // checks prepared in Bmon or services reported by Monit
                        $where[] = '(EXISTS (SELECT 1 FROM agent_checks ac WHERE ac.host_id = h.id AND ac.name LIKE ?)
                                     OR EXISTS (SELECT 1 FROM ' . Db::collector('services') . ' sv WHERE sv.host_id = h.id AND sv.name LIKE ?))';
                        array_push($params, $l, $l);
                        break;
                    case 'monit':
                        $where[] = 'h.monit_version LIKE ?';
                        $params[] = $l;
                        break;
                }
            }
        }
        $agents = Db::all(
            'SELECT h.id, ' . Db::hostName() . ' AS hostname, h.remote_addr, h.monit_version, h.os_name, h.os_release,
                    h.services_total, h.last_seen, h.offline_since, ' . $osInfo . ' AS os_info
               FROM ' . Db::collector('hosts') . ' h ' . Db::hostMetaJoin()
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY hostname',
            $params
        );
        if ($adv && $advFields['os'] !== '') {
            // name, id, version and codename of the OS information check (not kernel or addresses), or Monit's platform name
            $agents = array_values(array_filter($agents, static function (array $a) use ($advFields): bool {
                $os = OsInfo::parse($a['os_info']);
                $text = $a['os_name'] . ' ' . ($os ? "{$os['pretty']} {$os['id']} {$os['version']} {$os['codename']}" : '');
                return mb_stripos($text, $advFields['os']) !== false;
            }));
        }
        // agents with the system check (template "System", bmon-system.conf): prepared and enabled in Bmon,
        // or, for the agents whose checks are not managed here, reported by Monit. ?nosystem=1 lists the others.
        $reported = \Bmon\Web\HostLoad::hostsWithSystem();
        $prepared = AgentChecks::hostsWithTemplate('system');
        $managedIds = AgentChecks::counts();
        $unmanagedIds = AgentUnmanaged::all();
        $withSystem = [];
        foreach ($agents as $a) {
            $id = (int) $a['id'];
            $byBmon = isset($managedIds[$id]) && !isset($unmanagedIds[$id]);
            if ($byBmon ? isset($prepared[$id]) : isset($reported[$id])) {
                $withSystem[$id] = true;
            }
        }
        $noSystemCount = count(array_filter($agents, static fn (array $a) => !isset($withSystem[(int) $a['id']])));
        $noSystem = ($_GET['nosystem'] ?? '') === '1';
        if ($noSystem) {
            $agents = array_values(array_filter($agents, static fn (array $a) => !isset($withSystem[(int) $a['id']])));
        }
        $counts = AgentChecks::counts();
        $updates = AgentUpdate::overview();

        $sort = array_key_exists($_GET['sort'] ?? '', self::SORTS) ? $_GET['sort'] : 'agent';
        $dir = in_array($_GET['dir'] ?? '', ['asc', 'desc'], true) ? $_GET['dir'] : self::SORTS[$sort];
        $key = static fn (array $a): mixed => match ($sort) {
            'agent' => mb_strtolower((string) $a['hostname']),
            'address' => ($ip = @inet_pton((string) $a['remote_addr'])) !== false ? bin2hex($ip) : (string) $a['remote_addr'],
            'monit' => (string) $a['monit_version'],
            'services' => (int) $a['services_total'],
            'checks' => (int) ($counts[(int) $a['id']]['enabled'] ?? -1),
            'update' => self::updateBadge($updates[(int) $a['id']] ?? null)[3],
            'seen' => (string) $a['last_seen'],
        };
        usort($agents, static function (array $a, array $b) use ($key, $sort, $dir): int {
            $c = $sort === 'monit' ? version_compare($key($a), $key($b)) : $key($a) <=> $key($b);
            $c = $dir === 'asc' ? $c : -$c;
            return $c ?: strnatcasecmp((string) $a['hostname'], (string) $b['hostname']);
        });

        return [
            'agents' => $agents, 'counts' => $counts, 'updates' => $updates, 'all' => $all, 'unmanaged' => AgentUnmanaged::all(), 'monitUpdates' => \Bmon\Web\MonitUpdates::overview(),
            'q' => $q, 'sort' => $sort, 'dir' => $dir, 'adv' => $adv, 'advFields' => $advFields,
            'withSystem' => $withSystem, 'reported' => $reported, 'noSystem' => $noSystem, 'noSystemCount' => $noSystemCount,
        ];
    }

    public function host(int $id, ?array $newLink = null): string
    {
        $host = $this->hostRow($id);
        $checks = AgentChecks::forHost($id);
        $unmanaged = AgentUnmanaged::get($id);
        if ($checks === [] && $unmanaged === null && Auth::isAdmin()) {
            // a new agent gets the required checks at once
            try {
                $added = AgentRequired::addMissing($host, (string) Auth::user()['username']);
                if ($added) {
                    Audit::log('agentconf.required_add', "{$host['hostname']} (id $id): " . implode(', ', $added) . ' (automatically)');
                    flash('success', 'Required checks added automatically: ' . implode(', ', $added) . '. Review them, then download or deploy.');
                }
            } catch (AgentRequiredException $e) {
                if ($e->added) {
                    Audit::log('agentconf.required_add', "{$host['hostname']} (id $id): " . implode(', ', $e->added) . ' (automatically)');
                    flash('success', 'Required checks added automatically: ' . implode(', ', $e->added) . '.');
                }
                flash('error', $e->getMessage());
            }
            $checks = AgentChecks::forHost($id);
        }
        $managed = [];
        foreach ($checks as &$c) {
            $c['services'] = AgentChecks::definedServices(\Bmon\Web\AgentVars::expand($c['config'], AgentChecks::varsFor($id))[0], $host['monit_hostname']);
            $c['url'] = "/agentconf/$id/checks/{$c['id']}";
            foreach ($c['services'] as $svc) {
                $managed[$svc] = $c;
            }
        }
        unset($c);
        if ($unmanaged !== null) {
            $managed = [];   // the prepared checks are hidden: every reported service is written by hand
        }

        $enabled = AgentChecks::enabledSet($id);
        $syntax = $enabled ? AgentChecks::syntaxCheck($enabled) : ['ok' => null, 'output' => ''];

        return View::render('agentconf/host', [
            'title' => 'AgentConf · ' . $host['hostname'], 'nav' => 'agentconf',
            'host' => $host, 'checks' => $checks, 'managed' => $managed,
            'missingScripts' => AgentChecks::missingScripts($checks),
            'groupsByCheck' => ServiceGroups::namesByCheck($id),
            'enabledCount' => count(array_filter($checks, static fn ($c) => (int) $c['enabled'])),
            'hasGroups' => CheckGroups::all() !== [],
            'reported' => $this->reported($id), 'syntax' => $syntax,
            'link' => DownloadLinks::active($id), 'newLink' => $newLink,
            'monitAvailable' => AgentChecks::monitBinary() !== null,
            'update' => $this->updateInfo($host),
            'requiredMissing' => AgentRequired::missing($id),
            'varsMissing' => \Bmon\Web\AgentVars::missingForHost($host),
            'ports' => \Bmon\Web\AgentPorts::get($id),
            'inventory' => \Bmon\Web\Inventory::forHost($id), 'allItems' => \Bmon\Web\Inventory::all(),
            'unmanaged' => $unmanaged,
            'monitJob' => \Bmon\Web\MonitUpdates::get($host),
            'monitArch' => \Bmon\Web\MonitBinaries::agentArch($host, OsInfo::parse((string) (Db::one('SELECT ' . OsInfo::sql('h') . ' AS o FROM ' . Db::collector('hosts') . ' h WHERE h.id = ?', [$id])['o'] ?? ''))),
        ]);
    }

    /** GET /agentconf/{id}/add-group: the groups, with their checks, to copy into the agent. */
    public function addGroupForm(int $id): string
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        $groups = CheckGroups::all();
        foreach ($groups as &$g) {
            $g['items'] = AgentChecks::forHost(CheckGroups::sid((int) $g['id']));
            $g['clashes'] = CheckGroups::clashes((int) $g['id'], $id);
        }
        unset($g);
        return View::render('agentconf/add_group', [
            'title' => 'Add group checks · ' . $host['hostname'], 'nav' => 'agentconf', 'host' => $host, 'groups' => $groups,
        ]);
    }

    /** POST /agentconf/{id}/add-group: copies all the checks of a group into the agent (all or nothing). */
    public function addGroup(int $id): never
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        $g = CheckGroups::find((int) ($_POST['group_id'] ?? 0)) ?? throw new HttpException(404, 'Group not found.');
        $r = CheckGroups::copyToHost((int) $g['id'], $id, (string) Auth::user()['username']);
        if ($r['clashes']) {
            flash('error', 'Nothing added from “' . $g['name'] . '”: ' . count($r['clashes']) . ' of its checks are already on this agent — '
                . implode('; ', array_map(static fn ($n, $why) => "$n ($why)", array_keys($r['clashes']), $r['clashes']))
                . '. Delete or rename them on the agent, then add the group again.');
            redirect("/agentconf/$id/add-group");
        }
        if (!$r['added']) {
            flash('error', 'The group “' . $g['name'] . '” has no checks.');
            redirect("/agentconf/$id/add-group");
        }
        Audit::log('agentconf.group_copy', "{$host['hostname']} (id $id): from group {$g['name']}: " . implode(', ', $r['added']));
        flash('success', 'Added from “' . $g['name'] . '”: ' . implode(', ', $r['added']) . '. They are independent copies: edit them here.');
        redirect("/agentconf/$id");
    }

    /** POST /agentconf/{id}/required: adds (or enables) the missing required checks. */
    public function addRequired(int $id): never
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        try {
            $added = AgentRequired::addMissing($host, (string) Auth::user()['username']);
        } catch (AgentRequiredException $e) {
            if ($e->added) {
                Audit::log('agentconf.required_add', "{$host['hostname']} (id $id): " . implode(', ', $e->added));
                flash('success', 'Required checks added: ' . implode(', ', $e->added) . '.');
            }
            flash('error', $e->getMessage());
            redirect("/agentconf/$id");
        }
        if ($added) {
            Audit::log('agentconf.required_add', "{$host['hostname']} (id $id): " . implode(', ', $added));
        }
        flash('success', $added ? 'Required checks added: ' . implode(', ', $added) . '.' : 'All required checks are already there.');
        redirect("/agentconf/$id");
    }

    /** Template gallery, or the form of the chosen template (?template=key). */
    public function newCheck(int $id, array $errors = [], ?array $values = null, ?array $syntax = null): string
    {
        $sc = $this->scope($id);
        $key = is_string($_REQUEST['template'] ?? null) ? $_REQUEST['template'] : '';
        $tpl = AgentTemplates::get($key);

        if ($tpl !== null && $values === null) {
            $values = [];
            foreach ($tpl['fields'] as $f) {
                $values[$f['key']] = $f['default'];
            }
            // created from a service reported by Monit: keep its name
            $from = is_string($_GET['name'] ?? null) ? $_GET['name'] : '';
            if ($from !== '' && isset($values['name']) && preg_match(AgentChecks::NAME_PATTERN, $from)) {
                $values['name'] = $from;
            }
        }
        return View::render('agentconf/new', [
            'title' => 'New check · ' . $sc['name'], 'nav' => 'agentconf',
            'scope' => $sc, 'templateKey' => $tpl !== null ? $key : '', 'tpl' => $tpl,
            'values' => $values ?? [], 'errors' => $errors, 'syntax' => $syntax,
            'fromReported' => is_string($_GET['name'] ?? null) ? $_GET['name'] : '',
            'existing' => array_column(AgentChecks::forHost($sc['sid']), 'name'),
            'allGroups' => ServiceGroups::all(),
            'selectedGroups' => array_map('intval', (array) ($_POST['groups'] ?? [])),
        ]);
    }

    public function create(int $id): string
    {
        $sc = $this->scope($id);
        $sid = $sc['sid'];
        $key = is_string($_POST['template'] ?? null) ? $_POST['template'] : '';
        $tpl = AgentTemplates::get($key) ?? throw new HttpException(400, 'Unknown template.');

        [$values, $errors] = AgentTemplates::values($tpl, $_POST);
        $name = $values['name'] ?? ($tpl['filename'] ?? $key);
        $config = AgentTemplates::render($tpl, AgentTemplates::derive($key, $values));
        $tplScript = AgentTemplates::script($tpl);
        if (!$errors) {
            $errors = AgentChecks::validate($sid, $name, $config)
                + ($tplScript ? AgentChecks::validateScript($sid, $tplScript['name'], $tplScript['content'], null) : []);
            if (isset($errors['name']) && str_contains($errors['name'], 'already')) {
                $errors['name'] = ucfirst($sc['what']) . ' already has a check with this name.';
            }
            if (isset($errors['script_name'])) {
                $errors['name'] = ucfirst($sc['what']) . ' already has the script ' . $tplScript['name'] . ' (another "' . $tpl['label'] . '" check?).';
                unset($errors['script_name']);
            }
        }
        $syntax = null;
        $groupIds = array_map('intval', array_filter((array) ($_POST['groups'] ?? []), 'is_scalar'));
        if (!$errors) {
            $syntax = AgentChecks::checkWith($sid, null, $name, $config, true, ServiceGroups::namesFor($groupIds));
            if ($syntax['ok'] === false && !isset($_POST['force'])) {
                $errors['_syntax'] = 'monit -t rejected the configuration.';
            }
        }
        if ($errors) {
            http_response_code(422);
            $_REQUEST['template'] = $key;
            return $this->newCheck($id, $errors, $values, $syntax);
        }

        $checkId = AgentChecks::create($sid, $name, $key, $config, true, (string) Auth::user()['username']);
        ServiceGroups::setForCheck($checkId, $groupIds);
        if ($tplScript) {
            AgentChecks::setScript($checkId, $tplScript['name'], $tplScript['content']);
        }
        $gNames = ServiceGroups::namesFor($groupIds);
        Audit::log('agentconf.create', $this->auditWho($sc) . ": $name (template $key)" . ($gNames ? ', groups ' . implode(', ', $gNames) : ''));
        flash('success', "Check “{$name}” added. You can now edit its configuration." . $this->syntaxNote($syntax));
        redirect($sc['base'] . "/checks/$checkId");
    }

    public function edit(int $id, int $checkId, array $errors = [], ?array $form = null, ?array $syntax = null, ?array $scriptSyntax = null): string
    {
        $sc = $this->scope($id);
        $check = $this->check($sc, $checkId);
        return View::render('agentconf/edit', [
            'title' => $check['name'] . ' · ' . $sc['name'], 'nav' => 'agentconf',
            'scope' => $sc, 'check' => $check, 'form' => $form ?? $check, 'errors' => $errors,
            'syntax' => $syntax, 'scriptSyntax' => $scriptSyntax, 'tplInfo' => AgentTemplates::get($check['template']),
            'scriptDir' => AgentChecks::scriptDir(), 'monitDir' => AgentChecks::monitDir(),
            'allGroups' => ServiceGroups::all(),
            'selectedGroups' => $form !== null && isset($form['groups']) ? $form['groups'] : ServiceGroups::idsForCheck($checkId),
            'services' => AgentChecks::definedServices($form['config'] ?? $check['config'], $sc['monit_hostname']),
            'monitAvailable' => AgentChecks::monitBinary() !== null,
        ]);
    }

    public function update(int $id, int $checkId): string
    {
        $sc = $this->scope($id);
        $sid = $sc['sid'];
        $check = $this->check($sc, $checkId);
        $str = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        $form = [
            'name' => trim($str('name')),
            'config' => $str('config'),
            'enabled' => isset($_POST['enabled']) ? 1 : 0,
            'script_name' => trim($str('script_name')),
            'script' => $str('script'),
            'groups' => array_map('intval', array_filter((array) ($_POST['groups'] ?? []), 'is_scalar')),
        ];
        if (trim($form['script']) === '' && isset($_POST['remove_script'])) {
            $form['script_name'] = '';
        }
        $errors = AgentChecks::validate($sid, $form['name'], $form['config'], $checkId)
            + AgentChecks::validateScript($sid, $form['script_name'], $form['script'], $checkId);
        $syntax = null;
        $scriptSyntax = null;
        if (!$errors) {
            $syntax = AgentChecks::checkWith($sid, $checkId, $form['name'], $form['config'], (bool) $form['enabled'],
                ServiceGroups::namesFor($form['groups']));
            if ($syntax['ok'] === false && !isset($_POST['force'])) {
                $errors['_syntax'] = 'monit -t rejected the configuration.';
            }
            if ($form['script_name'] !== '') {
                $scriptSyntax = AgentChecks::scriptSyntax($form['script']);
                if ($scriptSyntax['ok'] === false && !isset($_POST['force'])) {
                    $errors['_script'] = 'The shell rejected the script.';
                }
            }
        }
        if ($errors) {
            http_response_code(422);
            return $this->edit($id, $checkId, $errors, $form + $check, $syntax, $scriptSyntax);
        }

        $oldGroups = ServiceGroups::namesFor(ServiceGroups::idsForCheck($checkId));
        AgentChecks::update($checkId, $form['name'], $form['config'], (bool) $form['enabled'], (string) Auth::user()['username'],
            $form['script_name'], $form['script']);
        ServiceGroups::setForCheck($checkId, $form['groups']);
        $newGroups = ServiceGroups::namesFor($form['groups']);
        $what = $form['name'] !== $check['name'] ? "{$check['name']} → {$form['name']}" : $form['name'];
        $scriptNote = match (true) {
            $form['script_name'] === '' && $check['script_name'] !== '' => ', script removed',
            $form['script_name'] !== '' && ($form['script_name'] !== $check['script_name']
                || AgentChecks::normalizeScript($form['script']) !== (string) $check['script']) => ", script {$form['script_name']}",
            default => '',
        };
        $groupNote = $oldGroups !== $newGroups ? ', groups: ' . ($newGroups ? implode(', ', $newGroups) : 'none') : '';
        Audit::log('agentconf.update', $this->auditWho($sc) . ": $what" . ($form['enabled'] ? '' : ' (disabled)') . $scriptNote . $groupNote);
        $warn = $form['script_name'] !== '' && !str_starts_with(ltrim($form['script']), '#!')
            ? ' Note: the script has no "#!" line; add "#!/bin/sh" so that Monit can run it.' : '';
        $missing = AgentChecks::missingScripts(AgentChecks::forHost($sid))[$form['name']] ?? [];
        if ($missing && $sc['kind'] === 'host') {
            $warn .= ' Warning: the configuration uses ' . implode(', ', $missing)
                . ', but no check of this agent attaches it: Monit on the agent will refuse the configuration.';
        }
        flash('success', "Check “{$form['name']}” saved." . $this->syntaxNote($syntax) . $warn);
        redirect($sc['base']);
    }

    public function delete(int $id, int $checkId): never
    {
        $sc = $this->scope($id);
        $check = $this->check($sc, $checkId);
        AgentChecks::delete($checkId);
        Audit::log('agentconf.delete', $this->auditWho($sc) . ": {$check['name']}");
        flash('success', "Check “{$check['name']}” deleted. It goes away from the " . ($sc['kind'] === 'host' ? 'host' : 'agents of the group')
            . ' with the next zip or publication.');
        redirect($sc['base']);
    }

    /** POST /agentconf/{id}/checks/delete (and groups/{id}/checks/delete): the selected checks (ids[]). */
    public function deleteChecks(int $id): never
    {
        $sc = $this->scope($id);
        $names = [];
        foreach (self::selectedIds($_POST) as $checkId) {
            $check = AgentChecks::find($sc['sid'], $checkId);
            if ($check === null) {
                continue;   // not of this agent/group, or already gone
            }
            AgentChecks::delete($checkId);
            $names[] = $check['name'];
        }
        if (!$names) {
            flash('error', 'Select the checks to delete first.');
            redirect($sc['base']);
        }
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        Audit::log('agentconf.delete', $this->auditWho($sc) . ': ' . count($names) . ' checks: ' . implode(', ', $names));
        $msg = count($names) . ' check' . (count($names) === 1 ? '' : 's') . ' deleted: ' . implode(', ', $names) . '. '
            . ($sc['kind'] === 'host' ? 'They go away from the host with the next zip or deploy.' : 'Agents that already received a copy keep it.');
        if ($sc['kind'] === 'host' && ($missing = AgentRequired::missing($id))) {
            $msg .= ' Required checks are now missing (' . AgentRequired::labels($missing) . '): download and deploy are blocked until they are added again.';
        }
        flash('success', $msg);
        redirect($sc['base']);
    }

    public function download(int $id): never
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        if (($why = AgentRequired::refusal($id)) !== null) {
            flash('error', $why);
            redirect("/agentconf/$id");
        }
        $bytes = AgentChecks::archive($host);
        Audit::log('agentconf.download', "{$host['hostname']} (id $id)");
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . AgentChecks::archiveName($host) . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    // --- download links (no sign-in, for the agents) ----------------------------

    /**
     * POST /agentconf/{id}/link: new link (revokes the previous ones). Answers JSON
     * to app.js; without JavaScript, the agent page with the link in the dialog.
     */
    public function createLink(int $id): string
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        if (($why = AgentRequired::refusal($id)) !== null) {
            if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
                http_response_code(409);
                header('Content-Type: application/json; charset=utf-8');
                return json_encode(['error' => $why], JSON_UNESCAPED_UNICODE);
            }
            flash('error', $why);
            redirect("/agentconf/$id");
        }
        $link = DownloadLinks::create($id, (string) Auth::user()['username']);
        Audit::log('agentconf.link_create', "{$host['hostname']} (id $id), expires " . fmt_dt($link['expires_at'], 'Y-m-d H:i'));
        $payload = [
            'url' => $link['url'],
            'expires' => fmt_dt($link['expires_at'], 'Y-m-d H:i'),
            'commands' => DownloadLinks::installCommands($link['url']),
        ];
        if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            header('Content-Type: application/json; charset=utf-8');
            return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return $this->host($id, $payload);
    }

    public function revokeLink(int $id): never
    {
        $host = $this->hostRow($id);
        $n = DownloadLinks::revokeHost($id);
        if ($n > 0) {
            Audit::log('agentconf.link_revoke', "{$host['hostname']} (id $id)");
        }
        flash('success', $n > 0 ? 'Download link revoked: it no longer works.' : 'There was no active download link.');
        redirect("/agentconf/$id");
    }

    // --- auto-update ----------------------------------------------------------------

    /** GET /agentconf/{id}/update-status: the status part of the Auto-update panel (HTML fragment). */
    public function updateStatus(int $id): string
    {
        $host = $this->hostRow($id);
        header('Cache-Control: no-store');
        return View::render('agentconf/_update_status', [
            'update' => $this->updateInfo($host),
            'enabledCount' => count(AgentChecks::enabledSet($id)),
        ], null);
    }

    /** Selected agent ids of a bulk form (ids[]), at most 500. @return list<int> */
    private static function selectedIds(array $src): array
    {
        $ids = is_array($src['ids'] ?? null) ? $src['ids'] : [];
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($v) => is_string($v) && ctype_digit($v) ? (int) $v : 0, $ids), static fn (int $v) => $v > 0)));
        return array_slice($ids, 0, 500);
    }

    /** The selected agents with what the Monit update page needs (architecture, script, binaries). */
    private function monitCandidates(array $ids): array
    {
        $byArch = \Bmon\Web\MonitBinaries::byArch();
        $rows = [];
        foreach ($ids as $id) {
            $host = Db::host($id);
            if ($host === null) {
                continue;
            }
            $os = OsInfo::parse((string) (Db::one('SELECT ' . OsInfo::sql('h') . ' AS o FROM ' . Db::collector('hosts') . ' h WHERE h.id = ?', [$id])['o'] ?? ''));
            $arch = \Bmon\Web\MonitBinaries::agentArch($host, $os);
            $state = AgentUpdate::state($id);
            $bins = $byArch[$arch] ?? [];
            $newer = array_values(array_filter($bins, static fn ($b) => \Bmon\Web\MonitBinaries::compare($b['version'], (string) $host['monit_version']) > 0));
            $problem = match (true) {
                $arch === '' => 'Architecture unknown (Monit does not report it and there is no OS information check).',
                !$bins => "No Monit version for $arch: add one in Agent → Monit versions.",
                $state === null || $state['last_poll_at'] === null => 'The Bmon auto-update check has never contacted Bmon: it carries the update.',
                !\Bmon\Web\MonitUpdates::scriptCapable($state) => 'Its auto-update script is older than Bmon-web 0.35.0: deploy the agent once to give it the new one.',
                default => null,
            };
            $rows[] = [
                'host' => $host, 'arch' => $arch, 'bins' => $bins, 'default' => $newer[0]['id'] ?? null, 'problem' => $problem,
                'state' => $state, 'job' => \Bmon\Web\MonitUpdates::get($host), 'unmanaged' => AgentUnmanaged::is($id),
                'target' => \Bmon\Web\MonitUpdates::targetPath($id),
            ];
        }
        usort($rows, static fn ($a, $b) => strcasecmp($a['host']['hostname'], $b['host']['hostname']));
        return $rows;
    }

    /** GET /agentconf/deploy?ids[]=…: the selected agents, to deploy their configuration together. */
    public function deployManyForm(): string
    {
        $ids = self::selectedIds($_GET);
        if (!$ids) {
            flash('error', 'Select the agents to deploy first.');
            redirect('/agentconf');
        }
        $rows = [];
        foreach ($ids as $id) {
            $host = Db::host($id);
            if ($host === null) {
                continue;
            }
            $problem = match (true) {
                AgentUnmanaged::is($id) => 'Unmanaged: its checks are written by hand.',
                (bool) AgentRequired::missing($id) => 'Required checks missing: ' . AgentRequired::labels(AgentRequired::missing($id)) . '.',
                !AgentChecks::enabledSet($id) => 'No enabled checks.',
                default => null,
            };
            $rows[] = ['host' => $host, 'problem' => $problem, 'state' => AgentUpdate::state($id)];
        }
        usort($rows, static fn ($a, $b) => strcasecmp($a['host']['hostname'], $b['host']['hostname']));
        return View::render('agentconf/deploy_many', ['title' => 'Deploy configuration', 'nav' => 'agentconf', 'rows' => $rows]);
    }

    /** POST /agentconf/deploy: publishes the configuration of the selected agents and starts their auto-update check. */
    public function deployMany(): never
    {
        @set_time_limit(300);
        $by = (string) Auth::user()['username'];
        $sent = $later = $same = $failed = [];
        $kicks = 0;
        foreach (self::selectedIds($_POST) as $id) {
            $host = Db::host($id);
            if ($host === null || AgentUnmanaged::is($id) || AgentRequired::missing($id) || !AgentChecks::enabledSet($id)) {
                continue;
            }
            $r = AgentUpdate::publish($host, $by);
            if (!$r['ok'] && empty($r['unchanged'])) {
                $failed[] = "{$host['hostname']}: {$r['error']}";
                continue;
            }
            $release = $r['release'] ?? AgentUpdate::latest($id);
            $short = substr((string) ($release['version'] ?? ''), 0, 12);
            if ($r['ok']) {
                Audit::log('agentconf.publish', "{$host['hostname']} (id $id) version $short ({$release['checks']} checks, bulk)");
            }
            $state = AgentUpdate::state($id);
            if ($release !== null && $state !== null && $state['installed_version'] === $release['version']) {
                $same[] = $host['hostname'];
                continue;
            }
            // contact at most 25 agents now (each can take seconds); the others install at their next run
            if ($kicks < 25 && $this->kickUpdate($host)) {
                $kicks++;
                $sent[] = $host['hostname'];
                Audit::log('agentconf.deploy', "{$host['hostname']} (id $id) version $short, started (bulk)");
            } else {
                $later[] = $host['hostname'];
            }
        }
        if ($sent) {
            flash('success', count($sent) . ' agent' . (count($sent) === 1 ? '' : 's') . ' deployed now: ' . implode(', ', $sent) . '.');
        }
        if ($later) {
            flash('info', count($later) . ' agent' . (count($later) === 1 ? '' : 's') . ' get the new version at their next auto-update run: ' . implode(', ', $later) . '.');
        }
        if ($same) {
            flash('info', count($same) . ' agent' . (count($same) === 1 ? ' already runs' : 's already run') . ' the current version: ' . implode(', ', $same) . '.');
        }
        if ($failed) {
            flash('error', 'Not deployed: ' . implode(' · ', $failed));
        }
        if (!$sent && !$later && !$same && !$failed) {
            flash('info', 'None of the selected agents can be deployed.');
        }
        redirect('/agentconf');
    }

    /** GET /agentconf/monit-update?ids[]=…: choose the Monit version for each selected agent. */
    public function monitUpdateForm(): string
    {
        $ids = self::selectedIds($_GET);
        if (!$ids) {
            flash('error', 'Select the agents to update first.');
            redirect('/agentconf');
        }
        return View::render('agentconf/monit_update', [
            'title' => 'Update Monit', 'nav' => 'agentconf', 'rows' => $this->monitCandidates($ids),
        ]);
    }

    /** POST /agentconf/monit-update: bin[hostId] = binary id ('' = leave it). Asks the agents to update. */
    public function monitUpdate(): never
    {
        $choice = is_array($_POST['bin'] ?? null) ? $_POST['bin'] : [];
        $ids = array_values(array_filter(array_map('intval', array_keys($choice)), static fn ($v) => $v > 0));
        $user = (string) Auth::user()['username'];
        $asked = $now = $skipped = [];
        foreach ($this->monitCandidates(array_slice($ids, 0, 500)) as $r) {
            $id = (int) $r['host']['id'];
            $binId = (int) ($choice[$id] ?? 0);
            $bin = null;
            foreach ($r['bins'] as $b) {
                if ((int) $b['id'] === $binId) {
                    $bin = $b;
                }
            }
            if ($binId === 0) {
                continue;
            }
            if ($bin === null || $r['problem'] !== null) {
                $skipped[] = $r['host']['hostname'];
                continue;
            }
            \Bmon\Web\MonitUpdates::request($r['host'], $bin, $user);
            $asked[] = "{$r['host']['hostname']} → {$bin['version']}";
            Audit::log('agentconf.monit_update', "{$r['host']['hostname']} (id $id): Monit {$r['host']['monit_version']} → {$bin['version']} {$bin['arch']}");
            if ($this->kickUpdate($r['host'])) {
                $now[] = $r['host']['hostname'];
            }
        }
        if ($asked) {
            flash('success', 'Monit update asked for ' . count($asked) . ' agent' . (count($asked) === 1 ? '' : 's') . ': ' . implode(', ', $asked) . '. '
                . (count($now) === count($asked) ? 'They start at once.' : count($now) . ' start at once, the others at their next auto-update run.')
                . ' Each agent checks the binary, keeps the old one and goes back to it if the new Monit does not start.');
        }
        if ($skipped) {
            flash('error', 'Not updated (see the reason on the update page): ' . implode(', ', $skipped) . '.');
        }
        if (!$asked && !$skipped) {
            flash('info', 'No version chosen: nothing to do.');
        }
        redirect('/agentconf');
    }

    /** POST /agentconf/{id}/monit-update/cancel: cancels a Monit update not yet taken by the agent. */
    public function monitUpdateCancel(int $id): never
    {
        $host = $this->hostRow($id);
        if (\Bmon\Web\MonitUpdates::cancel($id)) {
            Audit::log('agentconf.monit_update_cancel', "{$host['hostname']} (id $id)");
            flash('success', 'Monit update cancelled.');
        } else {
            flash('error', 'The agent already took the update: it cannot be cancelled any more.');
        }
        redirect("/agentconf/$id#monit");
    }

    /** Runs the auto-update check of an agent at once ("start" via Monit httpd); false if it cannot be reached. */
    private function kickUpdate(array $host): bool
    {
        $service = AgentUpdate::updateService($host) ?? $this->reportedUpdateService((int) $host['id']);
        if ($service === null || $host['offline_since'] !== null || !MonitClient::available($host)) {
            return false;
        }
        return MonitClient::action($host, $service, 'start')['ok'];
    }

    /** Name of the auto-update service among those Monit reports (unmanaged agents have no prepared check). */
    private function reportedUpdateService(int $id): ?string
    {
        foreach ($this->reported($id) as $r) {
            if ((int) $r['type'] === 7 && preg_match('/(^|[-_])bmon[-_]?update$/i', $r['name'])) {
                return $r['name'];
            }
        }
        return null;
    }

    /** GET /agentconf/delete?ids[]=…: the agents selected in the list, to confirm their deletion. */
    public function deleteConfirm(): string
    {
        $ids = self::selectedIds($_GET);
        if (!$ids) {
            flash('error', 'Select the agents to delete first.');
            redirect('/agentconf');
        }
        $hosts = Db::all(
            'SELECT h.id, ' . Db::hostName() . ' AS hostname, h.remote_addr, h.os_name, h.os_release, h.last_seen, h.offline_since,
                    (SELECT COUNT(*) FROM ' . Db::collector('services') . ' s WHERE s.host_id = h.id) AS services
               FROM ' . Db::collector('hosts') . ' h ' . Db::hostMetaJoin()
            . ' WHERE h.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY hostname',
            $ids
        );
        $counts = AgentChecks::counts();
        return View::render('agentconf/delete', [
            'title' => 'Delete agents', 'nav' => 'agentconf', 'hosts' => $hosts, 'counts' => $counts,
            'allowed' => HostDelete::allowed(), 'back' => is_string($_GET['back'] ?? null) ? $_GET['back'] : '',
        ]);
    }

    /** POST /agentconf/delete: deletes the selected offline agents (as Status → host → Delete, one by one). */
    public function deleteMany(): never
    {
        $ids = self::selectedIds($_POST);
        $offline = array_filter($ids, static fn (int $id) => (Db::host($id)['offline_since'] ?? null) !== null);
        if (!$ids) {
            flash('error', 'No agents selected.');
            redirect('/agentconf');
        }
        if (trim((string) ($_POST['confirm_count'] ?? '')) !== (string) count($offline)) {
            flash('error', 'Type the number of agents to delete (' . count($offline) . ') to confirm.');
            redirect('/agentconf/delete?' . http_build_query(['ids' => $ids]));
        }
        $done = [];
        $failed = [];
        foreach ($offline as $id) {
            $host = Db::host($id);
            $r = HostDelete::delete($id);
            if (!$r['ok']) {
                $failed[] = ($host['hostname'] ?? "id $id") . ': ' . $r['error'];
                if (str_contains($r['error'], 'GRANT')) {
                    break;  // the same for every host
                }
                continue;
            }
            $c = $r['counts'];
            $done[] = $host['hostname'];
            Audit::log('host.delete', "{$host['hostname']} (id $id, Monit ID {$host['monit_id']}, {$host['remote_addr']}, bulk from Agent): "
                . "{$c['services']} services, {$c['events']} events, {$c['agent_checks']} AgentConf checks, {$c['agent_releases']} published versions");
        }
        $skipped = count($ids) - count($offline);
        if ($done) {
            flash('success', count($done) . ' agent' . (count($done) === 1 ? '' : 's') . ' deleted with services, events, notes, inventory and checks: '
                . implode(', ', $done) . '. If one of them reports again, it appears as a new host.');
        }
        if ($failed) {
            flash('error', 'Not deleted: ' . implode(' · ', $failed));
        }
        if ($skipped > 0) {
            flash('error', $skipped . ' selected agent' . ($skipped === 1 ? ' is' : 's are') . ' reporting again (or gone) and ' . ($skipped === 1 ? 'was' : 'were') . ' left alone.');
        }
        redirect('/agentconf');
    }

    /** POST /agentconf/{id}/ports: asks the agent for its listening ports (through the auto-update check). */
    public function scanPorts(int $id): never
    {
        $host = $this->hostRow($id);
        \Bmon\Web\AgentPorts::request($id, (string) Auth::user()['username']);
        $service = AgentUpdate::updateService($host);
        $sent = false;
        if ($service !== null && $host['offline_since'] === null && MonitClient::available($host)) {
            $sent = MonitClient::action($host, $service, 'start')['ok'];
        }
        Audit::log('agentconf.ports_requested', "{$host['hostname']} (id $id)" . ($sent ? '' : ', at the next run'));
        flash($sent ? 'success' : 'info', $sent
            ? 'Scan requested: the result opens below in a few seconds.'
            : 'Scan requested, but the agent could not be contacted now: it runs it at its next auto-update run.');
        redirect("/agentconf/$id#ports-open");
    }

    /** GET /agentconf/{id}/monit-status: the Monit binary panel content (HTML fragment). */
    public function monitStatus(int $id): string
    {
        $host = $this->hostRow($id);
        header('Cache-Control: no-store');
        $os = OsInfo::parse((string) (Db::one('SELECT ' . OsInfo::sql('h') . ' AS o FROM ' . Db::collector('hosts') . ' h WHERE h.id = ?', [$id])['o'] ?? ''));
        return View::render('agentconf/_monit', ['host' => $host, 'monitJob' => \Bmon\Web\MonitUpdates::get($host),
            'monitArch' => \Bmon\Web\MonitBinaries::agentArch($host, $os)], null);
    }

    /** GET /agentconf/{id}/ports-status: the Listening ports panel content (HTML fragment). */
    public function portsStatus(int $id): string
    {
        $this->hostRow($id);
        header('Cache-Control: no-store');
        return View::render('agentconf/_ports', ['ports' => \Bmon\Web\AgentPorts::get($id)], null);
    }

    /**
     * POST /agentconf/{id}/deploy ("Deploy configuration to host"): publishes the
     * enabled checks (if they changed) and runs the auto-update check of the agent
     * at once ("start" through Monit httpd). If the agent cannot be reached the
     * version stays published and the agent takes it at its next run.
     */
    public function deploy(int $id): never
    {
        $this->requireManaged($id);
        $host = $this->hostRow($id);
        $by = (string) Auth::user()['username'];
        $r = AgentUpdate::publish($host, $by);
        if (!$r['ok'] && empty($r['unchanged'])) {
            flash('error', $r['error']);
            redirect("/agentconf/$id");
        }
        $release = $r['release'] ?? AgentUpdate::latest($id);
        if ($release === null) {
            flash('error', 'Nothing to deploy.');
            redirect("/agentconf/$id");
        }
        $short = substr($release['version'], 0, 12);
        if ($r['ok']) {
            Audit::log('agentconf.publish', "{$host['hostname']} (id $id) version $short ({$release['checks']} checks)");
        }
        $warn = AgentUpdate::warnings($id);
        $warnText = $warn ? ' Warning: ' . implode(' ', $warn) : '';
        $what = $r['ok'] ? "Version $short published" : "Version $short (unchanged)";

        $state = AgentUpdate::state($id);
        if (!$r['ok'] && $state !== null && $state['installed_version'] === $release['version']) {
            flash('success', "Nothing changed: the agent already runs version $short.");
            redirect("/agentconf/$id");
        }
        $service = AgentUpdate::updateService($host);
        $reason = match (true) {
            $service === null => 'it has no enabled "Bmon auto-update" check',
            $host['offline_since'] !== null => 'it is offline',
            !MonitClient::available($host) => 'Bmon-web cannot reach its Monit httpd',
            default => null,
        };
        if ($reason === null) {
            $a = MonitClient::action($host, $service, 'start');
            Audit::log('agentconf.deploy', "{$host['hostname']} (id $id) version $short, start $service: " . ($a['ok'] ? 'sent' : 'failed: ' . $a['message']));
            if ($a['ok']) {
                flash($warn ? 'error' : 'success', "$what and sent to the agent: Monit runs “{$service}” at its next cycle, the status below updates when it is installed." . $warnText);
                redirect("/agentconf/$id");
            }
            $reason = 'its Monit did not accept the request (' . $a['message'] . ')';
        }
        flash('error', "$what, but the agent was not contacted now: $reason. It installs the version at its next auto-update run." . $warnText);
        redirect("/agentconf/$id");
    }

    /** GET /dl/{token}: the tar.gz, without signing in. Plain-text errors, for curl. */
    public function publicDownload(string $token): never
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        [$state, $row] = DownloadLinks::resolve($token);
        $host = $state === 'ok'
            ? Db::host((int) $row['host_id'])
            : null;
        if ($state !== 'ok' || $host === null) {
            http_response_code($state === 'expired' || $state === 'revoked' ? 410 : 404);
            header('Content-Type: text/plain; charset=utf-8');
            echo match ($state) {
                'expired' => "This download link has expired: create a new one in Bmon-web (AgentConf).\n",
                'revoked' => "This download link has been revoked: create a new one in Bmon-web (AgentConf).\n",
                default => "Unknown download link.\n",
            };
            exit;
        }
        $hostFull = $this->hostRow((int) $host['id']);
        if (($why = AgentRequired::refusal((int) $host['id'])) !== null) {
            http_response_code(409);
            header('Content-Type: text/plain; charset=utf-8');
            echo $why, "\n";
            exit;
        }
        $bytes = AgentChecks::archive($hostFull);
        $ip = client_ip();
        DownloadLinks::markUsed((int) $row['id'], $ip);
        Audit::log('agentconf.link_download', "{$host['hostname']} (id {$host['id']}) from $ip",
            ['id' => null, 'username' => 'link:' . $row['created_by']]);
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . AgentChecks::archiveName($hostFull) . '"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }

    // -------------------------------------------------------------------------

    /** Data of the Auto-update panel of the agent page. */
    private function updateInfo(array $host): array
    {
        $id = (int) $host['id'];
        $release = AgentUpdate::latest($id);
        $state = AgentUpdate::state($id);
        $service = AgentUpdate::updateService($host);
        $reported = $service !== null && Db::value(
            'SELECT 1 FROM ' . Db::collector('services') . ' WHERE host_id = ? AND name = ?', [$id, $service]) !== null;
        return [
            'release' => $release,
            'state' => $state,
            'changed' => $release === null || !hash_equals($release['fingerprint'], AgentChecks::fingerprint($host)),
            'warnings' => AgentUpdate::warnings($id),
            'service' => $service,
            'serviceReported' => $reported,
            'canTrigger' => $reported && $host['offline_since'] === null && MonitClient::available($host),
        ];
    }

    /** Stops an action that changes or publishes the checks of an unmanaged agent. */
    private function requireManaged(int $id): void
    {
        if (AgentUnmanaged::is($id)) {
            flash('error', 'This agent is unmanaged: its checks are written by hand on the host. Press "Manage from Bmon" to prepare and deploy checks here.');
            redirect("/agentconf/$id");
        }
    }

    /** POST /agentconf/{id}/unmanage: Bmon-web stops publishing checks to the agent. */
    public function unmanage(int $id): never
    {
        $host = $this->hostRow($id);
        AgentUnmanaged::set($id, (string) Auth::user()['username']);
        $revoked = DownloadLinks::revokeHost($id);
        Audit::log('agentconf.unmanage', "{$host['hostname']} (id $id)" . ($revoked ? ", download link revoked" : ''));
        flash('success', "{$host['hostname']} is now unmanaged: write its checks by hand in " . AgentChecks::monitDir()
            . ' on the host. The checks prepared in Bmon are kept (hidden) for when it is managed again; the auto-update check, if it is there, finds nothing to install.');
        redirect("/agentconf/$id");
    }

    /** POST /agentconf/{id}/manage: back to checks prepared and deployed from Bmon-web. */
    public function manage(int $id): never
    {
        $host = $this->hostRow($id);
        AgentUnmanaged::clear($id);
        Audit::log('agentconf.manage', "{$host['hostname']} (id $id)");
        flash('success', "{$host['hostname']} is managed from Bmon again. The next deploy replaces the files written by hand in "
            . AgentChecks::monitDir() . ' with the checks prepared here: create the checks you need first ("Create check" next to the services Monit reports).');
        redirect("/agentconf/$id");
    }

    protected function hostRow(int $id): array
    {
        return Db::host($id) ?? throw new HttpException(404, 'Agent not found.');
    }

    /**
     * Owner of the checks handled by newCheck/create/edit/update/delete: an agent
     * here, a check group in GroupChecksController. sid = host_id of agent_checks.
     */
    protected function scope(int $id): array
    {
        $host = $this->hostRow($id);
        $this->requireManaged($id);
        return [
            'kind' => 'host', 'sid' => $id, 'id' => $id, 'base' => "/agentconf/$id",
            'name' => $host['hostname'], 'monit_hostname' => $host['monit_hostname'], 'host' => $host,
            'crumbs' => [['/agentconf', 'Agent'], ["/agentconf/$id", $host['hostname']]],
            'back' => 'Back to the agent', 'what' => 'this agent',
        ];
    }

    private function check(array $scope, int $checkId): array
    {
        return AgentChecks::find($scope['sid'], $checkId) ?? throw new HttpException(404, 'Check not found.');
    }

    /** Services Monit reports for the host (its current configuration, whoever wrote it). */
    private function reported(int $id): array
    {
        return Db::all(
            'SELECT name, type, status, monitor FROM ' . Db::collector('services') . '
              WHERE host_id = ? ORDER BY FIELD(type, ' . implode(',', Monit::TYPE_ORDER) . '), name',
            [$id]
        );
    }

    protected function auditWho(array $sc): string
    {
        return $sc['kind'] === 'host' ? "{$sc['name']} (id {$sc['id']})" : "group {$sc['name']} (id {$sc['id']})";
    }

    private function syntaxNote(?array $syntax): string
    {
        return match ($syntax['ok'] ?? null) {
            true => ' monit -t: syntax OK.',
            false => ' Saved although monit -t reported errors.',
            default => ' (not checked: monit is not installed on this server)',
        };
    }
}
