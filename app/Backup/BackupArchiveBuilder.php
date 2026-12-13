<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;
use WebsiteManager\Support\Version;

/** Construit une archive ZIP de sauvegarde, la vérifie et la publie. */
final class BackupArchiveBuilder
{
    private readonly string $tmpDir;

    /** @param array<string, mixed> $group */
    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
        private readonly string $groupId,
        private readonly array $group,
        private readonly string $jobId,
    ) {
        $this->tmpDir = $config->dataDir() . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'backup-' . $jobId;
        Paths::directory($this->tmpDir);
    }

    /** @param callable(string,string):void|null $progress
     *  @return array<string, mixed>
     */
    public function build(?callable $progress = null): array
    {
        $encryption = $this->backups->encryptionForGroup($this->groupId);
        if ($encryption['enabled'] && (!class_exists(\ZipArchive::class) || !defined('ZipArchive::EM_AES_256'))) {
            throw new BackupException('ZIP AES-256 indisponible.');
        }
        $sources = $this->backups->sources($this->group);
        $archiveId = $this->jobId;
        $createdAt = gmdate('c');
        $archiveTmp = $this->tmpDir . DIRECTORY_SEPARATOR . 'archive.zip';
        $zip = new \ZipArchive();
        if ($zip->open($archiveTmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('Création de l’archive impossible.');
        }
        $sourceReports = [];
        $warnings = [];
        $totalFiles = 0;
        $totalBytes = 0;
        $complete = true;
        try {
            foreach ($sources as $source) {
                $type = (string) ($source['type'] ?? '');
                $id = (string) ($source['id'] ?? '');
                $label = (string) ($source['label'] ?? $id);
                $archivePath = (string) ($source['archive_path'] ?? '');
                if ($progress) $progress('collect', 'Source ' . $label);
                try {
                    if ($type === 'dir') {
                        $report = $this->addDirectory($zip, $source, $encryption['password']);
                    } elseif ($type === 'database') {
                        $report = $this->addDatabase($zip, $source, $encryption['password']);
                    } elseif ($type === 'imap') {
                        $sync = (new ImapSource())->sync($source, $this->config->dataDir() . DIRECTORY_SEPARATOR . 'mirrors' . DIRECTORY_SEPARATOR . 'mail');
                        $report = $this->addDirectory($zip, ['path' => $sync['mirror'], 'archive_path' => $archivePath], $encryption['password']);
                        $report['warnings'] = array_merge($report['warnings'] ?? [], $sync['warnings'] ?? []);
                    } elseif ($type === 'google_drive') {
                        $sync = (new DriveSource())->sync($source, $this->config->dataDir() . DIRECTORY_SEPARATOR . 'mirrors' . DIRECTORY_SEPARATOR . 'drive');
                        $report = $this->addDirectory($zip, ['path' => $sync['mirror'], 'archive_path' => $archivePath], $encryption['password']);
                        $report['warnings'] = array_merge($report['warnings'] ?? [], $sync['warnings'] ?? []);
                    } elseif ($type === 'google_search_console') {
                        $destination = $this->tmpDir . DIRECTORY_SEPARATOR . 'gsc-' . $id;
                        $sync = (new GscSource())->fetch($source, $destination);
                        $report = $this->addDirectory($zip, ['path' => $sync['path'], 'archive_path' => $archivePath], $encryption['password']);
                        $report['rows'] = $sync['rows'] ?? 0;
                        $report['warnings'] = array_merge($report['warnings'] ?? [], $sync['warnings'] ?? []);
                    } else {
                        throw new BackupException('Type de source inconnu : ' . $type . '.');
                    }
                    $sourceReports[] = ['type' => $type, 'id' => $id, 'label' => $label, 'archive_path' => $archivePath] + $report;
                    $totalFiles += (int) ($report['file_count'] ?? 0);
                    $totalBytes += (int) ($report['total_bytes'] ?? 0);
                    if (($report['complete'] ?? true) === false) $complete = false;
                } catch (\Throwable $error) {
                    if ((bool) ($source['optional'] ?? false)) {
                        $warnings[] = 'Source optionnelle ignorée : ' . $label . '.';
                        $sourceReports[] = ['type' => $type, 'id' => $id, 'label' => $label, 'archive_path' => $archivePath, 'complete' => false, 'warnings' => [$error->getMessage()]];
                        $complete = false;
                        continue;
                    }
                    throw $error;
                }
            }
            $manifest = [
                'format' => 'wm-backup', 'format_version' => 1, 'app_version' => Version::CURRENT,
                'archive_id' => $archiveId, 'group' => ['id' => $this->groupId, 'label' => (string) ($this->group['label'] ?? $this->groupId)],
                'created_at' => $createdAt, 'timezone' => $this->config->timezone(),
                'encryption' => ['enabled' => $encryption['enabled'], 'cipher' => $encryption['enabled'] ? 'zip-aes-256' : 'none', 'key_id' => $encryption['key_id']],
                'sources' => $sourceReports, 'totals' => ['files' => $totalFiles, 'bytes' => $totalBytes],
                'complete' => $complete, 'warnings' => $warnings,
            ];
            $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            if (!$zip->addFromString('manifest.json', $manifestJson)) {
                throw new BackupException('Ajout du manifeste impossible.');
            }
            $this->secureEntry($zip, 'manifest.json', $encryption['password']);
            if (!$zip->close()) {
                throw new BackupException('Fermeture de l’archive impossible.');
            }
        } catch (\Throwable $error) {
            @$zip->close();
            @unlink($archiveTmp);
            $this->cleanup();
            throw $error;
        }

        $sha256 = hash_file('sha256', $archiveTmp);
        $size = filesize($archiveTmp);
        if ($sha256 === false || $size === false || $size <= 0) {
            @unlink($archiveTmp);
            throw new BackupException('Vérification de l’archive impossible.');
        }
        try {
            $this->verify($archiveTmp, $manifestJson, $sha256, $encryption['password']);
        } catch (\Throwable $error) {
            @unlink($archiveTmp);
            $this->cleanup();
            throw $error;
        }

        $name = $this->archiveName($this->groupId);
        $final = $this->config->archiveDir() . DIRECTORY_SEPARATOR . $name;
        Paths::directory($this->config->archiveDir());
        $this->publishArchive($archiveTmp, $final);
        @chmod($final, 0600);
        $sidecar = [
            'format' => 'wm-backup-meta', 'format_version' => 1, 'archive' => $name,
            'sha256' => $sha256, 'size' => $size, 'key_id' => $encryption['key_id'],
            'encrypted' => $encryption['enabled'], 'created_at' => $createdAt,
            'group' => $this->groupId,
        ];
        $sidecar['hmac'] = hash_hmac('sha256', json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->backups->integrityKey());
        JsonFile::write($final . '.meta.json', $sidecar, 0600);
        $this->cleanup();
        return [
            'archive' => $name, 'path' => $final, 'sha256' => $sha256, 'size' => $size,
            'encrypted' => $encryption['enabled'], 'key_id' => $encryption['key_id'],
            'complete' => $complete, 'warnings' => $warnings,
            'files' => $totalFiles, 'bytes' => $totalBytes,
        ];
    }

    /** @param array<string, mixed> $source
     *  @return array<string, mixed>
     */
    private function addDirectory(\ZipArchive $zip, array $source, ?string $password): array
    {
        $path = (string) ($source['path'] ?? '');
        if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0") || is_link($path)) {
            throw new BackupException('Chemin source invalide.');
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            throw new BackupException('Dossier source introuvable ou illisible.');
        }
        $archivePath = (string) ($source['archive_path'] ?? '');
        $exclude = is_array($source['exclude'] ?? null) ? $source['exclude'] : [];
        $include = is_array($source['include'] ?? null) ? $source['include'] : [];
        $maxFile = $source['max_file_bytes'] ?? null;
        $stats = ['file_count' => 0, 'total_bytes' => 0, 'skipped_symlinks' => 0, 'skipped_unreadable' => 0, 'warnings' => [], 'complete' => true];
        $this->walkDirectory($zip, $real, '', $archivePath, $password, $exclude, $include, is_int($maxFile) ? $maxFile : null, $stats, 0);
        return $stats;
    }

    /** @param list<string> $exclude
     *  @param list<string> $include
     *  @param array<string, mixed> $stats
     */
    private function walkDirectory(\ZipArchive $zip, string $absolute, string $relative, string $archiveBase, ?string $password, array $exclude, array $include, ?int $maxFile, array &$stats, int $depth): void
    {
        if ($depth > 64) throw new BackupException('Arborescence trop profonde.');
        $names = @scandir($absolute);
        if ($names === false) {
            ++$stats['skipped_unreadable'];
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $rel = $relative === '' ? $name : $relative . '/' . $name;
            if ($this->matches($rel, $exclude)) continue;
            if ($include !== [] && !is_dir($absolute . DIRECTORY_SEPARATOR . $name) && !$this->matches($rel, $include)) continue;
            $child = $absolute . DIRECTORY_SEPARATOR . $name;
            $entry = $archiveBase === '' ? $rel : $archiveBase . '/' . $rel;
            if (is_link($child)) {
                ++$stats['skipped_symlinks'];
                continue;
            }
            if (is_dir($child)) {
                $zip->addEmptyDir($entry);
                $this->walkDirectory($zip, $child, $rel, $archiveBase, $password, $exclude, $include, $maxFile, $stats, $depth + 1);
                continue;
            }
            if (!is_file($child) || !is_readable($child)) {
                ++$stats['skipped_unreadable'];
                continue;
            }
            $size = (int) (filesize($child) ?: 0);
            if ($maxFile !== null && $size > $maxFile) {
                ++$stats['skipped_unreadable'];
                $stats['warnings'][] = 'Fichier ignoré (taille) : ' . $rel;
                continue;
            }
            if (!$zip->addFile($child, $entry)) throw new BackupException('Ajout du fichier impossible.');
            $this->secureEntry($zip, $entry, $password);
            ++$stats['file_count'];
            $stats['total_bytes'] += $size;
        }
    }

    /** @param array<string, mixed> $source
     *  @return array<string, mixed>
     */
    private function addDatabase(\ZipArchive $zip, array $source, ?string $password): array
    {
        $dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'db-' . (string) ($source['id'] ?? 'db');
        $policy = $source['definer_policy'] ?? null;
        $dumper = new DatabaseDumper($source, $dir, is_string($policy) && in_array($policy, ['strip', 'current_user', 'preserve'], true) ? $policy : $this->backups->definerPolicy());
        $info = $dumper->dump();
        $archiveBase = (string) ($source['archive_path'] ?? 'db');
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            $name = basename($file);
            $entry = $archiveBase . '/' . $name;
            if (!$zip->addFile($file, $entry)) throw new BackupException('Ajout de l’export de base impossible.');
            $this->secureEntry($zip, $entry, $password);
        }
        return ['file_count' => count(glob($dir . DIRECTORY_SEPARATOR . '*') ?: []), 'total_bytes' => (int) array_sum(array_map('filesize', glob($dir . DIRECTORY_SEPARATOR . '*') ?: [])), 'complete' => (bool) ($info['complete'] ?? false), 'tables' => (int) ($info['tables'] ?? 0), 'rows' => (int) ($info['rows'] ?? 0), 'warnings' => $info['warnings'] ?? []];
    }

    private function secureEntry(\ZipArchive $zip, string $entry, ?string $password): void
    {
        if (!$zip->setCompressionName($entry, \ZipArchive::CM_DEFLATE)) {
            throw new BackupException('Compression ZIP impossible.');
        }
        if ($password !== null && !$zip->setEncryptionName($entry, \ZipArchive::EM_AES_256, $password)) {
            throw new BackupException('Chiffrement ZIP AES-256 impossible.');
        }
    }

    private function publishArchive(string $temporary, string $final): void
    {
        if (@rename($temporary, $final)) {
            return;
        }
        // archive_dir peut être un montage sur un autre système de fichiers :
        // copier d'abord dans un temporaire du dossier final, puis renommer.
        $staging = $final . '.tmp.' . bin2hex(random_bytes(8));
        if (!@copy($temporary, $staging)) {
            @unlink($staging);
            @unlink($temporary);
            throw new BackupException('Publication de l’archive impossible.');
        }
        @chmod($staging, 0600);
        if (!@rename($staging, $final)) {
            @unlink($staging);
            @unlink($temporary);
            throw new BackupException('Publication de l’archive impossible.');
        }
        @unlink($temporary);
    }

    private function verify(string $path, string $manifestJson, string $sha256, ?string $password): void
    {
        if (hash_file('sha256', $path) !== $sha256) throw new BackupException('SHA-256 de l’archive incohérent.');
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new BackupException('Archive produite illisible.');
        try {
            if ($password !== null && !$zip->setPassword($password)) throw new BackupException('Déchiffrement de vérification impossible.');
            $manifest = $zip->getFromName('manifest.json');
            if (!is_string($manifest) || $manifest !== $manifestJson) throw new BackupException('Manifeste de vérification incohérent.');
            if ($zip->numFiles < 1) throw new BackupException('Archive vide.');
        } finally {
            $zip->close();
        }
    }

    private function archiveName(string $groupId): string
    {
        $zone = new \DateTimeZone($this->config->timezone());
        $now = new \DateTimeImmutable('now', $zone);
        $base = $groupId . '_' . $now->format('Y-m-d__H-i-s');
        $name = $base . '.zip';
        $index = 0;
        while (file_exists($this->config->archiveDir() . DIRECTORY_SEPARATOR . $name)) {
            $name = $base . '-' . substr(bin2hex(random_bytes(2)), 0, 4) . '.zip';
            if (++$index > 5) break;
        }
        return $name;
    }

    /** @param list<string> $patterns */
    private function matches(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '') continue;
            $pattern = str_replace('**', '*', $pattern);
            if (fnmatch($pattern, $path, FNM_PATHNAME) || fnmatch($pattern, basename($path), FNM_PATHNAME)) return true;
        }
        return false;
    }

    private function cleanup(): void
    {
        if (!is_dir($this->tmpDir)) return;
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path)) @unlink($path);
            elseif (is_dir($path)) $this->removeDirectory($path);
        }
        @rmdir($this->tmpDir);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') continue;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || is_file($path)) @unlink($path);
            elseif (is_dir($path)) $this->removeDirectory($path);
        }
        @rmdir($dir);
    }
}
