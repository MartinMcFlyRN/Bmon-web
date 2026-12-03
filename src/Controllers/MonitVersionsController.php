<?php

declare(strict_types=1);

namespace Bmon\Web\Controllers;

use Bmon\Web\Audit;
use Bmon\Web\Auth;
use Bmon\Web\HttpException;
use Bmon\Web\MonitBinaries;
use Bmon\Web\View;

/** Agent → Monit versions: the Monit binaries the agents can be updated to, per architecture. */
final class MonitVersionsController
{
    public function index(array $errors = [], array $old = []): string
    {
        return View::render('agentconf/monit_versions', [
            'title' => 'Monit versions', 'nav' => 'agentconf',
            'byArch' => MonitBinaries::byArch(), 'errors' => $errors, 'old' => $old,
        ]);
    }

    /** POST /agentconf/monit-versions: upload a binary or a Monit tarball. */
    public function upload(): string
    {
        $old = ['version' => trim((string) ($_POST['version'] ?? '')), 'notes' => trim((string) ($_POST['notes'] ?? ''))];
        $u = $_FILES['binary'] ?? null;
        $err = match (true) {
            !is_array($u) || ($u['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE => 'Choose the monit binary or the Monit tarball.',
            in_array($u['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) => 'The file is bigger than upload_max_filesize (' . ini_get('upload_max_filesize') . ') of PHP.',
            $u['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($u['tmp_name']) => 'The upload failed (error ' . (int) $u['error'] . ').',
            $u['size'] > MonitBinaries::MAX_UPLOAD => 'Too big (max ' . (MonitBinaries::MAX_UPLOAD >> 20) . ' MB).',
            default => null,
        };
        $b = null;
        if ($err === null) {
            $name = mb_substr(basename((string) $u['name']), 0, 200);
            $b = MonitBinaries::inspect((string) file_get_contents($u['tmp_name']), $name);
            if (!$b['ok']) {
                $err = $b['error'];
            }
        }
        $version = $old['version'] !== '' ? $old['version'] : (string) ($b['version'] ?? '');
        if ($err === null && !preg_match('/^\d+\.\d+(\.\d+){0,2}$/', $version)) {
            $err = $old['version'] !== '' ? 'The version must look like 5.34.4.' : 'The version cannot be read from the file: type it in the Version field.';
        }
        if ($err !== null) {
            http_response_code(422);
            return $this->index(['binary' => $err], $old);
        }
        if ($b['version'] !== '' && $b['version'] !== $version) {
            flash('info', "The binary says it is Monit {$b['version']}, saved as $version as you typed.");
        }
        $id = MonitBinaries::save($b, $name, $version, $old['notes'], (string) Auth::user()['username']);
        Audit::log('agentconf.monit_bin_upload', "Monit $version {$b['arch']} (id $id, {$b['info']}, sha256 " . substr(hash('sha256', $b['bytes']), 0, 12) . ", from $name)");
        flash('success', "Monit $version for {$b['arch']} saved ({$b['info']}).");
        redirect('/agentconf/monit-versions');
    }

    /** POST /agentconf/monit-versions/{id}/delete */
    public function delete(int $id): never
    {
        $b = MonitBinaries::find($id) ?? throw new HttpException(404, 'Monit version not found.');
        foreach (MonitBinaries::all() as $row) {
            if ((int) $row['id'] === $id && (int) $row['busy'] > 0) {
                flash('error', "Monit {$b['version']} {$b['arch']} is being installed on {$row['busy']} agent(s): wait for them, or cancel their update.");
                redirect('/agentconf/monit-versions');
            }
        }
        MonitBinaries::delete($id);
        Audit::log('agentconf.monit_bin_delete', "Monit {$b['version']} {$b['arch']} (id $id)");
        flash('success', "Monit {$b['version']} for {$b['arch']} deleted.");
        redirect('/agentconf/monit-versions');
    }
}
