<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/** Orchestration des tâches de sauvegarde et de leur exécution. */
final class BackupRunner
{
    private const DISPATCH_TTL_SECONDS = 900;
    private const DISPATCH_THROTTLE_SECONDS = 30;

    private readonly BackupJobStore $jobs;

    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $this->jobs = new BackupJobStore($config->dataDir(), $backups->jobLogMaxBytes());
    }

    /** @return array<string, mixed> */
    public function start(string $groupId, string $trigger = 'ui'): array
    {
        $this->backups->group($groupId);
        $job = $this->jobs->create($groupId, $trigger);
        unset($job['token']);
        $dispatch = $this->dispatch((string) $job['id']);
        return $this->publicJob($job + [
            'dispatch' => $dispatch,
            'launched' => $dispatch !== 'manual',
            'cli' => 'php public/runjobs.php --job=' . $job['id'],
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
    public function runJob(
        string $id,
        ?string $token = null,
        bool $allowWithoutToken = false,
        ?string $signature = null,
        int $expires = 0,
    ): array
    {
        // L'autorisation précède toute lecture de la tâche : une tâche
        // terminée ne doit pas exposer ses métadonnées sans jeton.
        $authorized = $allowWithoutToken
            || ($token !== null && $token !== '' && $this->jobs->verifyToken($id, $token))
            || ($signature !== null && $signature !== '' && $this->verifyDispatch($id, $signature, $expires));
        if (!$authorized) {
            throw new BackupException('Jeton de tâche invalide ou expiré.');
        }

        $job = $this->jobs->get($id);
        $initialStatus = (string) ($job['status'] ?? '');
        if (in_array($initialStatus, ['succeeded', 'partial', 'cancelled'], true)) {
            return $this->publicJob($job);
        }

        $locks = $this->jobs->acquireLocks((string) $job['group']);
        // Relire après prise du verrou : une annulation a pu être demandée
        // pendant l'attente.
        $job = $this->jobs->get($id);
        if (($job['status'] ?? '') === 'cancelled' || $this->jobs->isCancelRequested($id)) {
            $this->jobs->releaseLocks($locks);
            $job['build'] = null;
            $job['status'] = 'cancelled';
            $job['phase'] = 'cancelled';
            $job['error'] = null;
            $job['finished_at'] = $job['finished_at'] ?? gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $this->jobs->clearCancel($id);
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'info', 'Tâche annulée.');
            $this->discardJobTemporary($id);
            $this->pruneJobHistory();
            $this->dispatchPending(1, true);
            return $this->publicJob($job);
        }
        $builder = null;
        $state = null;
        $group = [];
        $finished = false;
        try {
            if (($job['status'] ?? '') === 'failed') {
                // Relance : repartir d'un état propre, le temporaire a été
                // supprimé dans le bloc catch précédent.
                $job['archive'] = null;
                $job['s3'] = null;
                $job['warnings'] = [];
                $job['finished_at'] = null;
            } elseif (($job['status'] ?? '') === 'interrupted') {
                $job['finished_at'] = null;
            }
            $job['status'] = 'running';
            $job['phase'] = 'preflight';
            $job['started_at'] = $job['started_at'] ?? gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $job['error'] = null;
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'info', 'Préflight de la sauvegarde.');
            if ($this->freeSpaceLow()) {
                throw new BackupException('Espace disque insuffisant.');
            }
            $group = $this->backups->group((string) $job['group']);
            $builder = new BackupArchiveBuilder($this->config, $this->backups, (string) $job['group'], $group, $id);
            $state = is_array($job['build'] ?? null) ? $job['build'] : null;
            $checkCancel = function () use ($id): void {
                if ($this->jobs->isCancelRequested($id)) {
                    throw new BackupCancelledException('Tâche annulée.');
                }
            };

            $lastBeat = 0.0;
            $progress = function (string $phase, string $message, ?array $progress = null) use (&$job, &$lastBeat, $id, $checkCancel): void {
                $checkCancel();
                $job['phase'] = $phase;
                if (is_array($progress)) {
                    $job['progress'] = $progress;
                }
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->write($job);
                $this->jobs->appendLog($id, 'info', $message);
                $lastBeat = microtime(true);
            };
            $heartbeat = function (?array $progress = null) use (&$job, &$lastBeat, $checkCancel): void {
                $checkCancel();
                $now = microtime(true);
                if ($now - $lastBeat < 2.0) return;
                $lastBeat = $now;
                if (is_array($progress)) {
                    $job['progress'] = $progress;
                }
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->write($job);
            };
            $checkCancel();

            if ($this->backups->singleStep()) {
                // Mode single_step : toute l'archive est construite dans
                // l'exécution en cours, en reprenant l'état éventuellement
                // laissé par une exécution interrompue.
                $result = $builder->build($progress, $heartbeat, $state);
                $this->completeJob($job, $group, $result, $id);
                $finished = true;
            } else {
                // Mode étapes : chaque exécution (HTTP ou CLI) ne fait qu'une
                // étape bornée, puis rend la main et déclenche la suivante.
                $step = $builder->step($state, $this->backupDeadline(), $progress, $heartbeat);
                $job['build'] = $step['state'];
                $job['phase'] = $step['phase'];
                $job['progress'] = $step['progress'];
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->write($job);

                if ($step['done']) {
                    /** @var array<string, mixed> $result */
                    $result = $step['result'];
                    $this->completeJob($job, $group, $result, $id);
                    $finished = true;
                } else {
                    $this->jobs->appendLog($id, 'info', 'Étape de construction terminée ; reprise planifiée.');
                }
            }
        } catch (\Throwable $error) {
            if ($builder !== null) {
                try { $builder->discard(); } catch (\Throwable) { /* nettoyage best effort */ }
            }
            $job['build'] = null;
            if ($error instanceof BackupCancelledException || $this->jobs->isCancelRequested($id)) {
                $job['status'] = 'cancelled';
                $job['phase'] = 'cancelled';
                $job['error'] = null;
                $job['finished_at'] = gmdate('c');
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->clearCancel($id);
                $this->jobs->write($job);
                $this->jobs->appendLog($id, 'info', 'Tâche annulée.');
                $finished = true;
            } else {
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
                $finished = true;
            }
        } finally {
            $this->jobs->releaseLocks($locks);
        }

        if ($finished) {
            // Le verrou est libéré : relancer la tâche en attente suivante.
            $this->pruneJobHistory();
            $this->dispatchPending(1, true);
            return $this->publicJob($job);
        }

        if ($this->jobs->isCancelRequested($id)) {
            try { $builder->discard(); } catch (\Throwable) { /* nettoyage best effort */ }
            $job['build'] = null;
            $job['status'] = 'cancelled';
            $job['phase'] = 'cancelled';
            $job['error'] = null;
            $job['finished_at'] = gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $this->jobs->clearCancel($id);
            $this->jobs->write($job);
            $this->jobs->appendLog($id, 'info', 'Tâche annulée.');
            $this->pruneJobHistory();
            $this->dispatchPending(1, true);
            return $this->publicJob($job);
        }

        // Seul le chemin « étape terminée, construction à poursuivre » arrive ici.
        $job['status'] = 'pending';
        $job['phase'] = 'build';
        $job['heartbeat_at'] = gmdate('c');
        $this->jobs->write($job);
        $dispatch = $this->dispatch($id);
        // Ne jamais réécrire l'état local après le dispatch : le worker suivant
        // a pu avancer et enregistrer un point de contrôle plus récent.
        $current = $this->jobs->get($id);
        $current['dispatch'] = $dispatch;
        return $this->publicJob($current);
    }

    /** @return array<string, mixed> */
    public function cancel(string $id): array
    {
        $job = $this->jobs->get($id);
        $status = (string) ($job['status'] ?? '');
        if (in_array($status, ['succeeded', 'partial', 'failed', 'cancelled'], true)) {
            return $this->publicJob($job);
        }
        $this->jobs->requestCancel($id);
        if ($status === 'running') {
            $this->jobs->appendLog($id, 'info', 'Annulation demandée.');
            return $this->publicJob($job);
        }
        // Tâche en attente ou interrompue : aucun worker ne la détient.
        $job['build'] = null;
        $job['status'] = 'cancelled';
        $job['phase'] = 'cancelled';
        $job['error'] = null;
        $job['finished_at'] = gmdate('c');
        $job['heartbeat_at'] = gmdate('c');
        $this->jobs->clearCancel($id);
        $this->jobs->write($job);
        $this->jobs->appendLog($id, 'info', 'Tâche annulée.');
        $this->discardJobTemporary($id);
        $this->pruneJobHistory();
        $this->dispatchPending(1, true);
        return $this->publicJob($job);
    }

    /**
     * Applique la rétention des tâches terminées (âge et nombre) et nettoie
     * leurs journaux et dossiers temporaires.
     *
     * @return array{purged: int, logs: int, temps: int}
     */
    public function pruneJobHistory(): array
    {
        $result = $this->jobs->prune($this->backups->jobRetentionDays(), $this->backups->jobRetentionMaxJobs());
        $temps = $this->deleteJobTemporaries($result['ids']);
        $temps += $this->purgeOrphanJobTemporaries();
        return ['purged' => count($result['ids']), 'logs' => $result['logs'], 'temps' => $temps];
    }

    /**
     * Purge manuelle de toutes les tâches terminées ; les tâches pending et
     * running sont conservées.
     *
     * @return array{purged: int, logs: int, temps: int}
     */
    public function purgeJobs(): array
    {
        $result = $this->jobs->purgeTerminal();
        $temps = $this->deleteJobTemporaries($result['ids']);
        $temps += $this->purgeOrphanJobTemporaries();
        return ['purged' => count($result['ids']), 'logs' => $result['logs'], 'temps' => $temps];
    }

    /** @param list<string> $ids */
    private function deleteJobTemporaries(array $ids): int
    {
        $deleted = 0;
        foreach ($ids as $id) {
            if ($this->discardJobTemporary($id)) ++$deleted;
        }
        return $deleted;
    }

    private function purgeOrphanJobTemporaries(): int
    {
        $dataDir = $this->config->dataDir();
        $deleted = 0;
        foreach (glob($dataDir . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'backup-*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (is_link($dir) || !is_dir($dir)) continue;
            $id = substr(basename($dir), strlen('backup-'));
            if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) continue;
            if (is_file($dataDir . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . $id . '.json')) continue;
            $this->removeTemporaryDirectory($dir);
            if (!is_dir($dir)) ++$deleted;
        }
        return $deleted;
    }

    private function discardJobTemporary(string $id): bool
    {
        $dir = $this->config->dataDir() . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'backup-' . $id;
        if (!is_dir($dir)) return false;
        $this->removeTemporaryDirectory($dir);
        return !is_dir($dir);
    }

    private function removeTemporaryDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || is_file($path)) @unlink($path);
            elseif (is_dir($path)) $this->removeTemporaryDirectory($path);
        }
        @rmdir($dir);
    }

    /**
     * @param array<string, mixed> $job
     * @param array<string, mixed> $group
     * @param array<string, mixed> $result
     */
    private function completeJob(array &$job, array $group, array $result, string $id): void
    {
        $job['build'] = null;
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
        $job['progress'] = [
            'percent' => 100,
            'bytes_done' => (int) ($result['bytes'] ?? 0),
            'bytes_total' => (int) ($result['bytes'] ?? 0),
            'items_done' => (int) ($result['files'] ?? 0),
            'items_total' => (int) ($result['files'] ?? 0),
        ];
        $job['finished_at'] = gmdate('c');
        $job['heartbeat_at'] = gmdate('c');
        $job['warnings'] = array_values(array_unique(array_merge(
            is_array($job['warnings'] ?? null) ? $job['warnings'] : [],
            is_array($result['warnings'] ?? null) ? $result['warnings'] : [],
        )));
        $job = $this->notify($group, $job);
        $this->jobs->write($job);
        $this->jobs->appendLog($id, 'info', 'Sauvegarde terminée : ' . (string) ($result['archive'] ?? ''), ['size' => $result['size'] ?? 0]);
        $this->applyRetention((string) $job['group']);
        $this->applyS3Retention((string) $job['group'], $id);
        $this->jobs->clearCancel($id);
    }

    private function backupDeadline(): float
    {
        $step = $this->backups->stepSeconds();
        $max = (int) ini_get('max_execution_time');
        if ($max < 0) $max = 0;
        if ($max > 0) $step = min($step, max(1, $max - $this->backups->timeMarginSeconds()));
        return microtime(true) + $step;
    }

    /** @return list<array<string, mixed>> */
    public function jobs(int $limit = 30): array
    {
        $this->pruneJobHistory();
        $this->dispatchPending();
        return array_map(fn (array $job): array => $this->publicJob($job), $this->jobs->list($limit));
    }

    /**
     * Relance les tâches restées en attente (déclenchement automatique
     * indisponible au moment de leur création, ou reprise après redémarrage).
     *
     * @return array<string, string> identifiants dispatchés et mode retenu
     */
    public function dispatchPending(int $limit = 2, bool $force = false): array
    {
        if (!$force && !$this->shouldDispatchPending()) return [];
        $jobs = $this->jobs->list(50);
        foreach ($jobs as $job) {
            if (($job['status'] ?? '') === 'running') return [];
        }
        $pending = [];
        foreach ($jobs as $job) {
            if (($job['status'] ?? '') !== 'pending') continue;
            // Une tâche qui vient d'être mise en pause a déjà une suite
            // planifiée : ne pas la relancer en double.
            $heartbeat = $job['heartbeat_at'] ?? null;
            if (is_string($heartbeat) && strtotime($heartbeat) > time() - 60) continue;
            $pending[] = $job;
        }
        $pending = array_reverse($pending);
        $dispatched = [];
        foreach (array_slice($pending, 0, max(1, $limit)) as $job) {
            $id = (string) ($job['id'] ?? '');
            if ($id === '') continue;
            try {
                $mode = $this->dispatch($id);
            } catch (\Throwable) {
                continue;
            }
            if ($mode !== 'manual') $dispatched[$id] = $mode;
        }
        return $dispatched;
    }

    /** @return array<string, mixed> */
    public function job(string $id, bool $withLogs = true): array
    {
        if (PHP_SAPI !== 'cli') $this->dispatchPending();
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
            if (preg_match('/\A[a-z0-9_-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', $name) !== 1) continue;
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
    public function runPending(?string $group = null): ?array
    {
        $job = $this->jobs->findPending($group);
        if ($job === null) return null;
        try {
            return $this->runJob((string) $job['id'], null, true);
        } catch (BackupException $error) {
            if ($error->getMessage() === 'JOB_BUSY') return null;
            throw $error;
        }
    }

    /** @return list<string> */
    public function enabledGroups(): array
    {
        return array_keys($this->backups->groups(true));
    }

    /**
     * Vérifie un jeton worker pour une action et un groupe donnés.
     *
     * @param string $action `run` (créer une sauvegarde), `pending` (reprendre
     *                       une tâche en attente) ou `*` (aucune restriction
     *                       d'action demandée).
     */
    public function verifyWorkerToken(string $token, ?string $group = null, string $action = '*'): bool
    {
        $security = $this->config->all()['security'] ?? [];
        $tokens = is_array($security['worker_tokens'] ?? null) ? $security['worker_tokens'] : [];
        foreach ($tokens as $entry) {
            if (!is_array($entry) || !(bool) ($entry['enabled'] ?? true)) continue;
            if (!is_string($entry['hash'] ?? null) || !hash_equals($entry['hash'], hash('sha256', $token))) continue;
            // Une entrée sans `actions` conserve le comportement historique :
            // le jeton peut tout faire. Une valeur mal formée refuse tout.
            $actions = array_key_exists('actions', $entry) ? $entry['actions'] : ['*'];
            if (!is_array($actions) || !array_is_list($actions)) continue;
            if (!in_array('*', $actions, true) && !in_array($action, $actions, true)) continue;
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
        unset($job['token_hash'], $job['build']);
        if (isset($job['archive']['path'])) unset($job['archive']['path']);
        $id = (string) ($job['id'] ?? '');
        $status = (string) ($job['status'] ?? '');
        if ($id !== '' && in_array($status, ['pending', 'running'], true)) {
            $job['cancel_requested'] = $this->jobs->isCancelRequested($id);
        }
        if ($id !== '' && in_array($status, ['pending', 'interrupted', 'failed'], true)) {
            $job['run_url'] = $this->signedRunUrl($id);
            $job['worker_url'] = $job['run_url'];
            $job['cli'] = 'php public/runjobs.php --job=' . $id;
        }
        return $job;
    }

    /** URL signée, valable 15 minutes, limitée à cette tâche. */
    public function signedRunUrl(string $id): string
    {
        $expires = time() + self::DISPATCH_TTL_SECONDS;
        return rtrim($this->config->publicBaseUrl(), '/')
            . '/runjobs.php?job=' . rawurlencode($id)
            . '&exp=' . $expires
            . '&sig=' . $this->dispatchProof($id, $expires);
    }

    public function verifyDispatch(string $id, string $signature, int $expires): bool
    {
        if (preg_match('/\A[0-9a-f]{64}\z/', $signature) !== 1) return false;
        if ($expires < time() || $expires > time() + self::DISPATCH_TTL_SECONDS) return false;
        return hash_equals($this->dispatchProof($id, $expires), $signature);
    }

    private function dispatchProof(string $id, int $expires): string
    {
        return hash_hmac('sha256', $id . '|' . $expires, $this->config->appKey());
    }

    private function dispatch(string $id): string
    {
        $before = (string) ($this->jobs->get($id)['heartbeat_at'] ?? '');
        if ($this->launch($id) && $this->confirmStarted($id, $before, 3, 100000)) return 'cli';
        if ($this->launchLoopback($id)) return 'loopback';
        return 'manual';
    }

    /** Vérifie qu'un worker a bien pris la tâche après un déclenchement CLI. */
    private function confirmStarted(string $id, string $before, int $attempts, int $delayMicroseconds): bool
    {
        for ($attempt = 0; $attempt < max(1, $attempts); ++$attempt) {
            usleep(max(1, $delayMicroseconds));
            $current = $this->jobs->get($id);
            if (($current['status'] ?? '') !== 'pending') return true;
            if ((string) ($current['heartbeat_at'] ?? '') !== $before) return true;
        }
        return false;
    }

    private function shouldDispatchPending(): bool
    {
        $marker = $this->config->dataDir() . DIRECTORY_SEPARATOR . 'jobs' . DIRECTORY_SEPARATOR . '.dispatch';
        $now = time();
        if (is_file($marker)) {
            $mtime = @filemtime($marker);
            if ($mtime !== false && $mtime > $now - self::DISPATCH_THROTTLE_SECONDS) return false;
        }
        @touch($marker);
        @chmod($marker, 0600);
        return true;
    }

    private function launch(string $id): bool
    {
        if (!function_exists('proc_open')) return false;
        $script = $this->config->root() . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'runjobs.php';
        $php = rtrim(PHP_BINDIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'php';
        if (!is_executable($php)) {
            $binary = PHP_SAPI === 'cli' ? PHP_BINARY : '';
            if ($binary === '' || !is_executable($binary)) return false;
            $php = $binary;
        }
        $command = [$php, $script, '--job=' . $id];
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

    /**
     * Requête interne non bloquante vers runjobs.php. Le worker appelle
     * ignore_user_abort(true) : un timeout côté client n'interrompt pas la
     * tâche. Un code HTTP d'erreur rapide (401/403/404/5xx) signifie en
     * revanche que le déclenchement a échoué.
     */
    private function launchLoopback(string $id): bool
    {
        if (!function_exists('curl_init')) return false;
        $before = (string) ($this->jobs->get($id)['heartbeat_at'] ?? '');
        $handle = curl_init($this->signedRunUrl($id));
        if ($handle === false) return false;
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 1000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'PHP-Website-Manager internal dispatch',
        ]);
        $result = @curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            // Le client a coupé, mais le worker continue (ignore_user_abort).
            // On vérifie qu'il a bien pris la tâche ; sinon, le lien manuel
            // reste la solution de repli (FPM saturé, boucle locale bloquée).
            for ($attempt = 0; $attempt < 5; ++$attempt) {
                usleep(100000);
                $current = $this->jobs->get($id);
                if (($current['status'] ?? '') !== 'pending') return true;
                if ((string) ($current['heartbeat_at'] ?? '') !== $before) return true;
            }
            return false;
        }
        if ($result === false) return false;
        return $status >= 200 && $status < 300;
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
