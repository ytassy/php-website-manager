<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;

/**
 * Résolution des cibles de restauration et garde-fous de chemins.
 *
 * Les cibles ne viennent jamais de la requête : elles sont relues dans la
 * configuration du groupe à partir de l'identifiant de la source.
 */
final class RestoreTargets
{
    /** @var list<string> */
    private readonly array $protectedPaths;

    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $archiveDir = rtrim($config->archiveDir(), DIRECTORY_SEPARATOR);
        $real = realpath($archiveDir);
        $this->protectedPaths = array_values(array_filter(
            array_unique([$real !== false ? rtrim($real, DIRECTORY_SEPARATOR) : $archiveDir]),
            static fn (string $path): bool => $path !== '',
        ));
    }

    /** @return list<string> */
    public function protectedPaths(): array
    {
        return $this->protectedPaths;
    }

    /**
     * Source configurée du groupe portant cet identifiant, ou null.
     *
     * @return array<string, mixed>|null
     */
    public function configuredSource(string $group, string $sourceId): ?array
    {
        try {
            foreach ($this->backups->sources($this->backups->group($group)) as $source) {
                if (($source['id'] ?? '') === $sourceId) {
                    return $source;
                }
            }
        } catch (\Throwable) {
            // Groupe retiré ou invalide : la source n'est plus configurée.
        }
        return null;
    }

    /** Chemin source `dir` correspondant, dans la configuration actuelle. */
    public function configuredSourcePath(string $group, string $sourceId): string
    {
        $source = $this->configuredSource($group, $sourceId);
        return $source !== null && ($source['type'] ?? '') === 'dir' ? (string) ($source['path'] ?? '') : '';
    }

    /** @return array<string, mixed> */
    public function databaseSourceConfig(string $group, string $sourceId): array
    {
        foreach ($this->backups->sources($this->backups->group($group)) as $source) {
            if (($source['id'] ?? '') === $sourceId && ($source['type'] ?? '') === 'database') return $source;
        }
        throw new BackupException('Configuration de base cible introuvable.');
    }

    /** Deux chemins désignent-ils le même dossier (réels si possible) ? */
    public function samePath(string $left, string $right): bool
    {
        return $this->normalizePath($left) === $this->normalizePath($right);
    }

    /** Chemin comparable pour détecter deux cibles identiques. */
    public function normalizeTargetPath(string $path): string
    {
        return $this->normalizePath($path);
    }

    /**
     * Refuse une cible qui contiendrait l'application ou ses données : une
     * restauration ne doit jamais écraser le code, les archives ou les sessions.
     */
    public function assertRestoreTarget(string $path): void
    {
        if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0")) {
            throw new BackupException('Chemin cible invalide.');
        }
        if (is_link($path)) {
            throw new BackupException('La cible de restauration ne peut pas être un lien symbolique.');
        }
        $target = rtrim((string) (realpath($path) ?: $path), DIRECTORY_SEPARATOR);
        $protected = [$this->config->root(), $this->config->dataDir(), $this->config->archiveDir()];
        foreach ($protected as $candidate) {
            $candidate = rtrim((string) (realpath($candidate) ?: $candidate), DIRECTORY_SEPARATOR);
            if ($candidate === '') continue;
            if ($target === $candidate
                || str_starts_with($target . DIRECTORY_SEPARATOR, $candidate . DIRECTORY_SEPARATOR)
                || str_starts_with($candidate . DIRECTORY_SEPARATOR, $target . DIRECTORY_SEPARATOR)) {
                throw new BackupException('Cible de restauration interdite : le dossier contient l’application ou ses données.');
            }
        }
    }

    private function normalizePath(string $path): string
    {
        $real = realpath($path);
        $path = $real !== false ? $real : $path;
        return rtrim($path, DIRECTORY_SEPARATOR);
    }
}
