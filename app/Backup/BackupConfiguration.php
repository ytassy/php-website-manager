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
            if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $id) !== 1) {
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
        foreach ($sources as $source) {
            if (!is_array($source) || array_is_list($source)) {
                throw new BackupException('Source invalide.');
            }
            $id = $source['id'] ?? '';
            $type = $source['type'] ?? '';
            if (!is_string($id) || preg_match('/\A[a-z0-9][a-z0-9-]{0,39}\z/', $id) !== 1 || isset($ids[$id])) {
                throw new BackupException('Identifiant de source invalide ou dupliqué.');
            }
            if (!in_array($type, ['dir', 'database', 'imap', 'google_drive', 'google_search_console'], true)) {
                throw new BackupException('Type de source inconnu : ' . (string) $type . '.');
            }
            $archivePath = $source['archive_path'] ?? '';
            self::assertRelativeArchivePath($archivePath);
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

    public function definerPolicy(): string
    {
        $value = $this->backups['definer_policy'] ?? 'strip';
        return in_array($value, ['strip', 'current_user', 'preserve'], true) ? $value : 'strip';
    }

    public function retentionDays(): int
    {
        $retention = $this->backups['retention'] ?? [];
        $days = is_array($retention) ? ($retention['local_days'] ?? 31) : 31;
        return is_int($days) && $days >= 0 ? $days : 31;
    }

    public function tmpMinFreeBytes(): int
    {
        $value = $this->backups['tmp_min_free_bytes'] ?? 0;
        return is_int($value) && $value >= 0 ? $value : 0;
    }

    public function maxConcurrentJobs(): int
    {
        $value = $this->backups['max_concurrent_jobs'] ?? 1;
        return is_int($value) && $value >= 1 ? min(4, $value) : 1;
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
}
