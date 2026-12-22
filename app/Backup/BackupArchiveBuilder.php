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
 * La construction peut être découpée en étapes reprenables : chaque appel à
 * step() ajoute au plus quelques fichiers puis referme l'archive. L'état est
 * conservé par l'appelant (BackupRunner) dans le fichier de la tâche. Les
 * fichiers déjà présents dans le ZIP sont ignorés, ce qui rend la reprise
 * idempotente.
 */
final class BackupArchiveBuilder
{
    private readonly string $tmpDir;

    private ?float $deadline = null;
    private int $chunkFiles = 0;
    private int $chunkBytes = 0;
    private int $maxFiles = 200;
    private int $maxBytes = 67108864;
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
     * Construction complète en un seul appel (CLI, tests).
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
        if ($encryption['enabled'] && (!class_exists(\ZipArchive::class) || !defined('ZipArchive::EM_AES_256'))) {
            throw new BackupException('ZIP AES-256 indisponible.');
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
        $this->stop = false;
        $this->maxFiles = $this->backups->filesPerStep();
        $this->maxBytes = $this->backups->bytesPerStep();
        $this->lastHeartbeat = 0.0;

        $total = count($sources);

        // Phase d'analyse : compte les fichiers et les octets avant la collecte
        // pour que la progression soit proportionnelle, pas seulement par
        // source. En CLI (sans échéance), l'analyse est inutile : la
        // progression n'est pas affichée et on passe directement à la collecte.
        if (($state['phase'] ?? 'collect') === 'plan') {
            if ($deadline === null) {
                $state['plans'] = array_fill(0, $total, null);
                $state['plan_index'] = $total;
                $state['scan'] = null;
                $state['phase'] = 'collect';
            } else {
                $planned = $this->planStep($state, $sources, $progress);
                if ($planned !== null) {
                    return $planned;
                }
            }
        }

        $resume = (int) ($state['source_index'] ?? 0) > 0 || is_array($state['current'] ?? null);
        if (!$resume) {
            @unlink($archiveTmp);
        } elseif (!is_file($archiveTmp)) {
            // État orphelin : l'archive temporaire a disparu, on repart.
            $state = $this->initialState();
            $resume = false;
        }

        $zip = $this->openArchive($archiveTmp, $resume, $state);

        try {
            while ((int) $state['source_index'] < $total) {
                if ($this->shouldStop()) break;
                $index = (int) $state['source_index'];
                $source = $sources[$index];
                $type = (string) ($source['type'] ?? '');
                $id = (string) ($source['id'] ?? '');
                $label = (string) ($source['label'] ?? $id);
                if ($progress) $progress('collect', 'Source ' . $label);
                $this->beat(true);
                if (!is_array($state['current'] ?? null)) {
                    $state['current'] = [
                        'type' => $type,
                        'id' => $id,
                        'label' => $label,
                        'archive_path' => (string) ($source['archive_path'] ?? ''),
                        'stats' => ['warnings' => [], 'collected_files' => 0, 'collected_bytes' => 0],
                    ];
                }
                $completed = false;
                try {
                    $completed = $this->processSource($zip, $source, $state, $encryption);
                } catch (\Throwable $error) {
                    if (!(bool) ($source['optional'] ?? false)) throw $error;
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
                if (!$completed) break;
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
            'schema' => 1,
            'phase' => 'plan',
            'created_at' => gmdate('c'),
            'source_index' => 0,
            'plan_index' => 0,
            'plans' => [],
            'scan' => null,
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
        if (!is_array($state) || ($state['schema'] ?? 0) !== 1) return $this->initialState();
        $initial = $this->initialState();
        foreach ($initial as $key => $value) {
            if (!array_key_exists($key, $state)) $state[$key] = $value;
        }
        if (!is_array($state['reports'])) $state['reports'] = [];
        if (!is_array($state['warnings'])) $state['warnings'] = [];
        if (!is_array($state['totals'])) $state['totals'] = ['files' => 0, 'bytes' => 0];
        if (!is_array($state['current'])) $state['current'] = null;
        if (!is_array($state['plans'])) $state['plans'] = [];
        if (!is_int($state['plan_index'])) $state['plan_index'] = 0;
        if (!is_array($state['scan'])) $state['scan'] = null;
        return $state;
    }

    /**
     * Ouvre le ZIP existant pour une reprise, ou en crée un neuf.
     *
     * @param array<string, mixed> $state
     */
    private function openArchive(string $archiveTmp, bool $resume, array &$state): \ZipArchive
    {
        $zip = new \ZipArchive();
        if ($resume && is_file($archiveTmp)) {
            if ($zip->open($archiveTmp) === true) return $zip;
            @$zip->close();
            @unlink($archiveTmp);
            $state = $this->initialState();
            $state['phase'] = 'collect';
        }
        if ($zip->open($archiveTmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new BackupException('Création de l’archive impossible.');
        }
        return $zip;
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
     * @param array{enabled:bool,password:?string,key_id:?string} $encryption
     */
    private function processSource(\ZipArchive $zip, array $source, array &$state, array $encryption): bool
    {
        $type = (string) ($source['type'] ?? '');
        $current = &$state['current'];
        $password = $encryption['password'];
        $stats = &$current['stats'];
        if (!is_array($stats)) $stats = ['warnings' => []];
        if (!is_array($stats['warnings'] ?? null)) $stats['warnings'] = [];
        if (!is_int($stats['skipped_symlinks'] ?? null)) $stats['skipped_symlinks'] = 0;
        if (!is_int($stats['skipped_unreadable'] ?? null)) $stats['skipped_unreadable'] = 0;
        if (!is_int($stats['collected_files'] ?? null)) $stats['collected_files'] = 0;
        if (!is_int($stats['collected_bytes'] ?? null)) $stats['collected_bytes'] = 0;

        if ($type === 'dir') {
            $done = $this->addDirectoryStep($zip, $source, $password, $stats);
        } elseif ($type === 'database') {
            $report = $this->addDatabase($zip, $source, $password);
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
                $current['stats']['warnings'] = array_merge(
                    is_array($current['stats']['warnings'] ?? null) ? $current['stats']['warnings'] : [],
                    is_array($sync['warnings'] ?? null) ? $sync['warnings'] : [],
                );
            }
            $this->beat(true);
            $done = $this->addDirectoryStep(
                $zip,
                $source,
                $password,
                $stats,
                (string) $current['source_path'],
            );
        } else {
            throw new BackupException('Type de source inconnu : ' . $type . '.');
        }

        if (!$done) return false;

        $archivePath = (string) ($source['archive_path'] ?? '');
        $report = [
            'type' => $type,
            'id' => (string) ($source['id'] ?? ''),
            'label' => (string) ($source['label'] ?? ''),
            'archive_path' => $archivePath,
        ] + $this->archiveStats($zip, $archivePath);
        if ($type === 'dir') {
            // Chemin absolu au moment de la sauvegarde : l'écran de restauration
            // le compare au chemin configuré actuel et refuse en cas d'écart.
            $report['path'] = (string) ($source['path'] ?? '');
        }
        $report['warnings'] = is_array($stats['warnings'] ?? null) ? $stats['warnings'] : [];
        $report['skipped_symlinks'] = (int) ($stats['skipped_symlinks'] ?? 0);
        $report['skipped_unreadable'] = (int) ($stats['skipped_unreadable'] ?? 0);
        if (is_array($current['extras'] ?? null)) $report += $current['extras'];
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
     * Analyse une source de type dossier pour estimer le volume total.
     * Le curseur (pile de dossiers, offset par dossier) est conservé dans
     * l'état : l'analyse peut donc être reprise sur l'étape suivante.
     *
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $sources
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}|null
     */
    private function planStep(array &$state, array $sources, ?callable $progress): ?array
    {
        $total = count($sources);
        while ((int) ($state['plan_index'] ?? 0) < $total) {
            $index = (int) $state['plan_index'];
            $source = $sources[$index];
            $type = (string) ($source['type'] ?? '');
            $label = (string) ($source['label'] ?? $source['id'] ?? $index);

            if ($type !== 'dir') {
                // Volume inconnu avant collecte : progression par source.
                $state['plans'][$index] = null;
                $state['plan_index'] = $index + 1;
                $state['scan'] = null;
                if ($this->deadlineReached()) {
                    return [
                        'done' => false, 'state' => $state, 'result' => null,
                        'phase' => 'plan', 'progress' => $this->progressFor($state, $total),
                    ];
                }
                continue;
            }

            $scan = is_array($state['scan'] ?? null) && (int) ($state['scan']['source_index'] ?? -1) === $index
                ? $state['scan']
                : $this->beginScan($source, $index);
            if ($scan === null) {
                // Chemin invalide : la collecte produira le message explicite.
                $state['plans'][$index] = null;
                $state['plan_index'] = $index + 1;
                $state['scan'] = null;
                continue;
            }

            if ($progress) $progress('plan', 'Analyse : ' . $label);
            $this->beat(true);
            if (!$this->scanDirectoryStep($source, $scan)) {
                $state['scan'] = $scan;
                return [
                    'done' => false, 'state' => $state, 'result' => null,
                    'phase' => 'plan', 'progress' => $this->progressFor($state, $total),
                ];
            }
            $state['plans'][$index] = [
                'files' => (int) ($scan['files'] ?? 0),
                'bytes' => (int) ($scan['bytes'] ?? 0),
            ];
            $state['plan_index'] = $index + 1;
            $state['scan'] = null;
            if ($this->deadlineReached()) {
                return [
                    'done' => false, 'state' => $state, 'result' => null,
                    'phase' => 'plan', 'progress' => $this->progressFor($state, $total),
                ];
            }
        }

        $state['phase'] = 'collect';
        $state['scan'] = null;
        if ($progress) $progress('collect', 'Analyse terminée.');
        return null;
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>|null
     */
    private function beginScan(array $source, int $index): ?array
    {
        $path = (string) ($source['path'] ?? '');
        if ($path === '' || $path[0] !== DIRECTORY_SEPARATOR || str_contains($path, "\0") || is_link($path)) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real) || !is_readable($real)) {
            return null;
        }
        $names = @scandir($real);
        if ($names === false) {
            return null;
        }
        return [
            'source_index' => $index,
            'stack' => [[
                'abs' => $real,
                'rel' => '',
                'depth' => 0,
                'names' => $names,
                'offset' => 0,
            ]],
            'files' => 0,
            'bytes' => 0,
        ];
    }

    /**
     * Parcourt un dossier avec un curseur reprenable. Renvoie false quand
     * l'échéance de l'étape est atteinte ; l'appelant conserve alors le curseur.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $scan
     */
    private function scanDirectoryStep(array $source, array &$scan): bool
    {
        $exclude = is_array($source['exclude'] ?? null) ? $source['exclude'] : [];
        $include = is_array($source['include'] ?? null) ? $source['include'] : [];
        $maxFile = $source['max_file_bytes'] ?? null;
        $maxFile = is_int($maxFile) ? $maxFile : null;
        $processed = 0;

        while (is_array($scan['stack'] ?? null) && $scan['stack'] !== []) {
            if ($processed > 0 && $this->deadlineReached()) {
                return false;
            }
            $index = count($scan['stack']) - 1;
            $entry = $scan['stack'][$index];
            $offset = (int) ($entry['offset'] ?? 0);
            $names = is_array($entry['names'] ?? null) ? $entry['names'] : [];
            $name = $names[$offset] ?? null;
            if (!is_string($name)) {
                array_pop($scan['stack']);
                continue;
            }
            $entry['offset'] = $offset + 1;
            $scan['stack'][$index] = $entry;
            ++$processed;

            if ($name === '.' || $name === '..') {
                continue;
            }
            $abs = (string) $entry['abs'];
            $rel = (string) $entry['rel'];
            $depth = (int) $entry['depth'];
            $childRel = $rel === '' ? $name : $rel . '/' . $name;
            if ($this->matches($childRel, $exclude)) {
                continue;
            }
            $child = $abs . DIRECTORY_SEPARATOR . $name;
            if (is_link($child)) {
                continue;
            }
            if (is_dir($child)) {
                if ($depth >= 64) {
                    throw new BackupException('Arborescence trop profonde.');
                }
                $children = @scandir($child);
                if ($children === false) {
                    continue;
                }
                $scan['stack'][] = [
                    'abs' => $child,
                    'rel' => $childRel,
                    'depth' => $depth + 1,
                    'names' => $children,
                    'offset' => 0,
                ];
                continue;
            }
            if (!is_file($child) || !is_readable($child)) {
                continue;
            }
            if ($include !== [] && !$this->matches($childRel, $include)) {
                continue;
            }
            $size = (int) (filesize($child) ?: 0);
            if ($maxFile !== null && $size > $maxFile) {
                continue;
            }
            $scan['files'] = (int) ($scan['files'] ?? 0) + 1;
            $scan['bytes'] = (int) ($scan['bytes'] ?? 0) + $size;
            $this->beat();
        }
        return true;
    }

    private function deadlineReached(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }

    /**
     * Ajoute des fichiers d'un dossier jusqu'à la limite d'étape.
     *
     * @param array<string, mixed> $source
     * @param array<string, mixed> $stats
     */
    private function addDirectoryStep(\ZipArchive $zip, array $source, ?string $password, array &$stats, ?string $pathOverride = null): bool
    {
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
        $this->walkDirectory($zip, $real, '', $archivePath, $password, $exclude, $include, is_int($maxFile) ? $maxFile : null, $stats, 0);
        return !$this->stop;
    }

    /**
     * @param list<string> $exclude
     * @param list<string> $include
     * @param array<string, mixed> $stats
     */
    private function walkDirectory(\ZipArchive $zip, string $absolute, string $relative, string $archiveBase, ?string $password, array $exclude, array $include, ?int $maxFile, array &$stats, int $depth): void
    {
        if ($this->stop) return;
        if ($depth > 64) throw new BackupException('Arborescence trop profonde.');
        $names = @scandir($absolute);
        if ($names === false) {
            ++$stats['skipped_unreadable'];
            return;
        }
        foreach ($names as $name) {
            if ($this->isStopped()) return;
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
                $dirEntry = $entry . '/';
                if ($zip->locateName($dirEntry) === false) {
                    if ($zip->locateName($entry) !== false) {
                        $dirEntry = $entry;
                    } elseif (!$zip->addEmptyDir($entry)) {
                        throw new BackupException('Ajout du dossier impossible : ' . $rel . '.');
                    } else {
                        $dirEntry = $zip->locateName($entry . '/') !== false ? $entry . '/' : $entry;
                    }
                }
                $permissions = @fileperms($child);
                if ($permissions === false) {
                    throw new BackupException('Permissions du dossier illisibles : ' . $rel . '.');
                }
                DirectoryModes::store($zip, $dirEntry, $permissions);
                $this->walkDirectory($zip, $child, $rel, $archiveBase, $password, $exclude, $include, $maxFile, $stats, $depth + 1);
                if ($this->stop) return;
                continue;
            }
            if (!is_file($child) || !is_readable($child)) {
                ++$stats['skipped_unreadable'];
                continue;
            }
            if ($zip->locateName($entry) !== false) continue;
            $size = (int) (filesize($child) ?: 0);
            if ($maxFile !== null && $size > $maxFile) {
                ++$stats['skipped_unreadable'];
                $warning = 'Fichier ignoré (taille) : ' . $rel;
                if (!in_array($warning, $stats['warnings'], true)) $stats['warnings'][] = $warning;
                continue;
            }
            if (!$zip->addFile($child, $entry)) throw new BackupException('Ajout du fichier impossible.');
            $this->secureEntry($zip, $entry, $password);
            $this->chunkFiles++;
            $this->chunkBytes += $size;
            $stats['collected_files'] = (int) ($stats['collected_files'] ?? 0) + 1;
            $stats['collected_bytes'] = (int) ($stats['collected_bytes'] ?? 0) + $size;
            $this->beat();
            if ($this->shouldStop()) {
                $this->stop = true;
                return;
            }
        }
    }

    /** @return array{file_count:int,total_bytes:int} */
    private function archiveStats(\ZipArchive $zip, string $prefix): array
    {
        $prefix = trim($prefix, '/');
        $files = 0;
        $bytes = 0;
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat)) continue;
            $name = $stat['name'];
            if ($name === '' || str_ends_with($name, '/')) continue;
            if ($prefix !== '' && $name !== $prefix && !str_starts_with($name, $prefix . '/')) continue;
            ++$files;
            $bytes += $stat['size'];
        }
        return ['file_count' => $files, 'total_bytes' => $bytes];
    }

    private function isStopped(): bool
    {
        return $this->stop;
    }

    private function shouldStop(): bool
    {
        if ($this->stop) return true;
        // En CLI, aucune limite HTTP : on garde le comportement d'origine,
        // une seule collecte puis une fermeture du ZIP.
        if ($this->deadline === null) return false;
        if ($this->chunkFiles === 0 && $this->chunkBytes === 0) return false;
        if ($this->chunkFiles >= $this->maxFiles) return true;
        if ($this->chunkBytes >= $this->maxBytes) return true;
        return microtime(true) >= $this->deadline;
    }

    private function beat(bool $force = false): void
    {
        if ($this->heartbeat === null) return;
        $now = microtime(true);
        if (!$force && $now - $this->lastHeartbeat < 3.0) return;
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
        if (!is_file($archiveTmp)) throw new BackupException('Archive temporaire absente.');
        if ($progress) $progress('finalize', 'Finalisation de l’archive.');
        $zip = new \ZipArchive();
        if ($zip->open($archiveTmp) !== true) throw new BackupException('Archive temporaire illisible.');
        try {
            if ($encryption['password'] !== null) $zip->setPassword($encryption['password']);
            $manifestJson = $zip->getFromName('manifest.json');
            if (!is_string($manifestJson)) {
                $manifest = [
                    'format' => 'wm-backup', 'format_version' => 1, 'app_version' => Version::CURRENT,
                    'archive_id' => $this->jobId,
                    'group' => ['id' => $this->groupId, 'label' => (string) ($this->group['label'] ?? $this->groupId)],
                    'created_at' => (string) ($state['created_at'] ?? gmdate('c')),
                    'timezone' => $this->config->timezone(),
                    'encryption' => [
                        'enabled' => $encryption['enabled'],
                        'cipher' => $encryption['enabled'] ? 'zip-aes-256' : 'none',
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
                $this->secureEntry($zip, 'manifest.json', $encryption['password']);
            }
            if (!$zip->close()) throw new BackupException('Fermeture de l’archive impossible.');
        } catch (\Throwable $error) {
            @$zip->close();
            throw $error;
        }

        $sha256 = hash_file('sha256', $archiveTmp);
        $size = filesize($archiveTmp);
        if ($sha256 === false || $size === false || $size <= 0) {
            throw new BackupException('Vérification de l’archive impossible.');
        }
        $this->verify($archiveTmp, $manifestJson, $encryption['password']);

        $name = $this->archiveName($this->groupId);
        $final = $this->config->archiveDir() . DIRECTORY_SEPARATOR . $name;
        Paths::directory($this->config->archiveDir());
        $this->publishArchive($archiveTmp, $final);
        @chmod($final, 0600);
        $sidecar = [
            'format' => 'wm-backup-meta', 'format_version' => 1, 'archive' => $name,
            'sha256' => $sha256, 'size' => $size, 'key_id' => $encryption['key_id'],
            'encrypted' => $encryption['enabled'], 'created_at' => (string) ($state['created_at'] ?? gmdate('c')),
            'group' => $this->groupId,
        ];
        $sidecar['hmac'] = hash_hmac('sha256', json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->backups->integrityKey());
        JsonFile::write($final . '.meta.json', $sidecar, 0600);
        $this->cleanup();

        $reports = is_array($state['reports'] ?? null) ? $state['reports'] : [];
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

        if ($phase === 'plan') {
            $planned = (int) ($state['plan_index'] ?? 0);
            $percent = $total > 0 ? (int) round(10 * min(1, $planned / $total)) : 0;
        } elseif ($phase === 'finalize') {
            $percent = 95;
        } else {
            // Fraction de la source en cours : octets si l'analyse les connaît,
            // sinon fichiers. Les sources non analysables (base de données,
            // IMAP, Drive) avancent par source entière.
            $fraction = 0.0;
            $plans = is_array($state['plans'] ?? null) ? $state['plans'] : [];
            $plan = is_array($plans[$index] ?? null) ? $plans[$index] : null;
            if ($plan !== null) {
                $plannedBytes = (int) ($plan['bytes'] ?? 0);
                $plannedFiles = (int) ($plan['files'] ?? 0);
                if ($plannedBytes > 0) {
                    $fraction = min(1, $collectedBytes / $plannedBytes);
                } elseif ($plannedFiles > 0) {
                    $fraction = min(1, $collectedFiles / $plannedFiles);
                }
            }
            $percent = 10 + (int) round(80 * min(1, ($index + $fraction) / max(1, $total)));
        }

        $filesTotal = 0;
        $bytesTotal = 0;
        $known = false;
        if ($total > 0 && count((array) ($state['plans'] ?? [])) >= $total) {
            $known = true;
            $plans = (array) ($state['plans'] ?? []);
            for ($cursor = 0; $cursor < $total; ++$cursor) {
                $plan = $plans[$cursor] ?? null;
                if (!is_array($plan)) {
                    $known = false;
                    break;
                }
                $filesTotal += (int) ($plan['files'] ?? 0);
                $bytesTotal += (int) ($plan['bytes'] ?? 0);
            }
        }

        return [
            'percent' => $percent,
            'bytes_done' => (int) ($state['totals']['bytes'] ?? 0) + $collectedBytes,
            'bytes_total' => $known ? $bytesTotal : 0,
            'items_done' => (int) ($state['totals']['files'] ?? 0) + $collectedFiles,
            'items_total' => $known ? $filesTotal : 0,
        ];
    }

    /** @param array<string, mixed> $source
     *  @return array<string, mixed>
     */
    private function addDatabase(\ZipArchive $zip, array $source, ?string $password): array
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
            if ($zip->locateName($entry) !== false) continue;
            if (!$zip->addFile($file, $entry)) throw new BackupException('Ajout de l’export de base impossible.');
            $this->secureEntry($zip, $entry, $password);
        }
        $bytes = 0;
        foreach ($files as $file) $bytes += (int) (filesize($file) ?: 0);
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

    private function verify(string $path, string $manifestJson, ?string $password): void
    {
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
