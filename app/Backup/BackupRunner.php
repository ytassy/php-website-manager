<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/** Orchestration des tâches de sauvegarde et de leur exécution. */
final class BackupRunner
{
    private const DISPATCH_TTL_SECONDS = 900;
    private const DISPATCH_THROTTLE_SECONDS = 30;
    private const S3_STEP_BYTES = 128 * 1024 * 1024;

    private readonly BackupJobStore $jobs;

    /** @var array<string, array{encryption:bool,upload:bool}> */
    private array $groupPhaseOptions = [];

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
            $this->abortUpload($job);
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
        $pendingPhase = 'build';
        try {
            $hasLocalArchive = $this->hasLocalArchive($job);
            $buildState = is_array($job['build'] ?? null) ? $job['build'] : null;
            $resumingBuild = !$hasLocalArchive && $buildState !== null;
            if (($job['status'] ?? '') === 'failed') {
                // Relance d'un échec local : repartir d'un état propre. Un
                // échec d'envoi S3 conserve l'archive locale déjà publiée.
                if (!$hasLocalArchive) {
                    $job['archive'] = null;
                    $job['s3'] = null;
                    $job['warnings'] = [];
                    $job['upload'] = null;
                }
                $job['finished_at'] = null;
            } elseif (($job['status'] ?? '') === 'interrupted') {
                $job['finished_at'] = null;
            }
            $job['status'] = 'running';
            // Une étape reprend la construction là où elle s'est arrêtée :
            // conserver la phase de l'état sauvegardé évite d'afficher
            // « Préparation » pendant une reprise de collecte ou de
            // vérification (certaines phases ne réémettent pas de progression
            // avant d'avoir terminé).
            $job['phase'] = $hasLocalArchive
                ? 'upload'
                : ($resumingBuild ? $this->buildStatePhase($buildState) : 'preflight');
            $job['started_at'] = $job['started_at'] ?? gmdate('c');
            $job['heartbeat_at'] = gmdate('c');
            $job['error'] = null;
            $this->jobs->write($job);
            $group = $this->backups->group((string) $job['group']);
            if (!$hasLocalArchive && !$resumingBuild) {
                $this->jobs->appendLog($id, 'info', 'Préflight de la sauvegarde.');
                if ($this->freeSpaceLow()) {
                    throw new BackupException('Espace disque insuffisant.');
                }
            }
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
            $deadline = $this->backupDeadline();

            if (!$hasLocalArchive) {
                $builder = new BackupArchiveBuilder($this->config, $this->backups, (string) $job['group'], $group, $id);
                $state = $buildState;
                if ($this->backups->singleStep()) {
                    // Mode single_step : toute l'archive est construite dans
                    // l'exécution en cours, en reprenant l'état éventuellement
                    // laissé par une exécution interrompue.
                    $result = $builder->build($progress, $heartbeat, $state);
                    $this->acceptLocalResult($job, $result);
                    $this->jobs->write($job);
                } else {
                    // Mode étapes : chaque exécution (HTTP ou CLI) ne fait
                    // qu'une étape bornée, puis rend la main et déclenche la
                    // suivante.
                    $step = $builder->step($state, $deadline, $progress, $heartbeat);
                    $job['build'] = $step['state'];
                    $job['phase'] = $step['phase'];
                    $pendingPhase = $step['phase'];
                    $job['progress'] = $step['progress'];
                    $job['heartbeat_at'] = gmdate('c');
                    if ($step['done']) {
                        /** @var array<string, mixed> $result */
                        $result = $step['result'];
                        $this->acceptLocalResult($job, $result);
                    }
                    $this->jobs->write($job);
                    if (!$step['done']) {
                        $this->jobs->appendLog($id, 'info', 'Étape de construction terminée ; reprise planifiée.');
                    }
                }
            }

            if (is_array($job['archive'] ?? null)) {
                $s3 = $this->backups->s3ForGroup((string) $job['group']);
                $s3Enabled = (bool) $s3['enabled'] && is_string($s3['disk'] ?? null);
                if (!$s3Enabled) {
                    $this->finishJob($job, $group, $id);
                    $finished = true;
                } elseif (is_array($job['s3'] ?? null) && (bool) ($job['s3']['ok'] ?? false)) {
                    $this->finishJob($job, $group, $id);
                    $finished = true;
                } else {
                    if (!is_array($job['upload'] ?? null)) {
                        try {
                            $this->initializeUpload($job, $s3, (string) $job['group']);
                            $job['s3'] = null;
                        } catch (\Throwable $error) {
                            $job['s3'] = [
                                'ok' => false,
                                'disk' => (string) ($s3['disk'] ?? ''),
                                'error' => $error->getMessage(),
                                'required' => (bool) $s3['required'],
                            ];
                            $job['upload'] = null;
                            $this->finishJob($job, $group, $id);
                            $finished = true;
                        }
                    }
                    if (!$finished) {
                        $job['phase'] = 'upload';
                        $this->jobs->write($job);
                        $progress('upload', 'Envoi de l’archive vers S3.', $this->uploadProgress($job));
                        if ($this->uploadStep($job, $deadline, $checkCancel)) {
                            $this->finishJob($job, $group, $id);
                            $finished = true;
                        } else {
                            $pendingPhase = 'upload';
                            $this->jobs->appendLog($id, 'info', 'Étape d’envoi S3 terminée ; reprise planifiée.');
                        }
                    }
                }
            }
        } catch (\Throwable $error) {
            if ($builder !== null) {
                try { $builder->discard(); } catch (\Throwable) { /* nettoyage best effort */ }
            }
            $this->abortUpload($job);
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
            if ($builder !== null) {
                try { $builder->discard(); } catch (\Throwable) { /* nettoyage best effort */ }
            }
            $this->abortUpload($job);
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
        $job['phase'] = $pendingPhase;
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
        $this->abortUpload($job);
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
     * Enregistre le résultat local (archive publiée) avant l'envoi S3
     * éventuel.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $result
     */
    private function acceptLocalResult(array &$job, array $result): void
    {
        $job['build'] = null;
        $job['archive'] = $result;
        $job['s3'] = null;
        $job['upload'] = null;
        $job['warnings'] = array_values(array_unique(array_merge(
            is_array($job['warnings'] ?? null) ? $job['warnings'] : [],
            is_array($result['warnings'] ?? null) ? $result['warnings'] : [],
        )));
        $job['progress'] = $this->localDoneProgress($result);
        $job['heartbeat_at'] = gmdate('c');
    }

    /** @param array<string, mixed> $job */
    private function hasLocalArchive(array $job): bool
    {
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        $path = $archive['path'] ?? null;
        return is_string($path) && $path !== '' && is_file($path);
    }

    /**
     * Phase à afficher au démarrage d'une reprise. Si l'état est inconnu
     * (ancienne tâche ou état abîmé), on retombe sur l'attente de reprise.
     *
     * @param array<string, mixed> $state
     */
    private function buildStatePhase(array $state): string
    {
        $phase = (string) ($state['phase'] ?? '');
        return in_array($phase, ['plan', 'collect', 'verify', 'seal', 'encrypt', 'hash', 'publish'], true)
            ? $phase
            : 'build';
    }

    /**
     * @param array<string, mixed> $result
     * @return array{percent:int,bytes_done:int,bytes_total:int,items_done:int,items_total:int}
     */
    private function localDoneProgress(array $result): array
    {
        return [
            'percent' => 90,
            'bytes_done' => (int) ($result['size'] ?? 0),
            'bytes_total' => (int) ($result['size'] ?? 0),
            'items_done' => (int) ($result['files'] ?? 0),
            'items_total' => (int) ($result['files'] ?? 0),
        ];
    }

    /**
     * Termine la tâche : statut final, notifications et rétention.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $group
     */
    private function finishJob(array &$job, array $group, string $id): void
    {
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        $s3 = is_array($job['s3'] ?? null) ? $job['s3'] : null;
        $warnings = is_array($job['warnings'] ?? null) ? $job['warnings'] : [];
        // Un nouvel envoi S3 remplace le diagnostic S3 d'une tentative
        // précédente ; les avertissements de l'archive restent conservés.
        $warnings = array_values(array_filter($warnings, static function ($warning): bool {
            return !is_string($warning) || !str_starts_with($warning, 'S3 : ');
        }));

        $status = (bool) ($archive['complete'] ?? false) ? 'succeeded' : 'partial';
        $s3Failed = $s3 !== null && !($s3['ok'] ?? false);
        if ($s3Failed) {
            $status = (bool) ($s3['required'] ?? false) ? 'failed' : 'partial';
            $warnings[] = 'S3 : ' . (string) ($s3['error'] ?? 'échec');
        }
        $job['status'] = $status;
        $job['phase'] = 'done';
        $job['build'] = null;
        $job['upload'] = null;
        $job['error'] = $status === 'failed'
            ? 'S3 : ' . (string) ($s3['error'] ?? 'échec')
            : null;
        $job['progress'] = [
            'percent' => 100,
            'bytes_done' => (int) ($archive['size'] ?? 0),
            'bytes_total' => (int) ($archive['size'] ?? 0),
            'items_done' => (int) ($archive['files'] ?? 0),
            'items_total' => (int) ($archive['files'] ?? 0),
        ];
        $job['finished_at'] = gmdate('c');
        $job['heartbeat_at'] = gmdate('c');
        $job['warnings'] = array_values(array_unique(array_merge(
            $warnings,
            is_array($archive['warnings'] ?? null) ? $archive['warnings'] : [],
        )));
        $job = $this->notify($group, $job);
        $this->jobs->write($job);
        $this->jobs->appendLog($id, 'info', 'Sauvegarde terminée : ' . (string) ($archive['archive'] ?? ''), ['size' => $archive['size'] ?? 0]);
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
        $phaseOptions = $this->phaseOptions($job);
        unset($job['token_hash'], $job['build'], $job['upload']);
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
        return (new BackupProgress())->attach($job, $phaseOptions);
    }

    /**
     * Détermine les phases applicables au groupe. Les indicateurs propres à
     * la tâche (archive chiffrée, envoi commencé) prennent le relais si la
     * configuration du groupe n'est plus lisible.
     *
     * @param array<string, mixed> $job
     * @return array{encryption:bool,upload:bool}
     */
    private function phaseOptions(array $job): array
    {
        $groupId = (string) ($job['group'] ?? '');
        $phase = (string) ($job['phase'] ?? '');
        $status = (string) ($job['status'] ?? '');
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        // Pour une tâche terminée, l'archive fait foi : la configuration du
        // groupe a pu changer depuis son exécution.
        $encryption = array_key_exists('encrypted', $archive)
            ? (bool) $archive['encrypted']
            : $phase === 'encrypt';
        $upload = is_array($job['upload'] ?? null)
            || is_array($job['s3'] ?? null)
            || $phase === 'upload';
        $terminal = in_array($status, ['succeeded', 'partial', 'failed', 'cancelled'], true);
        if ($groupId === '' || $terminal) {
            return ['encryption' => $encryption, 'upload' => $upload];
        }
        $options = $this->groupPhaseOptions[$groupId] ?? null;
        if ($options === null) {
            $options = ['encryption' => false, 'upload' => false];
            try {
                $options['encryption'] = (bool) $this->backups->encryptionForGroup($groupId)['enabled'];
            } catch (\Throwable) {
                // Groupe incomplet : on se rabat sur les indices de la tâche.
            }
            try {
                $options['upload'] = (bool) $this->backups->s3ForGroup($groupId)['enabled'];
            } catch (\Throwable) {
                // Idem.
            }
            $this->groupPhaseOptions[$groupId] = $options;
        }
        return [
            'encryption' => $encryption || $options['encryption'],
            'upload' => $upload || $options['upload'],
        ];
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

    /**
     * Prépare l'envoi S3 sans effectuer de requête réseau.
     *
     * @param array<string, mixed> $job
     * @param array<string, mixed> $s3
     */
    private function initializeUpload(array &$job, array $s3, string $groupId): void
    {
        $diskId = (string) ($s3['disk'] ?? '');
        $disk = $this->backups->s3Disk($diskId);
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        $name = (string) ($archive['archive'] ?? '');
        $path = (string) ($archive['path'] ?? '');
        $size = (int) ($archive['size'] ?? 0);
        if ($name === '' || $path === '' || !is_file($path)) {
            throw new BackupException('Archive locale introuvable pour S3.');
        }
        if ($size <= 0) {
            throw new BackupException('Taille de l’archive locale invalide pour S3.');
        }

        $relative = trim(rtrim((string) ($s3['prefix'] ?? ''), '/') . '/' . $name, '/');
        $base = trim((string) ($disk['base_prefix'] ?? ''), '/');
        $key = $base === '' ? $relative : $base . '/' . $relative;
        $metadata = [
            'sha256' => (string) ($archive['sha256'] ?? ''),
            'format-version' => '1',
            'key-id' => (string) ($archive['key_id'] ?? ''),
            'group' => $groupId,
            'created-at' => gmdate('c'),
        ];
        $threshold = (int) ($disk['multipart_threshold'] ?? 67108864);
        $multipart = $size >= max(5 * 1024 * 1024, $threshold);

        $job['upload'] = [
            'disk' => $diskId,
            'key' => $key,
            'size' => $size,
            'mode' => $multipart ? 'multipart' : 'single',
            'part_size' => $multipart ? self::s3PartSize($size) : 0,
            'parts' => [],
            'next_part' => 1,
            'bytes_done' => 0,
            'upload_id' => null,
            'metadata' => $metadata,
            'required' => (bool) ($s3['required'] ?? false),
        ];
    }

    private static function s3PartSize(int $size): int
    {
        $minimum = 16 * 1024 * 1024;
        $maximum = 5 * 1024 * 1024 * 1024;
        $part = max($minimum, (int) ceil($size / 9000));
        $part = (int) ceil($part / (1024 * 1024)) * (1024 * 1024);
        if ($part > $maximum) {
            throw new BackupException('Archive trop volumineuse pour un envoi S3 multipart.');
        }
        return $part;
    }

    /**
     * @param array<string, mixed> $job
     * @return array{percent:int,bytes_done:int,bytes_total:int,items_done:int,items_total:int}
     */
    private function uploadProgress(array $job): array
    {
        $upload = is_array($job['upload'] ?? null) ? $job['upload'] : [];
        $size = (int) ($upload['size'] ?? 0);
        $done = (int) ($upload['bytes_done'] ?? 0);
        $fraction = $size > 0 ? min(1, $done / $size) : 0.0;
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        $files = (int) ($archive['files'] ?? 0);
        return [
            'percent' => 90 + (int) round(9 * $fraction),
            'bytes_done' => $done,
            'bytes_total' => $size,
            'items_done' => $files,
            'items_total' => $files,
        ];
    }

    /**
     * Effectue une étape bornée d'envoi S3.
     *
     * @param array<string, mixed> $job
     * @return bool true quand l'envoi est terminé (succès ou échec enregistré)
     */
    private function uploadStep(array &$job, ?float $deadline, callable $checkCancel): bool
    {
        $upload = is_array($job['upload'] ?? null) ? $job['upload'] : null;
        if ($upload === null) {
            return true;
        }
        $archive = is_array($job['archive'] ?? null) ? $job['archive'] : [];
        $path = (string) ($archive['path'] ?? '');
        if ($path === '' || !is_file($path)) {
            $this->failUpload($job, new BackupException('Archive locale introuvable pour S3.'));
            return true;
        }

        $storage = new S3Storage($this->backups->s3Disk((string) $upload['disk']));
        try {
            if (($upload['mode'] ?? 'multipart') === 'single') {
                $checkCancel();
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
                $uploaded = $storage->putArchive($path, (string) $upload['key'], $upload['metadata']);
                if (!$storage->verify($uploaded['key'], (int) $upload['size'], [
                    'sha256' => (string) ($upload['metadata']['sha256'] ?? ''),
                    'group' => (string) ($upload['metadata']['group'] ?? ''),
                ])) {
                    throw new BackupException('Vérification HeadObject S3 échouée.');
                }
                $sidecar = $storage->uploadSidecar($path . '.meta.json', $uploaded['key'], $upload['metadata']);
                $job['s3'] = [
                    'ok' => true,
                    'disk' => $upload['disk'],
                    'key' => $uploaded['key'],
                    'sidecar' => $sidecar,
                    'required' => (bool) ($upload['required'] ?? false),
                    'size' => $uploaded['size'],
                ];
                $job['upload'] = null;
                return true;
            }

            $size = (int) $upload['size'];
            $partSize = max(1, (int) $upload['part_size']);
            $totalParts = (int) ceil($size / $partSize);
            $stepLimit = min($this->backups->bytesPerStep(), self::S3_STEP_BYTES);
            if ($deadline !== null && microtime(true) >= $deadline) {
                return false;
            }
            if (empty($upload['upload_id'])) {
                $upload['upload_id'] = $storage->beginMultipartUpload((string) $upload['key'], $upload['metadata']);
                $job['upload'] = $upload;
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->write($job);
            }
            $uploadId = (string) $upload['upload_id'];
            $stepBytes = 0;
            while ((int) $upload['next_part'] <= $totalParts) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    break;
                }
                if ($stepBytes >= $stepLimit) {
                    break;
                }
                $checkCancel();
                $partNumber = (int) $upload['next_part'];
                $offset = ($partNumber - 1) * $partSize;
                $length = min($partSize, $size - $offset);
                $handle = @fopen($path, 'rb');
                if ($handle === false) {
                    throw new BackupException('Archive locale illisible pour S3.');
                }
                try {
                    if (fseek($handle, $offset) !== 0) {
                        throw new BackupException('Lecture de l’archive locale pour S3 impossible.');
                    }
                    $body = self::readExact($handle, $length);
                    if (strlen($body) !== $length) {
                        throw new BackupException('Lecture incomplète de l’archive locale pour S3.');
                    }
                } finally {
                    fclose($handle);
                }
                $etag = $storage->uploadPart((string) $upload['key'], $uploadId, $partNumber, $body);
                $upload['parts'][] = ['PartNumber' => $partNumber, 'ETag' => $etag];
                $upload['next_part'] = $partNumber + 1;
                $upload['bytes_done'] = (int) $upload['bytes_done'] + $length;
                $stepBytes += $length;
                $job['upload'] = $upload;
                $job['progress'] = $this->uploadProgress($job);
                $job['heartbeat_at'] = gmdate('c');
                $this->jobs->write($job);
                $checkCancel();
            }

            $job['upload'] = $upload;
            if ((int) $upload['next_part'] > $totalParts) {
                if ($deadline !== null && microtime(true) >= $deadline) {
                    return false;
                }
                $storage->completeMultipartUpload((string) $upload['key'], $uploadId, $upload['parts']);
                if (!$storage->verify((string) $upload['key'], $size, [
                    'sha256' => (string) ($upload['metadata']['sha256'] ?? ''),
                    'group' => (string) ($upload['metadata']['group'] ?? ''),
                ])) {
                    throw new BackupException('Vérification HeadObject S3 échouée.');
                }
                $sidecar = $storage->uploadSidecar($path . '.meta.json', (string) $upload['key'], $upload['metadata']);
                $job['s3'] = [
                    'ok' => true,
                    'disk' => $upload['disk'],
                    'key' => $upload['key'],
                    'sidecar' => $sidecar,
                    'required' => (bool) ($upload['required'] ?? false),
                    'size' => $size,
                ];
                $job['upload'] = null;
                return true;
            }
            $job['progress'] = $this->uploadProgress($job);
            return false;
        } catch (BackupCancelledException $error) {
            throw $error;
        } catch (\Throwable $error) {
            $this->failUpload($job, $error);
            return true;
        }
    }

    /** @param array<string, mixed> $job */
    private function failUpload(array &$job, \Throwable $error): void
    {
        $upload = is_array($job['upload'] ?? null) ? $job['upload'] : [];
        $disk = (string) ($upload['disk'] ?? '');
        $required = (bool) ($upload['required'] ?? false);
        $this->abortUpload($job);
        $job['s3'] = [
            'ok' => false,
            'disk' => $disk,
            'error' => $error->getMessage(),
            'required' => $required,
        ];
    }

    /** @param array<string, mixed> $job */
    private function abortUpload(array &$job): void
    {
        $upload = is_array($job['upload'] ?? null) ? $job['upload'] : null;
        if ($upload === null) {
            return;
        }
        $uploadId = is_string($upload['upload_id'] ?? null) ? $upload['upload_id'] : '';
        if ($uploadId !== '') {
            try {
                $storage = new S3Storage($this->backups->s3Disk((string) $upload['disk']));
                $storage->abortMultipartUpload((string) $upload['key'], $uploadId);
            } catch (\Throwable) {
                // L'abandon est un nettoyage best effort.
            }
        }
        $job['upload'] = null;
    }

    /** @param resource $handle */
    private static function readExact($handle, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && !feof($handle)) {
            $part = fread($handle, $length - strlen($buffer));
            if ($part === false) {
                throw new BackupException('Lecture de l’archive locale impossible.');
            }
            if ($part === '') {
                break;
            }
            $buffer .= $part;
        }
        return $buffer;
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
