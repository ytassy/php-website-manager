<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/** Accès en lecture seule aux archives locales pour l'API de téléchargement. */
final class BackupDownloadService
{
    private const ARCHIVE_NAME_PATTERN = '/\A[a-z0-9_-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/';

    private readonly string $archiveDir;

    /** @var list<array{id:string, hash:string, groups:list<string>, enabled:bool}> */
    private readonly array $tokens;

    public function __construct(Configuration $config)
    {
        $this->archiveDir = rtrim($config->archiveDir(), DIRECTORY_SEPARATOR);
        $this->tokens = $config->backupDownloadTokens();
    }

    public static function isValidName(string $name): bool
    {
        return preg_match(self::ARCHIVE_NAME_PATTERN, $name) === 1;
    }

    public function isEnabled(): bool
    {
        foreach ($this->tokens as $token) {
            if ($token['enabled']) {
                return true;
            }
        }
        return false;
    }

    /** @return array{id:string, groups:list<string>}|null */
    public function authenticate(string $rawToken): ?array
    {
        if ($rawToken === '' || strlen($rawToken) > 512) {
            return null;
        }
        $hash = hash('sha256', $rawToken);
        foreach ($this->tokens as $token) {
            if (!$token['enabled']) {
                continue;
            }
            if (hash_equals($token['hash'], $hash)) {
                return ['id' => $token['id'], 'groups' => $token['groups']];
            }
        }
        return null;
    }

    /**
     * @param array{id:string, groups:list<string>} $token
     * @return list<array{
     *     name:string, size:int, mtime:string, group:?string,
     *     sha256:?string, encrypted:?bool, has_sidecar:bool
     * }>
     */
    public function listArchives(array $token): array
    {
        $archives = [];
        foreach ($this->scan() as $archive) {
            if (!$this->allowsGroup($token, $archive['group'])) {
                continue;
            }
            $archives[] = [
                'name' => $archive['name'],
                'size' => $archive['size'],
                'mtime' => $archive['mtime'],
                'group' => $archive['group'],
                'sha256' => $archive['sha256'],
                'encrypted' => $archive['encrypted'],
                'has_sidecar' => $archive['has_sidecar'],
            ];
        }
        return $archives;
    }

    /**
     * @param array{id:string, groups:list<string>} $token
     * @return array{
     *     name:string, path:string, sidecar_path:string, has_sidecar:bool,
     *     size:int, mtime:string, group:?string, sha256:?string, encrypted:?bool
     * }|null
     */
    public function findArchive(string $name, array $token): ?array
    {
        if (!self::isValidName($name)) {
            return null;
        }
        $path = $this->archiveDir . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $sidecarPath = $path . '.meta.json';
        $meta = $this->readSidecar($sidecarPath);
        $group = is_array($meta) && is_string($meta['group'] ?? null) ? $meta['group'] : null;
        if (!$this->allowsGroup($token, $group)) {
            return null;
        }
        return [
            'name' => $name,
            'path' => $path,
            'sidecar_path' => $sidecarPath,
            'has_sidecar' => is_array($meta),
            'size' => (int) filesize($path),
            'mtime' => gmdate('c', (int) filemtime($path)),
            'group' => $group,
            'sha256' => is_array($meta) && is_string($meta['sha256'] ?? null) ? $meta['sha256'] : null,
            'encrypted' => is_array($meta) && isset($meta['encrypted']) ? (bool) $meta['encrypted'] : null,
        ];
    }

    /**
     * @param array{id:string, groups:list<string>} $token
     */
    private function allowsGroup(array $token, ?string $group): bool
    {
        if (in_array('*', $token['groups'], true)) {
            return true;
        }
        return $group !== null && in_array($group, $token['groups'], true);
    }

    /**
     * @return list<array{
     *     name:string, path:string, sidecar_path:string, has_sidecar:bool,
     *     size:int, mtime:string, group:?string, sha256:?string, encrypted:?bool
     * }>
     */
    private function scan(): array
    {
        $archives = [];
        foreach (glob($this->archiveDir . DIRECTORY_SEPARATOR . '*.zip') ?: [] as $path) {
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $name = basename($path);
            if (!self::isValidName($name)) {
                continue;
            }
            $sidecarPath = $path . '.meta.json';
            $meta = $this->readSidecar($sidecarPath);
            $archives[] = [
                'name' => $name,
                'path' => $path,
                'sidecar_path' => $sidecarPath,
                'has_sidecar' => is_array($meta),
                'size' => (int) filesize($path),
                'mtime' => gmdate('c', (int) filemtime($path)),
                'group' => is_array($meta) && is_string($meta['group'] ?? null) ? $meta['group'] : null,
                'sha256' => is_array($meta) && is_string($meta['sha256'] ?? null) ? $meta['sha256'] : null,
                'encrypted' => is_array($meta) && isset($meta['encrypted']) ? (bool) $meta['encrypted'] : null,
            ];
        }
        usort($archives, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
        return $archives;
    }

    /** @return array<string, mixed>|null */
    private function readSidecar(string $path): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }
        try {
            $meta = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($meta) && !array_is_list($meta) ? $meta : null;
    }
}
