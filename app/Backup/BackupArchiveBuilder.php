<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;
use WebsiteManager\Support\Version;

/**
 * Construit une archive ZIP de sauvegarde, la vérifie et la publie.
 *
 * Le parcours des sources est un curseur reprenable : chaque appel à step()
 * reprend exactement là où l'appel précédent s'est arrêté, sans relire les
 * fichiers déjà archivés. Les fichiers déjà présents dans le ZIP (reprise
 * après arrêt brutal) sont retrouvés via un index construit une fois par
 * étape.
 */
final class BackupArchiveBuilder
{
    private const SCHEMA = 2;
    private const MAX_WARNINGS = 20;

    private readonly string $tmpDir;

    private ?float $deadline = null;
    private int $chunkFiles = 0;
    private int $chunkBytes = 0;
    private int $maxFiles = 3000;
    private int $maxBytes = 67108864;
    private int $entriesProcessed = 0;
    private bool $stop = false;

    /** @var callable|null */
    private $heartbeat = null;
    private float $lastHeartbeat = 0.0;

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

    /**
     * Construction complète en un seul appel (CLI, mode single_step, tests).
     *
     * @param callable(string,string):void|null $progress
     * @param array<string, mixed>|null $state
     * @return array<string, mixed>
     */
    public function build(?callable $progress = null, ?callable $heartbeat = null, ?array $state = null): array
    {
        while (true) {
            $step = $this->step($state, null, $progress, $heartbeat);
            $state = $step['state'];
            if ($step['done']) {
                /** @var array<string, mixed> $result */
                $result = $step['result'];
                return $result;
            }
        }
    }

    /**
     * Exécute une étape bornée (HTTP) et renvoie l'état à persister.
     *
     * @param array<string, mixed>|null $state
     * @param callable(string,string):void|null $progress
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}
     */
    public function step(?array $state, ?float $deadline, ?callable $progress = null, ?callable $heartbeat = null): array
    {
        $encryption = $this->backups->encryptionForGroup($this->groupId);
        if ($encryption['enabled'] && !ArchivePackage::available()) {
            throw new BackupException('Chiffrement ZIP AES-256 indisponible.');
        }
        $sources = $this->backups->sources($this->group);
        $state = $this->normalizeState($state);
        $archiveTmp = $this->tmpDir . DIRECTORY_SEPARATOR . 'archive.zip';

        if (($state['phase'] ?? 'collect') === 'finalize') {
            return $this->finalize($state, $archiveTmp, $encryption, $progress);
        }

        $this->deadline = $deadline;
        $this->heartbeat = $heartbeat;
        $this->chunkFiles = 0;
        $this->chunkBytes = 0;
        $this->entriesProcessed = 0;
        $this->stop = false;
        $this->maxFiles = $this->backups->filesPerStep();
        $this->maxBytes = $this->backups->bytesPerStep();
        $this->lastHeartbeat = 0.0;

        $total = count($sources);

        $resume = (int) ($state['source_index'] ?? 0) > 0 || is_array($state['current'] ?? null);
        if (!$resume) {
            @unlink($archiveTmp);
        } elseif (!is_file($archiveTmp)) {
            // État orphelin : l'archive temporaire a disparu, on repart.
            $state = $this->initialState();
            $resume = false;
        }

        [$zip, $resumed] = $this->openArchive($archiveTmp, $resume, $state);

        // En reprise normale, le curseur pointe sur la première entrée non
        // traitée : l'archive contient exactement le nombre d'entrées annoncé
        // par l'état. L'index des entrées existantes n'est construit que si
        // l'archive en contient davantage (arrêt brutal avant enregistrement
        // de l'état) ou si l'état vient d'une version antérieure.
        $existing = [];
        if ($resumed && $zip->numFiles !== (int) ($state['archive_entries'] ?? 0)) {
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat)) {
                    continue;
                }
                $name = (string) $stat['name'];
                if ($name !== '') {
                    $existing[$name] = (int) $stat['size'];
                }
            }
            $state['archive_entries'] = $zip->numFiles;
        }

        try {
            while ((int) $state['source_index'] < $total) {
                if ($this->entriesProcessed > 0 && $this->shouldStop()) {
                    break;
                }
                $index = (int) $state['source_index'];
                $source = $sources[$index];
                $type = (string) ($source['type'] ?? '');
                $id = (string) ($source['id'] ?? '');
                $label = (string) ($source['label'] ?? $id);
                if ($progress) {
                    $progress('collect', 'Source ' . $label);
                }
                if (!is_array($state['current'] ?? null)) {
                    $state['current'] = [
                        'type' => $type,
                        'id' => $id,
                        'label' => $label,
                        'archive_path' => (string) ($source['archive_path'] ?? ''),
                        'stats' => [
                            'warnings' => [], 'collected_files' => 0, 'collected_bytes' => 0,
                            'skipped_symlinks' => 0, 'skipped_unreadable' => 0,
                        ],
                    ];
                }
                $completed = false;
                try {
                    $completed = $this->processSource($zip, $source, $state, $existing);
                } catch (\Throwable $error) {
                    if (!(bool) ($source['optional'] ?? false)) {
                        throw $error;
                    }
                    $state['warnings'][] = 'Source optionnelle ignorée : ' . $label . '.';
                    $state['reports'][] = [
                        'type' => $type, 'id' => $id, 'label' => $label,
                        'archive_path' => (string) ($source['archive_path'] ?? ''),
                        'complete' => false, 'warnings' => [$error->getMessage()],
                    ];
                    $state['complete'] = false;
                    $state['source_index'] = $index + 1;
                    $state['current'] = null;
                    continue;
                }
                if (!$completed) {
                    break;
                }
            }

            if ((int) $state['source_index'] >= $total) {
                $state['phase'] = 'finalize';
            }

            $this->closeArchive($zip);
            $this->beat(true);
            if (($state['phase'] ?? 'collect') === 'finalize') {
                return [
                    'done' => false, 'state' => $state, 'result' => null,
                    'phase' => 'finalize', 'progress' => $this->progressFor($state, $total),
                ];
            }
            return [
                'done' => false, 'state' => $state, 'result' => null,
                'phase' => 'collect', 'progress' => $this->progressFor($state, $total),
            ];
        } catch (\Throwable $error) {
            @$zip->close();
            throw $error;
        }
    }

    /** Supprime l'archive temporaire et son dossier après échec. */
    public function discard(): void
    {
        $this->cleanup();
    }

    /** @return array<string, mixed> */
    private function initialState(): array
    {
        return [
            'schema' => self::SCHEMA,
            'phase' => 'collect',
            'created_at' => gmdate('c'),
            'source_index' => 0,
            'archive_entries' => 0,
            'reports' => [],
            'warnings' => [],
            'totals' => ['files' => 0, 'bytes' => 0],
            'complete' => true,
            'current' => null,
        ];
    }

    /**
     * @param array<string, mixed>|null $state
     * @return array<string, mixed>
     */
    private function normalizeState(?array $state): array
    {
        if (!is_array($state) || ($state['schema'] ?? 0) !== self::SCHEMA) {
            return $this->initialState();
        }
        $initial = $this->initialState();
        foreach ($initial as $key => $value) {
            if (!array_key_exists($key, $state)) {
                $state[$key] = $value;
            }
        }
        if (!is_array($state['reports'])) {
            $state['reports'] = [];
        }
        if (!is_array($state['warnings'])) {
            $state['warnings'] = [];
        }
        if (!is_array($state['totals'])) {
            $state['totals'] = ['files' => 0, 'bytes' => 0];
        }
        if (!is_array($state['current'])) {
            $state['current'] = null;
        }
        return $state;
    }

    /**
     * Ouvre le ZIP existant pour une reprise, ou en crée un neuf.
     *
     * @param array<string, mixed> $state
     * @return array{0:\ZipArchive,1:bool}
     */
    private function openArchive(string $archiveTmp, bool $resume, array &$state): array
    {
        $zip = new \ZipArchive();
        if ($resume && is_file($archiveTmp)) {
            if ($zip->open($archiveTmp) === true) {
                return [$zip, true];
            }
            @$zip->close();
            @unlink($archiveTmp);
            $state = $this->initialState();
        }
        if ($zip->open($archiveTmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('Création de l’archive impossible.');
        }
        return [$zip, false];
    }

    private function closeArchive(\ZipArchive $zip): void
    {
        if (!$zip->close()) {
            throw new BackupException('Fermeture de l’archive impossible.');
        }
    }

    /**
     * Traite une source. Retourne true si elle est entièrement collectée.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $state
     * @param array<string, int> $existing
     */
    private function processSource(\ZipArchive $zip, array $source, array &$state, array &$existing): bool
    {
        $type = (string) ($source['type'] ?? '');
        $current = &$state['current'];
        $stats = &$current['stats'];
        if (!is_array($stats)) {
            $stats = [];
        }
        if (!is_array($stats['warnings'] ?? null)) {
            $stats['warnings'] = [];
        }
        foreach (['skipped_symlinks', 'skipped_unreadable', 'collected_files', 'collected_bytes'] as $key) {
            if (!is_int($stats[$key] ?? null)) {
                $stats[$key] = 0;
            }
        }

        if ($type === 'dir') {
            $done = $this->addDirectoryStep($zip, $source, $state, $existing);
        } elseif ($type === 'database') {
            $report = $this->addDatabase($zip, $source, $state, $existing);
            $this->appendReport($state, $report);
            return true;
        } elseif ($type === 'imap' || $type === 'google_drive' || $type === 'google_search_console') {
            if (!isset($current['source_path'])) {
                if ($type === 'imap') {
                    $sync = (new ImapSource())->sync($source, $this->config->dataDir() . DIRECTORY_SEPARATOR . 'mirrors' . DIRECTORY_SEPARATOR . 'mail');
                } elseif ($type === 'google_drive') {
                    $sync = (new DriveSource())->sync($source, $this->config->dataDir() . DIRECTORY_SEPARATOR . 'mirrors' . DIRECTORY_SEPARATOR . 'drive');
                } else {
                    $destination = $this->tmpDir . DIRECTORY_SEPARATOR . 'gsc-' . (string) ($source['id'] ?? 'gsc');
                    $sync = (new GscSource())->fetch($source, $destination);
                    $current['extras'] = ['rows' => (int) ($sync['rows'] ?? 0)];
                }
                $current['source_path'] = (string) $sync['path'];
                $current['stats']['warnings'] = array_values(array_unique(array_merge(
                    is_array($current['stats']['warnings'] ?? null) ? $current['stats']['warnings'] : [],
                    is_array($sync['warnings'] ?? null) ? $sync['warnings'] : [],
                )));
            }
            $this->beat(true);
            $done = $this->addDirectoryStep($zip, $source, $state, $existing, (string) $current['source_path']);
        } else {
            throw new BackupException('Type de source inconnu : ' . $type . '.');
        }

        if (!$done) {
            return false;
        }

        $stats = &$current['stats'];
        $archivePath = (string) ($source['archive_path'] ?? '');
        $report = [
            'type' => $type,
            'id' => (string) ($source['id'] ?? ''),
            'label' => (string) ($source['label'] ?? ''),
            'archive_path' => $archivePath,
            'file_count' => (int) ($stats['collected_files'] ?? 0),
            'total_bytes' => (int) ($stats['collected_bytes'] ?? 0),
        ];
        if ($type === 'dir') {
            // Chemin absolu au moment de la sauvegarde : l'écran de restauration
            // le compare au chemin configuré actuel et refuse en cas d'écart.
            $report['path'] = (string) ($source['path'] ?? '');
        }
        $report['warnings'] = is_array($stats['warnings'] ?? null) ? $stats['warnings'] : [];
        $report['skipped_symlinks'] = (int) ($stats['skipped_symlinks'] ?? 0);
        $report['skipped_unreadable'] = (int) ($stats['skipped_unreadable'] ?? 0);
        if (is_array($current['extras'] ?? null)) {
            $report += $current['extras'];
        }
        $this->appendReport($state, $report);
        return true;
    }

    /**
     * @param array<string, mixed> $state
     * @param array<string, mixed> $report
     */
    private function appendReport(array &$state, array $report): void
    {
        // Le manifeste doit toujours décrire la source : une régression a déjà
        // produit des rapports de base sans type/id, illisibles au moment de
        // restaurer.
        if ((string) ($report['type'] ?? '') === '' || (string) ($report['id'] ?? '') === '') {
            throw new BackupException('Rapport de source incomplet : type ou identifiant manquant.');
        }
        $archivePath = (string) ($report['archive_path'] ?? '');
        $report['archive_path'] = $archivePath;
        $state['reports'][] = $report;
        $state['totals']['files'] = (int) ($state['totals']['files'] ?? 0) + (int) ($report['file_count'] ?? 0);
        $state['totals']['bytes'] = (int) ($state['totals']['bytes'] ?? 0) + (int) ($report['total_bytes'] ?? 0);
        if (($report['complete'] ?? true) === false) {
            $state['complete'] = false;
            // Remonter l'erreur (par exemple un export de base interrompu)
            // dans les avertissements de la tâche, pas seulement dans le
            // manifeste de l'archive.
            foreach (is_array($report['warnings'] ?? null) ? $report['warnings'] : [] as $warning) {
                if (is_string($warning) && $warning !== '' && !in_array($warning, $state['warnings'], true)) {
                    $state['warnings'][] = $warning;
                }
            }
        }
        $state['source_index'] = (int) ($state['source_index'] ?? 0) + 1;
        $state['current'] = null;
    }

    /**
     * Ajoute des fichiers d'un dossier avec un curseur reprenable.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $state
     * @param array<string, int> $existing
     */
    private function addDirectoryStep(\ZipArchive $zip, array $source, array &$state, array &$existing, ?string $pathOverride = null): bool
    {
        $current = &$state['current'];
        $stats = &$current['stats'];
        $path = $pathOverride ?? (string) ($source['path'] ?? '');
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
        $maxFile = is_int($maxFile) ? $maxFile : null;

        $hadCursor = is_array($current['walk'] ?? null) && is_array($current['walk']['stack'] ?? null);
        if (!$hadCursor) {
            $current['walk'] = [
                'stack' => [[
                    'abs' => $real,
                    'rel' => '',
                    'depth' => 0,
                    'offset' => 0,
                ]],
            ];
        }
        $stack = &$current['walk']['stack'];
        // Cache mémoire seulement : les noms ne sont pas persistés dans l'état
        // de la tâche (état minuscule, pas de limite de taille).
        $namesByDirectory = [];

        while ($stack !== []) {
            if ($this->stop) {
                return false;
            }
            if ($this->entriesProcessed > 0 && $this->shouldStop()) {
                $this->stop = true;
                return false;
            }
            $index = count($stack) - 1;
            $entry = &$stack[$index];
            $abs = (string) ($entry['abs'] ?? '');
            if (!array_key_exists($abs, $namesByDirectory)) {
                $names = @scandir($abs);
                if ($names === false) {
                    ++$stats['skipped_unreadable'];
                    unset($entry);
                    array_pop($stack);
                    continue;
                }
                $namesByDirectory[$abs] = $names;
            }
            $names = $namesByDirectory[$abs];
            $offset = (int) ($entry['offset'] ?? 0);
            if ($offset >= count($names)) {
                unset($entry);
                array_pop($stack);
                continue;
            }
            $name = (string) $names[$offset];
            $entry['offset'] = $offset + 1;
            $relBase = (string) ($entry['rel'] ?? '');
            $depth = (int) ($entry['depth'] ?? 0);
            unset($entry);
            ++$this->entriesProcessed;

            if ($name === '.' || $name === '..') {
                continue;
            }
            $rel = $relBase === '' ? $name : $relBase . '/' . $name;
            if ($this->matches($rel, $exclude)) {
                continue;
            }
            $child = $abs . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($child);
            if ($stat === false) {
                ++$stats['skipped_unreadable'];
                continue;
            }
            $mode = (int) $stat['mode'];
            $fileType = $mode & 0170000;
            if ($fileType === 0120000) {
                ++$stats['skipped_symlinks'];
                continue;
            }
            if ($fileType === 0040000) {
                if ($depth + 1 > 64) {
                    throw new BackupException('Arborescence trop profonde.');
                }
                $entryName = $archivePath === '' ? $rel : $archivePath . '/' . $rel;
                $dirEntry = $entryName . '/';
                if (!isset($existing[$dirEntry]) && !isset($existing[$entryName])) {
                    if (!$zip->addEmptyDir($entryName)) {
                        throw new BackupException('Ajout du dossier impossible : ' . $rel . '.');
                    }
                    $existing[$dirEntry] = 0;
                    $state['archive_entries'] = (int) ($state['archive_entries'] ?? 0) + 1;
                } elseif (isset($existing[$entryName]) && !isset($existing[$dirEntry])) {
                    $dirEntry = $entryName;
                }
                DirectoryModes::store($zip, $dirEntry, $mode & 0777);
                $stack[] = [
                    'abs' => $child,
                    'rel' => $rel,
                    'depth' => $depth + 1,
                    'offset' => 0,
                ];
                continue;
            }
            if ($include !== [] && !$this->matches($rel, $include)) {
                continue;
            }
            if ($fileType !== 0100000) {
                ++$stats['skipped_unreadable'];
                continue;
            }
            if (!is_readable($child)) {
                ++$stats['skipped_unreadable'];
                continue;
            }
            $size = (int) $stat['size'];
            if ($maxFile !== null && $size > $maxFile) {
                ++$stats['skipped_unreadable'];
                $this->addWarning($stats, 'Fichier ignoré (taille) : ' . $rel);
                continue;
            }
            $entryName = $archivePath === '' ? $rel : $archivePath . '/' . $rel;
            if (isset($existing[$entryName])) {
                // Reprise après arrêt brutal : l'entrée existe déjà dans le ZIP
                // mais n'a pas été comptée dans le dernier point de contrôle.
                if ($hadCursor) {
                    $stats['collected_files'] = (int) $stats['collected_files'] + 1;
                    $stats['collected_bytes'] = (int) $stats['collected_bytes'] + (int) $existing[$entryName];
                }
                continue;
            }
            if (!$zip->addFile($child, $entryName)) {
                throw new BackupException('Ajout du fichier impossible.');
            }
            $this->compressEntry($zip, $entryName);
            $existing[$entryName] = $size;
            $state['archive_entries'] = (int) ($state['archive_entries'] ?? 0) + 1;
            ++$this->chunkFiles;
            $this->chunkBytes += $size;
            $stats['collected_files'] = (int) $stats['collected_files'] + 1;
            $stats['collected_bytes'] = (int) $stats['collected_bytes'] + $size;
            $this->beat();
            if ($this->shouldStop()) {
                $this->stop = true;
                return false;
            }
        }
        return !$this->stop;
    }

    /** @param array<string, mixed> $stats */
    private function addWarning(array &$stats, string $warning): void
    {
        if (!is_array($stats['warnings'] ?? null)) {
            $stats['warnings'] = [];
        }
        if (in_array($warning, $stats['warnings'], true)) {
            return;
        }
        if (count($stats['warnings']) >= self::MAX_WARNINGS) {
            return;
        }
        $stats['warnings'][] = $warning;
    }

    private function shouldStop(): bool
    {
        if ($this->stop) {
            return true;
        }
        // En CLI / mode single_step, aucune limite : on construit tout d'un coup.
        if ($this->deadline === null) {
            return false;
        }
        if ($this->chunkFiles >= $this->maxFiles) {
            return true;
        }
        if ($this->chunkBytes >= $this->maxBytes) {
            return true;
        }
        return microtime(true) >= $this->deadline;
    }

    private function beat(bool $force = false): void
    {
        if ($this->heartbeat === null) {
            return;
        }
        $now = microtime(true);
        if (!$force && $now - $this->lastHeartbeat < 5.0) {
            return;
        }
        $this->lastHeartbeat = $now;
        ($this->heartbeat)();
    }

    /**
     * @param array<string, mixed> $state
     * @param array{enabled:bool,password:?string,key_id:?string} $encryption
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}
     */
    private function finalize(array $state, string $archiveTmp, array $encryption, ?callable $progress): array
    {
        if (!is_file($archiveTmp)) {
            throw new BackupException('Archive temporaire absente.');
        }
        if ($progress) {
            $progress('finalize', 'Finalisation de l’archive.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($archiveTmp) !== true) {
            throw new BackupException('Archive temporaire illisible.');
        }
        try {
            $manifestJson = $zip->getFromName('manifest.json');
            if (!is_string($manifestJson)) {
                $manifest = [
                    'format' => 'wm-backup', 'format_version' => 2, 'app_version' => Version::CURRENT,
                    'archive_id' => $this->jobId,
                    'group' => ['id' => $this->groupId, 'label' => (string) ($this->group['label'] ?? $this->groupId)],
                    'created_at' => (string) ($state['created_at'] ?? gmdate('c')),
                    'timezone' => $this->config->timezone(),
                    'encryption' => [
                        'enabled' => $encryption['enabled'],
                        'cipher' => $encryption['enabled'] ? ArchivePackage::CIPHER : 'none',
                        'key_id' => $encryption['key_id'],
                    ],
                    'sources' => is_array($state['reports'] ?? null) ? $state['reports'] : [],
                    'totals' => [
                        'files' => (int) ($state['totals']['files'] ?? 0),
                        'bytes' => (int) ($state['totals']['bytes'] ?? 0),
                    ],
                    'complete' => (bool) ($state['complete'] ?? true),
                    'directory_modes' => true,
                    'warnings' => is_array($state['warnings'] ?? null) ? $state['warnings'] : [],
                ];
                $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                if (!$zip->addFromString('manifest.json', $manifestJson)) {
                    throw new BackupException('Ajout du manifeste impossible.');
                }
                $this->compressEntry($zip, 'manifest.json');
            }
            if (!$zip->close()) {
                throw new BackupException('Fermeture de l’archive impossible.');
            }
        } catch (\Throwable $error) {
            @$zip->close();
            throw $error;
        }

        $this->verify($archiveTmp, $manifestJson);

        $name = $this->archiveName($this->groupId);
        $final = $this->config->archiveDir() . DIRECTORY_SEPARATOR . $name;
        Paths::directory($this->config->archiveDir());

        $payload = $archiveTmp;
        if ($encryption['enabled']) {
            $wrapped = $this->tmpDir . DIRECTORY_SEPARATOR . 'archive.wrapped.zip';
            ArchivePackage::wrap($archiveTmp, $wrapped, (string) $encryption['password']);
            ArchivePackage::verify($wrapped, (string) $encryption['password']);
            $payload = $wrapped;
        }

        $sha256 = hash_file('sha256', $payload);
        $size = filesize($payload);
        if ($sha256 === false || $size === false || $size <= 0) {
            throw new BackupException('Vérification de l’archive impossible.');
        }

        $this->publishArchive($payload, $final);
        @chmod($final, 0600);
        $sidecar = [
            'format' => 'wm-backup-meta', 'format_version' => 2, 'archive' => $name,
            'sha256' => $sha256, 'size' => $size, 'key_id' => $encryption['key_id'],
            'encrypted' => $encryption['enabled'], 'created_at' => (string) ($state['created_at'] ?? gmdate('c')),
            'group' => $this->groupId,
        ];
        $sidecar['hmac'] = hash_hmac('sha256', json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->backups->integrityKey());
        JsonFile::write($final . '.meta.json', $sidecar, 0600);
        $this->cleanup();

        $warnings = is_array($state['warnings'] ?? null) ? $state['warnings'] : [];
        $result = [
            'archive' => $name, 'path' => $final, 'sha256' => $sha256, 'size' => $size,
            'encrypted' => $encryption['enabled'], 'key_id' => $encryption['key_id'],
            'complete' => (bool) ($state['complete'] ?? true), 'warnings' => $warnings,
            'files' => (int) ($state['totals']['files'] ?? 0), 'bytes' => (int) ($state['totals']['bytes'] ?? 0),
        ];
        return [
            'done' => true, 'state' => $state, 'result' => $result,
            'phase' => 'done', 'progress' => $this->progressFor($state, count($state['reports'])),
        ];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, int>
     */
    private function progressFor(array $state, int $total): array
    {
        $phase = (string) ($state['phase'] ?? 'collect');
        $index = (int) ($state['source_index'] ?? 0);
        $current = is_array($state['current'] ?? null) ? $state['current'] : null;
        $stats = is_array($current['stats'] ?? null) ? $current['stats'] : [];
        $collectedFiles = (int) ($stats['collected_files'] ?? 0);
        $collectedBytes = (int) ($stats['collected_bytes'] ?? 0);

        if ($phase === 'finalize') {
            $percent = 95;
        } elseif ($phase === 'done') {
            $percent = 100;
        } else {
            $percent = 10 + (int) round(80 * min(1, $index / max(1, $total)));
        }

        return [
            'percent' => $percent,
            'bytes_done' => (int) ($state['totals']['bytes'] ?? 0) + $collectedBytes,
            'bytes_total' => 0,
            'items_done' => (int) ($state['totals']['files'] ?? 0) + $collectedFiles,
            'items_total' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $state
     * @param array<string, int> $existing
     * @return array<string, mixed>
     */
    private function addDatabase(\ZipArchive $zip, array $source, array &$state, array &$existing): array
    {
        $dir = $this->tmpDir . DIRECTORY_SEPARATOR . 'db-' . (string) ($source['id'] ?? 'db');
        $policy = $source['definer_policy'] ?? null;
        $dumper = new DatabaseDumper($source, $dir, is_string($policy) && in_array($policy, ['strip', 'current_user', 'preserve'], true) ? $policy : $this->backups->definerPolicy());
        $info = $dumper->dump(function (): void { $this->beat(); });
        $archiveBase = (string) ($source['archive_path'] ?? 'db');
        $files = glob($dir . DIRECTORY_SEPARATOR . '*') ?: [];
        foreach ($files as $file) {
            $name = basename($file);
            $entry = $archiveBase . '/' . $name;
            if (isset($existing[$entry])) {
                continue;
            }
            if (!$zip->addFile($file, $entry)) {
                throw new BackupException('Ajout de l’export de base impossible.');
            }
            $this->compressEntry($zip, $entry);
            $existing[$entry] = (int) (filesize($file) ?: 0);
            $state['archive_entries'] = (int) ($state['archive_entries'] ?? 0) + 1;
        }
        $bytes = 0;
        foreach ($files as $file) {
            $bytes += (int) (filesize($file) ?: 0);
        }
        return [
            'type' => 'database',
            'id' => (string) ($source['id'] ?? ''),
            'label' => (string) ($source['label'] ?? $source['id'] ?? 'database'),
            'archive_path' => $archiveBase,
            'file_count' => count($files), 'total_bytes' => $bytes,
            'complete' => (bool) ($info['complete'] ?? false),
            'tables' => (int) ($info['tables'] ?? 0), 'rows' => (int) ($info['rows'] ?? 0),
            'warnings' => $info['warnings'] ?? [],
        ];
    }

    private function compressEntry(\ZipArchive $zip, string $entry): void
    {
        if (!$zip->setCompressionName($entry, \ZipArchive::CM_DEFLATE)) {
            throw new BackupException('Compression ZIP impossible.');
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

    private function verify(string $path, string $manifestJson): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new BackupException('Archive produite illisible.');
        }
        try {
            $manifest = $zip->getFromName('manifest.json');
            if (!is_string($manifest) || $manifest !== $manifestJson) {
                throw new BackupException('Manifeste de vérification incohérent.');
            }
            if ($zip->numFiles < 1) {
                throw new BackupException('Archive vide.');
            }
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
            if (++$index > 5) {
                break;
            }
        }
        return $name;
    }

    /** @param list<string> $patterns */
    private function matches(string $path, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }
            $pattern = str_replace('**', '*', $pattern);
            if (fnmatch($pattern, $path, FNM_PATHNAME) || fnmatch($pattern, basename($path), FNM_PATHNAME)) {
                return true;
            }
        }
        return false;
    }

    private function cleanup(): void
    {
        if (!is_dir($this->tmpDir)) {
            return;
        }
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        @rmdir($this->tmpDir);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        @rmdir($dir);
    }
}
