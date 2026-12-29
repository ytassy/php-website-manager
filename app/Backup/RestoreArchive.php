<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Vérification, inspection et ouverture des archives à restaurer. */
final class RestoreArchive
{
    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
        private readonly RestoreTargets $targets,
        private readonly string $restoresDir,
    ) {
    }

    /** @return array<string, mixed> */
    public function verify(string $name, ?string $group = null, bool $allowPartial = false): array
    {
        if (preg_match('/\A[a-z0-9_-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', $name) !== 1) {
            throw new BackupException('Nom d’archive invalide.');
        }
        $path = $this->config->archiveDir() . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path) || is_link($path)) throw new BackupException('Archive introuvable.');
        $metaPath = $path . '.meta.json';
        if (!is_file($metaPath)) throw new BackupException('Sidecar manquant.');
        $meta = JsonFile::read($metaPath, 1048576);
        $hmac = (string) ($meta['hmac'] ?? '');
        unset($meta['hmac']);
        $expected = hash_hmac('sha256', json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->backups->integrityKey());
        if (!hash_equals($expected, $hmac)) throw new BackupException('Intégrité du sidecar invalide.');
        $sha = hash_file('sha256', $path);
        if (!is_string($sha) || !hash_equals((string) ($meta['sha256'] ?? ''), $sha) || (int) ($meta['size'] ?? 0) !== filesize($path)) {
            throw new BackupException('SHA-256 ou taille de l’archive invalide.');
        }
        $keyId = (string) ($meta['key_id'] ?? '');
        $encrypted = (bool) ($meta['encrypted'] ?? false);
        $password = $encrypted ? $this->backups->encryptionKeyById($keyId) : '';
        $tempZip = null;
        $openPath = $path;
        if ($encrypted) {
            $tempZip = $this->restoresDir . DIRECTORY_SEPARATOR . 'verify-' . bin2hex(random_bytes(8)) . '.zip';
            try {
                ArchivePackage::extractPayload($path, $tempZip, $password);
            } catch (\Throwable $error) {
                @unlink($tempZip);
                if ($error instanceof BackupException) throw $error;
                throw new BackupException('Archive chiffrée illisible ou clé incorrecte.');
            }
            $openPath = $tempZip;
        }
        $zip = new \ZipArchive();
        if ($zip->open($openPath) !== true) {
            if ($tempZip !== null) @unlink($tempZip);
            throw new BackupException('Archive ZIP illisible.');
        }
        try {
            $manifestJson = $zip->getFromName('manifest.json');
            if (!is_string($manifestJson)) throw new BackupException('Manifeste absent ou illisible.');
            $manifest = json_decode($manifestJson, true);
            if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'wm-backup') throw new BackupException('Manifeste invalide.');
            $groupId = (string) ($manifest['group']['id'] ?? '');
            if ($group !== null && $groupId !== $group) throw new BackupException('L’archive appartient à un autre groupe.');
            if (!(bool) ($manifest['complete'] ?? false) && !$allowPartial) throw new BackupException('Archive partielle : confirmation explicite requise.');
        } finally {
            $zip->close();
            if ($tempZip !== null) @unlink($tempZip);
        }
        return ['path' => $path, 'sha256' => $sha, 'size' => (int) filesize($path), 'key_id' => $keyId, 'encrypted' => $encrypted, 'manifest' => $manifest];
    }

    /** @return array<string, mixed> */
    public function inspect(string $archiveName): array
    {
        $archive = $this->verify($archiveName);
        $manifest = $archive['manifest'];
        $groupId = is_array($manifest['group'] ?? null) ? (string) ($manifest['group']['id'] ?? '') : '';
        $sources = [];
        foreach ((array) ($manifest['sources'] ?? []) as $source) {
            if (!is_array($source)) {
                continue;
            }
            $id = (string) ($source['id'] ?? '');
            $type = (string) ($source['type'] ?? '');
            $configured = $this->targets->configuredSource($groupId, $id);
            $configuredPath = $configured !== null ? trim((string) ($configured['path'] ?? '')) : '';
            // La source existe-t-elle encore dans la configuration du groupe,
            // avec le même type ?
            $source['configured'] = $configured !== null && (string) ($configured['type'] ?? '') === $type;
            $source['configured_path'] = $configuredPath !== '' ? $configuredPath : null;
            if ($type === 'dir') {
                $savedPath = trim((string) ($source['path'] ?? ''));
                $source['path_mismatch'] = $source['configured']
                    && $savedPath !== '' && $configuredPath !== ''
                    && !$this->targets->samePath($savedPath, $configuredPath);
                if (!$source['configured']) {
                    $source['blocked_reason'] = 'Source absente de la configuration du groupe.';
                } elseif ($savedPath === '') {
                    $source['blocked_reason'] = 'Chemin sauvegardé absent du manifeste : archive non supportée, recréez la sauvegarde.';
                } elseif ($source['path_mismatch']) {
                    $source['blocked_reason'] = sprintf(
                        'Le dossier sauvegardé (%s) diffère du dossier configuré (%s).',
                        $savedPath,
                        $configuredPath,
                    );
                } else {
                    try {
                        $this->targets->assertRestoreTarget($configuredPath);
                    } catch (\Throwable $error) {
                        $source['blocked_reason'] = $error->getMessage();
                    }
                }
            } elseif (!$source['configured']) {
                $source['blocked_reason'] = 'Source absente de la configuration du groupe.';
            }
            $sources[] = $source;
        }
        return [
            'archive' => $archiveName,
            'manifest' => $manifest,
            'sources' => $sources,
            'complete' => (bool) ($manifest['complete'] ?? false),
            'encrypted' => $archive['encrypted'],
            'sha256' => $archive['sha256'],
            'size' => $archive['size'],
        ];
    }

    public function hasSafetyBackup(string $group, string $exclude = ''): bool
    {
        foreach (glob($this->config->archiveDir() . DIRECTORY_SEPARATOR . $group . '_*.zip') ?: [] as $path) {
            if (basename($path) === $exclude) continue;
            if (is_file($path) && filemtime($path) >= time() - 86400) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $session */
    public function openSessionZip(array $session): \ZipArchive
    {
        $archive = is_array($session['archive'] ?? null) ? $session['archive'] : [];
        $password = (bool) ($archive['encrypted'] ?? false)
            ? $this->backups->encryptionKeyById((string) ($archive['key_id'] ?? ''))
            : '';
        return $this->openZip($session, $password);
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>|null
     */
    public function sourceById(array $manifest, string $id): ?array
    {
        foreach (($manifest['sources'] ?? []) as $source) if (is_array($source) && ($source['id'] ?? '') === $id) return $source;
        return null;
    }

    /** @param array<string, mixed> $session */
    private function openZip(array $session, string $password): \ZipArchive
    {
        $zip = new \ZipArchive();
        $archive = is_array($session['archive'] ?? null) ? $session['archive'] : [];
        $path = $this->config->archiveDir() . DIRECTORY_SEPARATOR . (string) ($archive['name'] ?? '');
        if ((bool) ($archive['encrypted'] ?? false)) {
            // L'archive chiffrée est déchiffrée une seule fois par session dans
            // son dossier de travail, puis réutilisée à chaque étape.
            $workdir = (string) ($session['workdir'] ?? '');
            if ($workdir === '') throw new BackupException('Dossier de restauration absent.');
            $local = $workdir . DIRECTORY_SEPARATOR . 'archive.zip';
            if (!is_file($local)) {
                Paths::directory($workdir);
                $temporary = $local . '.tmp.' . bin2hex(random_bytes(8));
                try {
                    ArchivePackage::extractPayload($path, $temporary, $password);
                    if (!@rename($temporary, $local)) {
                        @unlink($temporary);
                        throw new BackupException('Déchiffrement de l’archive impossible.');
                    }
                } catch (\Throwable $error) {
                    @unlink($temporary);
                    throw $error;
                }
            }
            $path = $local;
        }
        if ($zip->open($path) !== true) throw new BackupException('Archive illisible.');
        return $zip;
    }
}
