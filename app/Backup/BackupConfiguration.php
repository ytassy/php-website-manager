<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/** Groupes, sources et secrets de sauvegarde issus de Configuration.php. */
final class BackupConfiguration
{
    /** @var array<string, mixed> */
    private array $backups;

    public function __construct(private readonly Configuration $config)
    {
        $all = $config->all();
        $this->backups = is_array($all['backups'] ?? null) ? $all['backups'] : [];
    }

    /** @return list<array<string, mixed>> */
    public function groupsForUi(): array
    {
        $groups = [];
        foreach ($this->groups() as $id => $group) {
            $groups[] = [
                'id' => $id,
                'label' => (string) ($group['label'] ?? $id),
                'enabled' => (bool) ($group['enabled'] ?? true),
                'sources' => array_map(static fn (array $source): array => [
                    'id' => (string) ($source['id'] ?? ''),
                    'label' => (string) ($source['label'] ?? $source['id'] ?? ''),
                    'type' => (string) ($source['type'] ?? ''),
                ], $this->sources($group)),
                'encrypted' => $this->keyForGroup($id) !== null,
                'retention_days' => $this->retentionDays(),
                's3' => $this->s3ForGroup($id),
                'notifications' => $this->notificationsForGroup($id),
            ];
        }
        return $groups;
    }

    /** @return array<string, array<string, mixed>> */
    public function groups(bool $onlyEnabled = false): array
    {
        $raw = $this->backups['groups'] ?? [];
        if (!is_array($raw) || array_is_list($raw)) {
            throw new BackupException('backups.groups doit être un objet.');
        }
        $groups = [];
        foreach ($raw as $id => $group) {
            if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,39}\z/', $id) !== 1) {
                throw new BackupException('Identifiant de groupe invalide.');
            }
            if (!is_array($group) || array_is_list($group)) {
                throw new BackupException('Groupe invalide : ' . $id . '.');
            }
            $enabled = $group['enabled'] ?? true;
            if (!is_bool($enabled)) {
                throw new BackupException('enabled doit être un booléen pour ' . $id . '.');
            }
            if ($onlyEnabled && !$enabled) {
                continue;
            }
            if (trim((string) ($group['label'] ?? '')) === '') {
                throw new BackupException('Libellé manquant pour le groupe ' . $id . '.');
            }
            if ($this->sources($group) === []) {
                throw new BackupException('Aucune source déclarée pour le groupe ' . $id . '.');
            }
            $groups[$id] = $group;
        }
        return $groups;
    }

    /** @return array<string, mixed> */
    public function group(string $id): array
    {
        $groups = $this->groups();
        if (!isset($groups[$id])) {
            throw new BackupException('Groupe inconnu : ' . $id . '.');
        }
        return $groups[$id];
    }

    /** @param array<string, mixed> $group
     *  @return list<array<string, mixed>>
     */
    public function sources(array $group): array
    {
        $sources = $group['sources'] ?? [];
        if (!is_array($sources) || !array_is_list($sources)) {
            throw new BackupException('sources doit être une liste.');
        }
        $ids = [];
        $archivePaths = [];
        $targetPaths = [];
        $databaseTargets = [];
        foreach ($sources as $source) {
            if (!is_array($source) || array_is_list($source)) {
                throw new BackupException('Source invalide.');
            }
            $id = $source['id'] ?? '';
            $type = $source['type'] ?? '';
            if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9_-]{0,39}\z/', $id) !== 1 || isset($ids[$id])) {
                throw new BackupException('Identifiant de source invalide ou dupliqué.');
            }
            if (!in_array($type, ['dir', 'database', 'imap', 'google_drive', 'google_search_console'], true)) {
                throw new BackupException('Type de source inconnu : ' . (string) $type . '.');
            }
            // Un groupe peut déclarer plusieurs dossiers et plusieurs bases.
            // La restauration retrouve chaque cible par l'identifiant de la
            // source ; il faut donc qu'aucune cible ne soit restaurée deux
            // fois, ni que deux dossiers se recouvrent.
            if ($type === 'dir') {
                $targetPath = (string) ($source['path'] ?? '');
                if ($targetPath !== '') {
                    $normalized = self::normalizeTargetPath($targetPath);
                    foreach ($targetPaths as $otherId => $otherPath) {
                        if ($normalized === $otherPath
                            || str_starts_with($normalized . DIRECTORY_SEPARATOR, $otherPath . DIRECTORY_SEPARATOR)
                            || str_starts_with($otherPath . DIRECTORY_SEPARATOR, $normalized . DIRECTORY_SEPARATOR)) {
                            throw new BackupException(sprintf(
                                'Les sources « %s » et « %s » ciblent des dossiers qui se recouvrent (« %s » et « %s »).',
                                $otherId,
                                (string) $id,
                                $otherPath,
                                $normalized,
                            ));
                        }
                    }
                    $targetPaths[(string) $id] = $normalized;
                }
            } elseif ($type === 'database') {
                $database = (string) ($source['database'] ?? '');
                if ($database !== '') {
                    $targetKey = strtolower(trim((string) ($source['host'] ?? '127.0.0.1')))
                        . ':' . (int) ($source['port'] ?? 3306)
                        . '/' . $database;
                    if (isset($databaseTargets[$targetKey])) {
                        throw new BackupException(sprintf(
                            'Les sources « %s » et « %s » ciblent la même base de données (%s).',
                            $databaseTargets[$targetKey],
                            (string) $id,
                            $targetKey,
                        ));
                    }
                    $databaseTargets[$targetKey] = (string) $id;
                }
            }
            $archivePath = $source['archive_path'] ?? '';
            self::assertRelativeArchivePath($archivePath);
            // Deux sources ne doivent jamais produire les mêmes entrées ZIP :
            // le builder ignore silencieusement une entrée déjà présente.
            foreach ($archivePaths as $otherId => $otherPath) {
                if ($archivePath === $otherPath
                    || str_starts_with($archivePath . '/', $otherPath . '/')
                    || str_starts_with($otherPath . '/', $archivePath . '/')) {
                    throw new BackupException(sprintf(
                        'Les sources « %s » et « %s » produisent des entrées ZIP en collision (« %s » et « %s »).',
                        $otherId,
                        (string) $id,
                        $otherPath,
                        $archivePath,
                    ));
                }
            }
            $archivePaths[$id] = $archivePath;
            $ids[$id] = true;
        }
        return $sources;
    }

    /** @return array{enabled: bool, password: ?string, key_id: ?string} */
    public function encryptionForGroup(string $groupId): array
    {
        $encryption = $this->backups['encryption'] ?? [];
        $enabled = (bool) ($encryption['enabled'] ?? false);
        if (!$enabled) {
            return ['enabled' => false, 'password' => null, 'key_id' => null];
        }
        $group = $this->group($groupId);
        $keyId = $group['encryption_key'] ?? null;
        if (!is_string($keyId) || $keyId === '') {
            throw new BackupException('Aucune clé de chiffrement pour le groupe ' . $groupId . '.');
        }
        $keys = $encryption['keys'] ?? [];
        if (!is_array($keys) || !isset($keys[$keyId]) || !is_array($keys[$keyId])) {
            throw new BackupException('Clé de chiffrement inconnue : ' . $keyId . '.');
        }
        $password = $keys[$keyId]['password'] ?? null;
        if (!is_string($password) || strlen($password) < 16) {
            throw new BackupException('La clé de chiffrement ' . $keyId . ' est invalide (16 caractères minimum).');
        }
        return ['enabled' => true, 'password' => $password, 'key_id' => $keyId];
    }

    public function encryptionKeyById(string $keyId): string
    {
        $encryption = $this->backups['encryption'] ?? [];
        $keys = is_array($encryption['keys'] ?? null) ? $encryption['keys'] : [];
        $key = $keys[$keyId] ?? null;
        if (!is_array($key) || !is_string($key['password'] ?? null) || $key['password'] === '') {
            throw new BackupException('Clé d’archive introuvable : ' . $keyId . '.');
        }
        return $key['password'];
    }

    public function keyForGroup(string $groupId): ?string
    {
        try {
            return $this->encryptionForGroup($groupId)['key_id'];
        } catch (BackupException) {
            return null;
        }
    }

    public function integrityKey(): string
    {
        $key = $this->backups['integrity_key'] ?? null;
        if (!is_string($key) || strlen($key) < 16) {
            throw new BackupException('backups.integrity_key est manquante ou trop courte.');
        }
        return $key;
    }

    /** @return array{enabled:bool,disk:?string,prefix:?string,required:bool} */
    public function s3ForGroup(string $groupId): array
    {
        $group = $this->group($groupId);
        $s3 = $group['s3'] ?? [];
        if (!is_array($s3)) $s3 = [];
        return [
            'enabled' => (bool) ($s3['enabled'] ?? false),
            'disk' => is_string($s3['disk'] ?? null) ? $s3['disk'] : null,
            'prefix' => is_string($s3['prefix'] ?? null) ? $s3['prefix'] : '',
            'required' => (bool) ($s3['required'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    public function s3Disk(string $id): array
    {
        $all = $this->config->all();
        $s3 = is_array($all['s3'] ?? null) ? $all['s3'] : [];
        $disks = is_array($s3['disks'] ?? null) ? $s3['disks'] : [];
        $disk = $disks[$id] ?? null;
        if (!is_array($disk) || array_is_list($disk)) throw new BackupException('Disque S3 inconnu : ' . $id . '.');
        foreach (['bucket', 'endpoint', 'region', 'access_key', 'secret_key'] as $required) {
            if (!is_string($disk[$required] ?? null) || $disk[$required] === '') {
                throw new BackupException('Configuration S3 incomplète : ' . $required . ' (' . $id . ').');
            }
        }
        return $disk;
    }

    /** @return list<array<string, mixed>> */
    public function s3DisksForUi(): array
    {
        $all = $this->config->all();
        $s3 = is_array($all['s3'] ?? null) ? $all['s3'] : [];
        $disks = is_array($s3['disks'] ?? null) ? $s3['disks'] : [];
        $result = [];
        foreach ($disks as $id => $disk) {
            if (!is_string($id) || !is_array($disk)) continue;
            $result[] = [
                'id' => $id,
                'endpoint' => (string) ($disk['endpoint'] ?? ''),
                'bucket' => (string) ($disk['bucket'] ?? ''),
                'prefix' => (string) ($disk['base_prefix'] ?? ''),
                'path_style' => (bool) ($disk['path_style'] ?? false),
                'configured' => is_string($disk['access_key'] ?? null) && $disk['access_key'] !== '',
            ];
        }
        return $result;
    }

    /** @return array<string, array<string, mixed>> */
    public function notificationChannels(): array
    {
        $all = $this->config->all();
        $notifications = is_array($all['notifications'] ?? null) ? $all['notifications'] : [];
        $channels = [];
        foreach (['telegram', 'discord', 'slack'] as $name) {
            $channel = $notifications[$name] ?? [];
            $channels[$name] = is_array($channel) ? $channel : [];
        }
        return $channels;
    }

    /** @return array<string, bool> */
    public function notificationsForGroup(string $groupId): array
    {
        $group = $this->group($groupId);
        $flags = is_array($group['notifications'] ?? null) ? $group['notifications'] : [];
        return [
            'telegram' => (bool) ($flags['telegram'] ?? false),
            'discord' => (bool) ($flags['discord'] ?? false),
            'slack' => (bool) ($flags['slack'] ?? false),
        ];
    }

    public function definerPolicy(): string
    {
        $value = $this->backups['definer_policy'] ?? 'strip';
        return in_array($value, ['strip', 'current_user', 'preserve'], true) ? $value : 'strip';
    }

    /**
     * La sauvegarde de sécurité avant restauration est activée par défaut.
     * Seule une valeur booléenne false la désactive explicitement.
     */
    public function requireSafetyBackup(string $groupId): bool
    {
        $group = $this->group($groupId);
        $restore = $group['restore'] ?? [];
        $value = is_array($restore) ? ($restore['require_safety_backup'] ?? true) : true;
        return is_bool($value) ? $value : true;
    }

    public function s3RetentionDays(): int
    {
        $retention = $this->backups['retention'] ?? [];
        $days = is_array($retention) ? ($retention['s3_days'] ?? 90) : 90;
        return is_int($days) && $days >= 0 ? $days : 90;
    }

    public function retentionDays(): int
    {
        $retention = $this->backups['retention'] ?? [];
        $days = is_array($retention) ? ($retention['local_days'] ?? 31) : 31;
        return is_int($days) && $days >= 0 ? $days : 31;
    }

    public function jobRetentionDays(): int
    {
        $retention = $this->backups['job_retention'] ?? [];
        $days = is_array($retention) ? ($retention['days'] ?? 7) : 7;
        return is_int($days) && $days >= 0 ? $days : 7;
    }

    public function jobRetentionMaxJobs(): int
    {
        $retention = $this->backups['job_retention'] ?? [];
        $jobs = is_array($retention) ? ($retention['max_jobs'] ?? 200) : 200;
        return is_int($jobs) && $jobs >= 0 ? $jobs : 200;
    }

    public function jobLogMaxBytes(): int
    {
        $retention = $this->backups['job_retention'] ?? [];
        $bytes = is_array($retention) ? ($retention['max_log_bytes'] ?? 1048576) : 1048576;
        return is_int($bytes) && $bytes >= 0 ? $bytes : 1048576;
    }

    public function tmpMinFreeBytes(): int
    {
        return $this->intOption('tmp_min_free_bytes', 0, 0, PHP_INT_MAX);
    }

    /** Construit toute l'archive dans la requête en cours (pas de découpage). */
    public function singleStep(): bool
    {
        $value = $this->backups['single_step'] ?? false;
        return is_bool($value) ? $value : false;
    }

    /** Durée de travail visée par requête HTTP pour construire une archive. */
    public function stepSeconds(): int
    {
        return $this->intOption('step_seconds', 50, 1, 300);
    }

    /** Marge conservée sous max_execution_time. */
    public function timeMarginSeconds(): int
    {
        return $this->intOption('time_margin_seconds', 20, 0, 120);
    }

    /** Nombre de fichiers ajoutés avant de rendre la main. */
    public function filesPerStep(): int
    {
        return $this->intOption('files_per_step', 20000, 10, 200000);
    }

    /** Volume ajouté avant de rendre la main. */
    public function bytesPerStep(): int
    {
        return $this->intOption('bytes_per_step', 1073741824, 1048576, 17179869184);
    }

    /**
     * Réglages de la vérification de fin de sauvegarde.
     *
     * Le contrôle rapide est toujours actif. `strict` active en plus la
     * relecture des sources locales :
     *  - `recent_files` : `ignore` (défaut) tolère les fichiers modifiés après
     *    le début de la sauvegarde, `require` exige leur présence ;
     *  - `on_missing` : `fail` (défaut) fait échouer la sauvegarde,
     *    `warn` publie l'archive en statut partiel avec un avertissement.
     *
     * @return array{strict:bool,recent_files:string,on_missing:string}
     */
    public function verification(): array
    {
        $verification = is_array($this->backups['verification'] ?? null) ? $this->backups['verification'] : [];
        $strict = $verification['strict'] ?? true;
        $recent = $verification['recent_files'] ?? BackupArchiveVerifier::RECENT_IGNORE;
        $missing = $verification['on_missing'] ?? BackupArchiveVerifier::MISSING_FAIL;

        return [
            'strict' => is_bool($strict) ? $strict : true,
            'recent_files' => in_array($recent, [BackupArchiveVerifier::RECENT_IGNORE, BackupArchiveVerifier::RECENT_REQUIRE], true)
                ? $recent
                : BackupArchiveVerifier::RECENT_IGNORE,
            'on_missing' => in_array($missing, [BackupArchiveVerifier::MISSING_FAIL, BackupArchiveVerifier::MISSING_WARN], true)
                ? $missing
                : BackupArchiveVerifier::MISSING_FAIL,
        ];
    }

    /**
     * Lit un entier de configuration en le bornant, en retombant sur la valeur
     * par défaut si le type est incorrect.
     */
    private function intOption(string $key, int $default, int $min, int $max): int
    {
        $value = $this->backups[$key] ?? $default;
        if (!is_int($value)) {
            return $default;
        }
        return max($min, min($max, $value));
    }

    /** @param mixed $path */
    private static function assertRelativeArchivePath($path): void
    {
        if (!is_string($path) || $path === '' || str_contains($path, "\0")
            || str_starts_with($path, '/') || str_contains($path, '\\')) {
            throw new BackupException('archive_path invalide.');
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                throw new BackupException('archive_path invalide.');
            }
        }
    }

    /** Chemin comparable, en résolvant les liens lorsqu'il existe déjà. */
    private static function normalizeTargetPath(string $path): string
    {
        $real = realpath($path);
        if ($real !== false) {
            return rtrim($real, DIRECTORY_SEPARATOR) ?: DIRECTORY_SEPARATOR;
        }
        $prefix = str_starts_with($path, DIRECTORY_SEPARATOR) ? DIRECTORY_SEPARATOR : '';
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return $prefix . implode('/', $parts);
    }
}
