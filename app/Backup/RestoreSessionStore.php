<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Persistance JSON et répertoires des sessions de restauration. */
final class RestoreSessionStore
{
    private readonly string $restoresDir;

    public function __construct(Configuration $config)
    {
        $this->restoresDir = $config->dataDir() . DIRECTORY_SEPARATOR . 'restores';
        Paths::directory($this->restoresDir);
    }

    public function restoresDir(): string
    {
        return $this->restoresDir;
    }

    public function lockPath(string $id): string
    {
        return $this->restoresDir . DIRECTORY_SEPARATOR . $id . '.lock';
    }

    /** Crée et retourne le dossier de travail privé d'une session. */
    public function workdir(string $id): string
    {
        $path = $this->restoresDir . DIRECTORY_SEPARATOR . $id;
        Paths::directory($path);
        return $path;
    }

    /** @param array<string, mixed> $session */
    public function save(array $session): void
    {
        JsonFile::write($this->restoresDir . DIRECTORY_SEPARATOR . $session['id'] . '.json', $session, 0600);
    }

    /** @return array<string, mixed> */
    public function load(string $id): array
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) throw new BackupException('Session invalide.');
        $path = $this->restoresDir . DIRECTORY_SEPARATOR . $id . '.json';
        if (!is_file($path)) throw new BackupException('Session introuvable.');
        return JsonFile::read($path, 1048576);
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $sessions = [];
        foreach (glob($this->restoresDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            try {
                $sessions[] = JsonFile::read($path, 1048576);
            } catch (\Throwable) {
                // Session illisible ou en cours de suppression : ignorée.
            }
        }
        return $sessions;
    }
}
