<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/**
 * Orchestrateur de la restauration locale progressive.
 *
 * Les responsabilités concrètes sont réparties entre les classes dédiées :
 * vérification d'archive, validation de portée, fichiers, base de données,
 * progression et persistance des sessions.
 */
final class RestoreService
{
    private readonly RestoreSessionStore $sessions;
    private readonly RestoreTargets $targets;
    private readonly RestoreArchive $archive;
    private readonly RestoreProgress $progress;
    private readonly RestoreScope $scope;
    private readonly RestoreFiles $files;
    private readonly RestoreDatabase $database;

    public function __construct(
        Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $this->sessions = new RestoreSessionStore($config);
        $this->targets = new RestoreTargets($config, $backups);
        $this->archive = new RestoreArchive($config, $backups, $this->targets);
        $this->progress = new RestoreProgress();
        $this->scope = new RestoreScope($this->archive, $this->targets);
        $this->files = new RestoreFiles($config, $this->archive, $this->targets);
        $this->database = new RestoreDatabase($config, $this->archive, $this->targets, $this->sessions);
    }

    /** @return array<string, mixed> */
    public function inspect(string $archiveName): array
    {
        return $this->archive->inspect($archiveName);
    }

    /** @param array<string, mixed> $options
     *  @return array<string, mixed>
     */
    public function start(array $options, string $userId): array
    {
        $group = (string) ($options['group'] ?? '');
        $archiveName = (string) ($options['archive'] ?? '');
        $this->backups->group($group);
        $archive = $this->archive->verify($archiveName, $group, (bool) ($options['allow_partial'] ?? false));
        $scope = is_array($options['scope'] ?? null) ? $options['scope'] : [];
        $filesInput = $scope['files'] ?? null;
        $databaseInput = $scope['database'] ?? null;
        if (!is_array($filesInput) && !is_array($databaseInput)) throw new BackupException('Aucune portée de restauration sélectionnée.');
        $files = is_array($filesInput)
            ? $this->scope->prepareFiles(
                $filesInput,
                $archive,
                $group,
                (bool) ($options['confirm_target'] ?? false),
                (bool) ($options['confirm_mirror'] ?? false),
            )
            : null;
        $database = is_array($databaseInput)
            ? $this->scope->prepareDatabase(
                $databaseInput,
                $archive,
                $group,
                (bool) ($options['confirm_database_mirror'] ?? false),
            )
            : null;
        $filesOnlyAlternate = $files !== null && $database === null;
        if ($filesOnlyAlternate) {
            foreach ($files['sources'] as $entry) {
                if (($entry['mode'] ?? 'overwrite') !== 'alternate') {
                    $filesOnlyAlternate = false;
                    break;
                }
            }
        }
        $this->assertNoActiveConflict($group, $files, $database);
        if ($this->backups->requireSafetyBackup($group)
            && !(bool) ($options['skip_safety'] ?? false)
            && !$filesOnlyAlternate
            && !$this->archive->hasSafetyBackup($group, $archiveName)) {
            throw new BackupException('SAFETY_BACKUP_REQUIRED');
        }
        $id = $this->uuid();
        $tasks = $this->progress->buildTasks($archive['manifest'], $files, $database);
        if ((bool) $archive['encrypted']) {
            array_unshift($tasks, [
                'id' => 'decrypt',
                'kind' => 'decrypt',
                'source_id' => '',
                'label' => 'Déchiffrement de l’archive',
            ]);
        }
        $session = [
            'schema' => 1, 'id' => $id, 'user_id' => $userId, 'group' => $group,
            'created_at' => gmdate('c'), 'updated_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + 86400), 'archive' => [
                'name' => $archiveName, 'sha256' => $archive['sha256'], 'size' => $archive['size'],
                'key_id' => $archive['key_id'], 'encrypted' => $archive['encrypted'], 'manifest' => $archive['manifest'],
                'inner_size' => $archive['inner_size'],
            ],
            'scope' => array_filter(['files' => $files, 'database' => $database]), 'phase' => 'prepared',
            'progress' => [
                'files_done' => 0, 'files_total' => 0,
                'tables_done' => 0, 'tables_total' => 0,
                'rows_done' => 0, 'rows_total' => 0,
                'objects_done' => 0, 'objects_total' => 0,
            ],
            'tasks' => $tasks,
            'decrypt' => (bool) $archive['encrypted']
                ? ['offset' => 0, 'size' => (int) $archive['inner_size'], 'done' => false]
                : null,
            'zip_cursor' => 0, 'files_index' => 0, 'removed' => 0, 'error' => null, 'warnings' => [],
            'workdir' => $this->sessions->workdir($id),
        ];
        $this->sessions->save($session);
        return $this->publicSession($session);
    }

    /** @return array<string, mixed> */
    public function step(string $id): array
    {
        $session = $this->sessions->load($id);
        if (in_array($session['phase'], ['done', 'failed', 'cancelled'], true)) return $this->publicSession($session);
        $handle = @fopen($this->sessions->lockPath($id), 'c');
        if ($handle !== false) {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); throw new BackupException('Restauration déjà en cours.'); }
        }
        try {
            if (in_array($session['phase'], ['files', 'database'], true)
                && !$this->archive->innerArchiveReady($session)) {
                $session['phase'] = 'decrypt';
            }
            if ($session['phase'] === 'prepared') {
                if ((bool) ($session['archive']['encrypted'] ?? false)
                    && !$this->archive->innerArchiveReady($session)) {
                    $session['phase'] = 'decrypt';
                } elseif (isset($session['scope']['files'])) {
                    $session['phase'] = 'files';
                } elseif (isset($session['scope']['database'])) {
                    $session['phase'] = 'database';
                } else {
                    $session['phase'] = 'done';
                }
            }
            if ($session['phase'] === 'decrypt') {
                if (!$this->archive->innerArchiveReady($session)) {
                    if (!$this->archive->decryptStep($session)) {
                        $session['updated_at'] = gmdate('c');
                        $this->sessions->save($session);
                        return $this->publicSession($session);
                    }
                }
                $session['phase'] = isset($session['scope']['files'])
                    ? 'files'
                    : (isset($session['scope']['database']) ? 'database' : 'done');
                $session['updated_at'] = gmdate('c');
                $this->sessions->save($session);
                return $this->publicSession($session);
            }
            if (!isset($session['scope']['files']) && $session['phase'] === 'files') {
                $session['phase'] = isset($session['scope']['database']) ? 'database' : 'done';
            }
            if (!isset($session['scope']['database']) && $session['phase'] === 'database') {
                $session['phase'] = 'done';
            }
            if ($session['phase'] === 'files') {
                $this->files->step($session);
            } elseif ($session['phase'] === 'database') {
                $this->database->step($session);
            } elseif ($session['phase'] !== 'done') {
                $session['phase'] = 'done';
            }
            $session['updated_at'] = gmdate('c');
            $this->sessions->save($session);
            return $this->publicSession($session);
        } catch (\Throwable $error) {
            $session['phase'] = 'failed';
            $session['error'] = $error->getMessage();
            $session['updated_at'] = gmdate('c');
            $this->sessions->save($session);
            return $this->publicSession($session);
        } finally {
            if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
        }
    }

    /** @return array<string, mixed> */
    public function cancel(string $id): array
    {
        $session = $this->sessions->load($id);
        if (in_array($session['phase'], ['done'], true)) return $this->publicSession($session);
        $session['phase'] = 'cancelled';
        $session['updated_at'] = gmdate('c');
        $this->sessions->save($session);
        return $this->publicSession($session);
    }

    /** @return list<array<string, mixed>> */
    public function list(int $limit = 30): array
    {
        $items = [];
        foreach ($this->sessions->all() as $session) {
            try {
                $items[] = $this->publicSession($session);
            } catch (\Throwable) {
                // Session illisible : ignorée, comme les fichiers JSON invalides.
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        return array_slice($items, 0, $limit);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return $this->publicSession($this->sessions->load($id));
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function publicSession(array $session): array
    {
        $session = $this->progress->attach($session);
        unset($session['workdir']);
        if (isset($session['archive']['manifest'])) unset($session['archive']['manifest']);
        if (isset($session['decrypt']) && is_array($session['decrypt'])) {
            unset($session['decrypt']['crc'], $session['decrypt']['hmac']);
        }
        return $session;
    }

    /**
     * Refuse une deuxième restauration active sur une même cible. Deux
     * dossiers « alternate » travaillent dans des répertoires distincts et ne
     * sont donc pas considérés comme une cible commune.
     *
     * @param array<string, mixed>|null $files
     * @param array<string, mixed>|null $database
     */
    private function assertNoActiveConflict(string $group, ?array $files, ?array $database): void
    {
        $targets = $this->targetKeys($group, $files, $database);
        if ($targets === []) return;
        foreach ($this->sessions->all() as $existing) {
            $phase = (string) ($existing['phase'] ?? '');
            if (!in_array($phase, ['prepared', 'decrypt', 'files', 'database'], true)) continue;
            $expiresAt = strtotime((string) ($existing['expires_at'] ?? ''));
            if ($expiresAt !== false && $expiresAt <= time()) continue;
            $scope = is_array($existing['scope'] ?? null) ? $existing['scope'] : [];
            $existingTargets = $this->targetKeys(
                (string) ($existing['group'] ?? ''),
                is_array($scope['files'] ?? null) ? $scope['files'] : null,
                is_array($scope['database'] ?? null) ? $scope['database'] : null,
            );
            if (array_intersect($targets, $existingTargets) !== []) {
                throw new BackupException('Une restauration est déjà en cours sur l’une des cibles sélectionnées.');
            }
        }
    }

    /**
     * @param array<string, mixed>|null $files
     * @param array<string, mixed>|null $database
     * @return list<string>
     */
    private function targetKeys(string $group, ?array $files, ?array $database): array
    {
        $keys = [];
        foreach (($files['sources'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            if ((string) ($entry['mode'] ?? 'overwrite') === 'alternate') continue;
            $target = trim((string) ($entry['target_path'] ?? ''));
            if ($target !== '') {
                $keys[] = 'files:' . $this->targets->normalizeTargetPath($target);
                continue;
            }
            $sourceId = (string) ($entry['source_id'] ?? '');
            if ($sourceId !== '') $keys[] = 'files:' . $group . ':' . $sourceId;
        }
        foreach (($database['sources'] ?? []) as $entry) {
            if (!is_array($entry)) continue;
            $sourceId = (string) ($entry['source_id'] ?? '');
            if ($sourceId === '') continue;
            try {
                $source = $this->targets->databaseSourceConfig($group, $sourceId);
                $keys[] = 'database:'
                    . strtolower(trim((string) ($source['host'] ?? '127.0.0.1')))
                    . ':' . (int) ($source['port'] ?? 3306)
                    . '/' . (string) ($source['database'] ?? '');
            } catch (\Throwable) {
                $keys[] = 'database:' . $group . ':' . $sourceId;
            }
        }
        return array_values(array_unique($keys));
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
