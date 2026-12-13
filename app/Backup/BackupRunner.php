<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/** Orchestration des tâches de sauvegarde et de leur exécution. */
final class BackupRunner
{
    private readonly BackupJobStore $jobs;

    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $this->jobs = new BackupJobStore($config->dataDir());
    }

    /** @return array<string, mixed> */
    public function start(string $groupId, string $trigger = 'ui'): array
    {
        $this->backups->group($groupId);
        $job = $this->jobs->create($groupId, $trigger);
        $token = (string) $job['token'];
        unset($job['token']);
        $launched = $this->launch($job['id'], $token);
        return $this->publicJob($job + [
            'launched' => $launched,
            'run_url' => $this->runUrl($job['id'], $token),
            'cli' => 'php public/runjobs.php --job=' . $job['id'] . ' --token=' . $token,
        ]);
    }

    /** @return array<string, mixed> */
    public function runGroup(string $groupId, string $trigger = 'cli'): array
    {
        $this->backups->group($groupId);
        $job = $this->jobs->create($groupId, $trigger);
        return $this->runJob((string) $job['id'], null, true);
    }

    /** @return array<string, mixed> */
    public function runJob(string $id, ?string $token = null, bool $allowWithoutToken = false): array
    {
        $job = $this->jobs->get($id);
        if (($job['status'] ?? '') === 'succeeded' || ($job['status'] ?? '') === 'partial') {
            return $this->publicJob($job);
        }
        if (!$allowWithoutToken && ($token === null || !$this->jobs->verifyToken($id, $token))) {
            throw new BackupException('Jeton de tâche invalide ou expiré.');
        }
        $locks = $this->jobs->acquireLocks((string) $job['group']);
        try {
            $job['status'] = 'running';
            $job['phase'] = 'preflight';
            $job['started_at'] = $job['started_at'] ?? gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'info', 'Préflight de la sauvegarde.');
            if ($this->freeSpaceLow()) {
                throw new BackupException('Espace disque insuffisant.');
            }
            $group = $this->backups->group((string) $job['group']);
            $builder = new BackupArchiveBuilder($this->config, $this->backups, (string) $job['group'], $group, $id);
            $result = $builder->build(function (string $phase, string $message) use (&$job, $id): void {
                $job['phase'] = $phase;
                $job['heartbeat_at'] = gmdate('c');
                $job['progress'] = ['percent' => 50, 'bytes_done' => 0, 'items_done' => 0, 'items_total' => 0];
                $this->jobs->write($job);
                $this->jobs->appendLog($id, 'info', $message);
            });
            $job['archive'] = $result;
            $job['phase'] = 'upload';
            $s3 = $this->uploadS3($group, (string) $job['group'], $result);
            if ($s3 !== null) {
                $job['s3'] = $s3;
                if (!($s3['ok'] ?? false)) $job['warnings'][] = 'S3 : ' . (string) ($s3['error'] ?? 'échec');
            }
            $job['phase'] = 'done';
            $job['status'] = (bool) ($result['complete'] ?? false) ? 'succeeded' : 'partial';
            if ($s3 !== null && !($s3['ok'] ?? false)) {
                $job['status'] = (bool) ($s3['required'] ?? false) ? 'failed' : 'partial';
            }
            $job['progress'] = ['percent' => 100, 'bytes_done' => (int) ($result['bytes'] ?? 0), 'items_done' => (int) ($result['files'] ?? 0), 'items_total' => (int) ($result['files'] ?? 0)];
            $job['finished_at'] = gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $job['warnings'] = $result['warnings'] ?? [];
            $job = $this->notify($group, $job);
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'info', 'Sauvegarde terminée : ' . (string) ($result['archive'] ?? ''), ['size' => $result['size'] ?? 0]);
            $this->applyRetention((string) $job['group']);
            $this->applyS3Retention((string) $job['group'], $id);
            return $this->publicJob($job);
        } catch (\Throwable $error) {
            $job['status'] = 'failed';
            $job['phase'] = 'failed';
            $job['error'] = $error->getMessage();
            $job['finished_at'] = gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            try {
                $job = $this->notify($this->backups->group((string) $job['group']), $job);
            } catch (\Throwable) {
                // Une notification ne doit jamais masquer l'échec initial.
            }
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'error', 'Sauvegarde échouée : ' . $error->getMessage());
            return $this->publicJob($job);
        } finally {
            $this->jobs->releaseLocks($locks);
        }
    }

    /** @return list<array<string, mixed>> */
    public function jobs(int $limit = 30): array
    {
        return array_map(fn (array $job): array => $this->publicJob($job), $this->jobs->list($limit));
    }

    /** @return array<string, mixed> */
    public function job(string $id, bool $withLogs = true): array
    {
        $job = $this->publicJob($this->jobs->get($id));
        if ($withLogs) $job['logs'] = $this->jobs->logs($id, 80);
        return $job;
    }

    /** @return list<array<string, mixed>> */
    public function archives(): array
    {
        $archives = [];
        foreach (glob($this->config->archiveDir() . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) continue;
            $name = basename($path);
            if (preg_match('/\A[a-z0-9-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', $name) !== 1) continue;
            $sidecar = $path . '.meta.json';
            $meta = null;
            if (is_file($sidecar)) {
                try { $meta = json_decode((string) file_get_contents($sidecar), true); } catch (\Throwable) { $meta = null; }
            }
            $archives[] = [
                'name' => $name, 'size' => (int) filesize($path), 'mtime' => gmdate('c', (int) filemtime($path)),
                'group' => is_array($meta) ? ($meta['group'] ?? null) : null,
                'sha256' => is_array($meta) ? ($meta['sha256'] ?? null) : null,
                'encrypted' => is_array($meta) ? (bool) ($meta['encrypted'] ?? false) : null,
            ];
        }
        usort($archives, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
        return $archives;
    }

    /** @return array<string, mixed>|null */
    public function runPending(): ?array
    {
        $job = $this->jobs->findPending();
        if ($job === null) return null;
        return $this->runJob((string) $job['id'], null, true);
    }

    /** @return list<string> */
    public function enabledGroups(): array
    {
        return array_keys($this->backups->groups(true));
    }

    public function verifyWorkerToken(string $token, ?string $group = null): bool
    {
        $security = $this->config->all()['security'] ?? [];
        $tokens = is_array($security['worker_tokens'] ?? null) ? $security['worker_tokens'] : [];
        foreach ($tokens as $entry) {
            if (!is_array($entry) || !(bool) ($entry['enabled'] ?? true)) continue;
            if (!is_string($entry['hash'] ?? null) || !hash_equals($entry['hash'], hash('sha256', $token))) continue;
            $scope = $entry['groups'] ?? ['*'];
            if (!is_array($scope) || in_array('*', $scope, true) || ($group !== null && in_array($group, $scope, true))) return true;
            if ($group === null && $scope === []) return false;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function publicJob(array $job): array
    {
        unset($job['token_hash']);
        if (isset($job['archive']['path'])) unset($job['archive']['path']);
        return $job;
    }

    private function launch(string $id, string $token): bool
    {
        if (!function_exists('proc_open')) return false;
        $script = $this->config->root() . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'runjobs.php';
        $php = rtrim(PHP_BINDIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'php';
        $command = [$php, $script, '--job=' . $id, '--token=' . $token];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']];
        try {
            $process = @proc_open($command, $descriptors, $pipes, $this->config->root());
        } catch (\Throwable) {
            return false;
        }
        if (!is_resource($process)) return false;
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        return true;
    }

    private function runUrl(string $id, string $token): string
    {
        $base = rtrim($this->config->appUrl(), '/') . rtrim($this->config->basePath(), '/');
        return $base . '/runjobs.php?job=' . rawurlencode($id) . '&token=' . rawurlencode($token);
    }

    private function freeSpaceLow(): bool
    {
        $minimum = $this->backups->tmpMinFreeBytes();
        if ($minimum <= 0) return false;
        $free = @disk_free_space($this->config->dataDir());
        return $free !== false && $free < $minimum;
    }

    /** @param array<string, mixed> $group
     *  @param array<string, mixed> $result
     *  @return array<string, mixed>|null
     */
    private function uploadS3(array $group, string $groupId, array $result): ?array
    {
        $s3 = $this->backups->s3ForGroup($groupId);
        if (!$s3['enabled'] || !is_string($s3['disk'] ?? null)) return null;
        $disk = $s3['disk'];
        try {
            $storage = new S3Storage($this->backups->s3Disk($disk));
            $name = (string) ($result['archive'] ?? '');
            $path = (string) ($result['path'] ?? '');
            if ($name === '' || $path === '' || !is_file($path)) throw new BackupException('Archive locale introuvable pour S3.');
            $metadata = [
                'sha256' => (string) ($result['sha256'] ?? ''), 'format-version' => '1',
                'key-id' => (string) ($result['key_id'] ?? ''), 'group' => $groupId,
                'created-at' => gmdate('c'),
            ];
            $uploaded = $storage->uploadArchive($path, $name, (string) ($s3['prefix'] ?? ''), $metadata);
            if (!$storage->verify($uploaded['key'], (int) ($result['size'] ?? 0), ['sha256' => $metadata['sha256'], 'group' => $groupId])) {
                throw new BackupException('Vérification HeadObject S3 échouée.');
            }
            $sidecar = $storage->uploadSidecar($path . '.meta.json', $uploaded['key'], $metadata);
            return ['ok' => true, 'disk' => $disk, 'key' => $uploaded['key'], 'sidecar' => $sidecar, 'required' => $s3['required'], 'size' => $uploaded['size']];
        } catch (\Throwable $error) {
            return ['ok' => false, 'disk' => $disk, 'error' => $error->getMessage(), 'required' => $s3['required']];
        }
    }

    /**
     * @param array<string, mixed> $group
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function notify(array $group, array $job): array
    {
        try {
            $service = new NotificationService($this->backups);
            $event = match ($job['status'] ?? '') {
                'succeeded' => 'success', 'failed' => 'failed', default => 'partial',
            };
            $job['notifications'] = $service->sendForJob($group, $job, $event);
        } catch (\Throwable $error) {
            $job['warnings'][] = 'Notifications : ' . $error->getMessage();
        }
        return $job;
    }

    private function applyS3Retention(string $groupId, string $jobId): void
    {
        $s3 = $this->backups->s3ForGroup($groupId);
        if (!$s3['enabled'] || !is_string($s3['disk'] ?? null)) return;
        $days = $this->backups->s3RetentionDays();
        if ($days === 0) return;
        try {
            $storage = new S3Storage($this->backups->s3Disk($s3['disk']));
            $cutoff = time() - ($days * 86400);
            foreach ($storage->listArchives((string) ($s3['prefix'] ?? '')) as $archive) {
                $lastModified = $archive['last_modified'] !== null ? strtotime($archive['last_modified']) : false;
                if ($lastModified === false || $lastModified >= $cutoff) continue;
                $storage->delete($archive['key']);
                $storage->delete($archive['key'] . '.meta.json');
                $this->jobs->appendLog($jobId, 'info', 'Rétention S3 : ' . basename($archive['key']));
            }
        } catch (\Throwable $error) {
            $this->jobs->appendLog($jobId, 'warning', 'Rétention S3 impossible : ' . $error->getMessage());
        }
    }

    private function applyRetention(string $groupId): void
    {
        $days = $this->backups->retentionDays();
        if ($days === 0) return;
        $cutoff = time() - ($days * 86400);
        foreach (glob($this->config->archiveDir() . DIRECTORY_SEPARATOR . $groupId . '_*.zip') ?: [] as $path) {
            if (!is_file($path) || is_link($path)) continue;
            if (preg_match('/\A' . preg_quote($groupId, '/') . '_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', basename($path)) !== 1) continue;
            if ((int) filemtime($path) < $cutoff) {
                @unlink($path);
                @unlink($path . '.meta.json');
            }
        }
    }
}
