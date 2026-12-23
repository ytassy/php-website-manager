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
 * La construction suit trois phases :
 *   1. analyse : estimation des fichiers et octets des sources `dir` ;
 *   2. collecte : ajout des entrées au ZIP avec un curseur reprenable ;
 *   3. finalisation : manifeste, contrôles, chiffrement et publication.
 *
 * Chaque appel à step() peut s'arrêter proprement à tout moment et l'état est
 * enregistré par l'appelant (BackupRunner) dans le fichier de la tâche.
 */
final class BackupArchiveBuilder
{
    private const SCHEMA = 3;
    private const MAX_WARNINGS = 20;
    private const HEARTBEAT_INTERVAL = 2.0;

    private readonly string $tmpDir;

    private ?float $deadline = null;
    private int $chunkFiles = 0;
    private int $chunkBytes = 0;
    private int $maxFiles = 20000;
    private int $maxBytes = 1073741824;
    private int $entriesProcessed = 0;
    private int $sourceTotal = 0;

    /** @var callable(array<string, int>):void|null */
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
     * @param callable(string, string, array<string, int>=):void|null $progress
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
     * Exécute une étape bornée (mode HTTP ou CLI par étapes) et renvoie l'état
     * à persister.
     *
     * @param array<string, mixed>|null $state
     * @param callable(string, string, array<string, int>=):void|null $progress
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

        // La finalisation ne dépend plus des limites de collecte : elle relit
        // l'archive temporaire et produit le fichier final.
        if (($state['phase'] ?? 'plan') === 'finalize') {
            return $this->finalize($state, $archiveTmp, $sources, $encryption, $progress);
        }

        $this->beginStep($deadline, $heartbeat, count($sources));

        // Phase 1 : analyse. Elle alimente la barre de progression et les
        // totaux affichés pendant la collecte.
        if (($state['phase'] ?? 'plan') === 'plan') {
            $paused = $this->planStep($state, $sources, $progress);
            if ($paused !== null) {
                return $paused;
            }
            $state['phase'] = 'collect';

            if ($this->deadlineReached()) {
                return $this->pausedResult($state, 'collect');
            }
        }

        // Phase 2 : collecte des sources dans l'archive temporaire.
        return $this->collectStep($state, $sources, $archiveTmp, $progress);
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
            'phase' => 'plan',
            'created_at' => gmdate('c'),
            'plan_index' => 0,
            'plans' => [],
            'plan_cursor' => null,
            'plan_current' => null,
            'source_index' => 0,
            'archive_entries' => 0,
            'local_sources' => [],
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

        if (!is_array($state['plans'])) {
            $state['plans'] = [];
        }
        if (!is_array($state['plan_cursor'])) {
            $state['plan_cursor'] = null;
        }
        if (!is_array($state['plan_current'])) {
            $state['plan_current'] = null;
        }
        if (!is_array($state['local_sources'])) {
            $state['local_sources'] = [];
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

    /** Prépare les limites et compteurs d'une nouvelle étape. */
    private function beginStep(?float $deadline, ?callable $heartbeat, int $sourceTotal): void
    {
        $this->deadline = $deadline;
        $this->heartbeat = $heartbeat;
        $this->sourceTotal = $sourceTotal;
        $this->chunkFiles = 0;
        $this->chunkBytes = 0;
        $this->entriesProcessed = 0;
        $this->maxFiles = $this->backups->filesPerStep();
        $this->maxBytes = $this->backups->bytesPerStep();
        $this->lastHeartbeat = 0.0;
    }

    /**
     * Analyse les sources `dir` pour connaître les volumes à traiter.
     * Le curseur permet de reprendre l'analyse entre deux étapes.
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

            // Les bases et miroirs distants n'ont pas de volume connu avant
            // collecte : ils avancent par source entière.
            if ($type !== 'dir') {
                $state['plans'][$index] = null;
                $state['plan_index'] = $index + 1;
                $state['plan_cursor'] = null;
                $state['plan_current'] = null;
                continue;
            }

            if (!is_array($state['plan_current'] ?? null)) {
                $state['plan_current'] = ['files' => 0, 'bytes' => 0];
            }

            try {
                $walker = BackupDirectoryWalker::open(
                    (string) ($source['path'] ?? ''),
                    $source,
                    is_array($state['plan_cursor'] ?? null) ? $state['plan_cursor'] : null,
                );
            } catch (BackupException) {
                // Chemin invalide : la collecte produira le message explicite.
                $state['plans'][$index] = null;
                $state['plan_index'] = $index + 1;
                $state['plan_cursor'] = null;
                $state['plan_current'] = null;
                continue;
            }

            if ($progress !== null) {
                $progress('plan', 'Analyse : ' . $label, $this->progressFor($state, $total));
            }

            $pause = fn (): bool => $this->deadlineReached();
            while (true) {
                $event = $walker->next($pause);

                if ($event === null) {
                    break;
                }
                if (($event['type'] ?? '') === 'pause') {
                    $state['plan_cursor'] = $walker->cursor();
                    return $this->pausedResult($state, 'plan');
                }
                if (($event['type'] ?? '') === 'file') {
                    $state['plan_current']['files'] = (int) ($state['plan_current']['files'] ?? 0) + 1;
                    $state['plan_current']['bytes'] = (int) ($state['plan_current']['bytes'] ?? 0) + (int) $event['size'];
                    $this->beat($state);
                }

                if ($this->deadlineReached()) {
                    $state['plan_cursor'] = $walker->cursor();
                    return $this->pausedResult($state, 'plan');
                }
            }

            $state['plans'][$index] = [
                'files' => (int) ($state['plan_current']['files'] ?? 0),
                'bytes' => (int) ($state['plan_current']['bytes'] ?? 0),
            ];
            $state['plan_index'] = $index + 1;
            $state['plan_cursor'] = null;
            $state['plan_current'] = null;

            if ($this->deadlineReached()) {
                return $this->pausedResult($state, 'plan');
            }
        }

        $state['phase'] = 'collect';
        return null;
    }

    /**
     * Collecte les sources dans l'archive temporaire avec reprise.
     *
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $sources
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}
     */
    private function collectStep(array &$state, array $sources, string $archiveTmp, ?callable $progress): array
    {
        $total = count($sources);
        $resume = (int) ($state['source_index'] ?? 0) > 0 || is_array($state['current'] ?? null);

        if (!$resume) {
            @unlink($archiveTmp);
        } elseif (!is_file($archiveTmp)) {
            // État orphelin : l'archive temporaire a disparu, on repart.
            $state = $this->initialState();
            $state['phase'] = 'collect';
            $resume = false;
        }

        [$zip, $resumed] = $this->openArchive($archiveTmp, $resume, $state);

        // Index des entrées déjà présentes, construit uniquement si le
        // compteur de l'état ne correspond plus au ZIP (arrêt brutal).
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

                if ($progress !== null) {
                    $progress('collect', 'Source ' . $label, $this->progressFor($state, $total));
                }

                if (!is_array($state['current'] ?? null)) {
                    $state['current'] = [
                        'type' => $type,
                        'id' => $id,
                        'label' => $label,
                        'archive_path' => (string) ($source['archive_path'] ?? ''),
                        'stats' => [
                            'warnings' => [],
                            'collected_files' => 0,
                            'collected_bytes' => 0,
                            'skipped_symlinks' => 0,
                            'skipped_unreadable' => 0,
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

                    // Source optionnelle en échec : on conserve ce qui a déjà
                    // été compté pour rester cohérent avec le contenu du ZIP.
                    $stats = is_array($state['current']['stats'] ?? null) ? $state['current']['stats'] : [];
                    $this->appendReport($state, [
                        'type' => $type,
                        'id' => $id,
                        'label' => $label,
                        'archive_path' => (string) ($source['archive_path'] ?? ''),
                        'file_count' => (int) ($stats['collected_files'] ?? 0),
                        'total_bytes' => (int) ($stats['collected_bytes'] ?? 0),
                        'complete' => false,
                        'warnings' => array_values(array_unique(array_merge(
                            ['Source optionnelle ignorée.'],
                            [$error->getMessage()],
                            is_array($stats['warnings'] ?? null) ? $stats['warnings'] : [],
                        ))),
                    ]);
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
            $this->beat($state, true);

            if (($state['phase'] ?? 'collect') === 'finalize') {
                return $this->pausedResult($state, 'finalize');
            }

            return $this->pausedResult($state, 'collect');
        } catch (\Throwable $error) {
            @$zip->close();
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $state
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}
     */
    private function pausedResult(array $state, string $phase): array
    {
        return [
            'done' => false,
            'state' => $state,
            'result' => null,
            'phase' => $phase,
            'progress' => $this->progressFor($state, $this->sourceTotal),
        ];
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
            $state['phase'] = 'collect';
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
            $this->appendReport($state, $this->addDatabase($zip, $source, $state, $existing));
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

                // Chemin local pour la vérification stricte des miroirs.
                $state['local_sources'][(string) ($source['id'] ?? '')] = (string) $current['source_path'];
            }

            $this->beat($state, true);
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
        // produit des rapports de base sans type/id, illisibles à la restauration.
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
     * Ajoute les fichiers d'un dossier avec le curseur du parcours.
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
        $hadCursor = is_array($current['walk'] ?? null);

        $walker = BackupDirectoryWalker::open(
            $path,
            $source,
            $hadCursor ? $current['walk'] : null,
        );

        $archivePath = (string) ($source['archive_path'] ?? '');
        $processed = 0;
        $completed = false;
        $pause = fn (): bool => $this->deadlineReached();

        while (true) {
            if ($processed > 0 && $this->shouldStop()) {
                break;
            }

            $event = $walker->next($pause);

            if ($event === null) {
                $completed = true;
                break;
            }
            if (($event['type'] ?? '') === 'pause') {
                break;
            }

            ++$processed;
            ++$this->entriesProcessed;

            if (($event['type'] ?? '') === 'dir') {
                $this->addDirectoryEntry($zip, $event, $archivePath, $existing, $state);
                continue;
            }

            if (($event['type'] ?? '') === 'file') {
                $this->addFileEntry($zip, $event, $archivePath, $existing, $stats, $state, $hadCursor);
                if ($this->shouldStop()) {
                    break;
                }
            }
        }

        $current['walk'] = $walker->cursor();
        $this->mergeSkipped($walker, $stats);

        return $completed;
    }

    /**
     * Ajoute l'entrée de dossier et son mode Unix au ZIP.
     *
     * @param array<string, mixed> $event
     * @param array<string, int> $existing
     * @param array<string, mixed> $state
     */
    private function addDirectoryEntry(\ZipArchive $zip, array $event, string $archivePath, array &$existing, array &$state): void
    {
        $relative = (string) $event['relative'];
        $entryName = $archivePath === '' ? $relative : $archivePath . '/' . $relative;
        $dirEntry = $entryName . '/';

        if (!isset($existing[$dirEntry]) && !isset($existing[$entryName])) {
            if (!$zip->addEmptyDir($entryName)) {
                throw new BackupException('Ajout du dossier impossible : ' . $relative . '.');
            }
            $existing[$dirEntry] = 0;
            $state['archive_entries'] = (int) ($state['archive_entries'] ?? 0) + 1;
        } elseif (isset($existing[$entryName]) && !isset($existing[$dirEntry])) {
            $dirEntry = $entryName;
        }

        DirectoryModes::store($zip, $dirEntry, (int) $event['permissions']);
    }

    /**
     * Ajoute un fichier au ZIP, ou le compte s'il existe déjà après un arrêt
     * brutal avant enregistrement du point de contrôle.
     *
     * @param array<string, mixed> $event
     * @param array<string, int> $existing
     * @param array<string, mixed> $stats
     * @param array<string, mixed> $state
     */
    private function addFileEntry(
        \ZipArchive $zip,
        array $event,
        string $archivePath,
        array &$existing,
        array &$stats,
        array &$state,
        bool $hadCursor,
    ): void {
        $relative = (string) $event['relative'];
        $entryName = $archivePath === '' ? $relative : $archivePath . '/' . $relative;

        if (isset($existing[$entryName])) {
            // L'entrée existe dans le ZIP mais n'était pas encore comptée dans
            // le dernier point de contrôle : on la compte avec sa taille réelle.
            if ($hadCursor) {
                $stats['collected_files'] = (int) $stats['collected_files'] + 1;
                $stats['collected_bytes'] = (int) $stats['collected_bytes'] + (int) $existing[$entryName];
            }
            return;
        }

        if (!$zip->addFile((string) $event['absolute'], $entryName)) {
            throw new BackupException('Ajout du fichier impossible.');
        }

        $this->compressEntry($zip, $entryName);
        $size = (int) $event['size'];
        $existing[$entryName] = $size;
        $state['archive_entries'] = (int) ($state['archive_entries'] ?? 0) + 1;

        ++$this->chunkFiles;
        $this->chunkBytes += $size;
        $stats['collected_files'] = (int) $stats['collected_files'] + 1;
        $stats['collected_bytes'] = (int) $stats['collected_bytes'] + $size;

        $this->beat($state);
    }

    /**
     * Reporte les éléments ignorés par le parcours dans les statistiques de la
     * source en cours.
     *
     * @param array<string, mixed> $stats
     */
    private function mergeSkipped(BackupDirectoryWalker $walker, array &$stats): void
    {
        $skipped = $walker->pullSkipped();
        $stats['skipped_symlinks'] = (int) ($stats['skipped_symlinks'] ?? 0) + (int) $skipped['symlinks'];
        $stats['skipped_unreadable'] = (int) ($stats['skipped_unreadable'] ?? 0) + (int) $skipped['unreadable'];

        foreach ($skipped['too_large'] as $relative) {
            $this->addWarning($stats, 'Fichier ignoré (taille) : ' . $relative);
        }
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
        // En CLI / mode single_step, aucune limite : tout est fait d'un coup.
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

    private function deadlineReached(): bool
    {
        return $this->deadline !== null && microtime(true) >= $this->deadline;
    }

    /**
     * Propage l'avancement courant au worker pour que la barre de progression
     * puisse bouger pendant une longue collecte.
     *
     * @param array<string, mixed>|null $state
     */
    private function beat(?array $state = null, bool $force = false): void
    {
        if ($this->heartbeat === null) {
            return;
        }

        $now = microtime(true);
        if (!$force && $now - $this->lastHeartbeat < self::HEARTBEAT_INTERVAL) {
            return;
        }

        $this->lastHeartbeat = $now;
        $progress = $state !== null ? $this->progressFor($state, $this->sourceTotal) : null;
        ($this->heartbeat)($progress);
    }

    /**
     * @param array<string, mixed> $state
     * @param list<array<string, mixed>> $sources
     * @param array{enabled:bool,password:?string,key_id:?string} $encryption
     * @return array{done:bool,state:array<string,mixed>,result:array<string,mixed>|null,phase:string,progress:array<string,int>}
     */
    private function finalize(array $state, string $archiveTmp, array $sources, array $encryption, ?callable $progress): array
    {
        if (!is_file($archiveTmp)) {
            throw new BackupException('Archive temporaire absente.');
        }

        if ($progress !== null) {
            $progress('finalize', 'Finalisation de l’archive.', $this->progressFor($state, count($sources)));
        }

        $zip = new \ZipArchive();
        if ($zip->open($archiveTmp) !== true) {
            throw new BackupException('Archive temporaire illisible.');
        }

        try {
            $verification = $this->backups->verification();
            $entries = BackupArchiveVerifier::fileEntries($zip);

            // Vérification stricte : relit les sources locales pour repérer un
            // fichier oublié pendant la collecte.
            if ($verification['strict']) {
                $startedAt = (int) (strtotime((string) ($state['created_at'] ?? '')) ?: time());
                $missing = BackupArchiveVerifier::strictMissing(
                    $entries,
                    $sources,
                    is_array($state['reports'] ?? null) ? $state['reports'] : [],
                    is_array($state['local_sources'] ?? null) ? $state['local_sources'] : [],
                    $startedAt,
                    $verification['recent_files'],
                );

                if ($missing['count'] > 0) {
                    $message = 'Vérification stricte : ' . $missing['count'] . ' fichier(s) absent(s) de l’archive';
                    if ($missing['samples'] !== []) {
                        $message .= ' (ex. ' . implode(', ', $missing['samples']) . ')';
                    }

                    if ($verification['on_missing'] === BackupArchiveVerifier::MISSING_WARN) {
                        $state['warnings'][] = $message;
                        $state['warnings'] = array_values(array_unique($state['warnings']));
                        $state['complete'] = false;
                    } else {
                        throw new BackupException($message);
                    }
                }
            }

            // Le manifeste est toujours reconstruit pour refléter les
            // avertissements éventuels de la vérification stricte.
            if ($zip->locateName('manifest.json') !== false) {
                $zip->deleteName('manifest.json');
            }

            $manifest = [
                'format' => 'wm-backup',
                'format_version' => 2,
                'app_version' => Version::CURRENT,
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

            if (!$zip->close()) {
                throw new BackupException('Fermeture de l’archive impossible.');
            }
        } catch (\Throwable $error) {
            @$zip->close();
            throw $error;
        }

        // Contrôle rapide toujours actif : manifeste, sources, doublons, totaux.
        BackupArchiveVerifier::quickVerify($archiveTmp, $manifestJson);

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
            'format' => 'wm-backup-meta',
            'format_version' => 2,
            'archive' => $name,
            'sha256' => $sha256,
            'size' => $size,
            'key_id' => $encryption['key_id'],
            'encrypted' => $encryption['enabled'],
            'created_at' => (string) ($state['created_at'] ?? gmdate('c')),
            'group' => $this->groupId,
        ];
        $sidecar['hmac'] = hash_hmac(
            'sha256',
            json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            $this->backups->integrityKey(),
        );
        JsonFile::write($final . '.meta.json', $sidecar, 0600);
        $this->cleanup();

        $warnings = is_array($state['warnings'] ?? null) ? $state['warnings'] : [];
        $result = [
            'archive' => $name,
            'path' => $final,
            'sha256' => $sha256,
            'size' => $size,
            'encrypted' => $encryption['enabled'],
            'key_id' => $encryption['key_id'],
            'complete' => (bool) ($state['complete'] ?? true),
            'warnings' => $warnings,
            'files' => (int) ($state['totals']['files'] ?? 0),
            'bytes' => (int) ($state['totals']['bytes'] ?? 0),
        ];

        return [
            'done' => true,
            'state' => $state,
            'result' => $result,
            'phase' => 'done',
            'progress' => $this->progressFor($state, count($state['reports'] ?? [])),
        ];
    }

    /**
     * Calcule la progression : analyse (0–10 %), collecte (10–90 %) puis
     * finalisation (95 %). Les sources sans volume connu avancent par source.
     *
     * @param array<string, mixed> $state
     * @return array<string, int>
     */
    private function progressFor(array $state, int $total): array
    {
        $phase = (string) ($state['phase'] ?? 'collect');
        $plans = is_array($state['plans'] ?? null) ? $state['plans'] : [];
        $current = is_array($state['current'] ?? null) ? $state['current'] : null;
        $stats = is_array($current['stats'] ?? null) ? $current['stats'] : [];
        $collectedFiles = (int) ($stats['collected_files'] ?? 0);
        $collectedBytes = (int) ($stats['collected_bytes'] ?? 0);

        // Totaux connus seulement quand toutes les sources ont été analysées.
        $filesTotal = 0;
        $bytesTotal = 0;
        $totalsKnown = $total > 0 && count($plans) >= $total;
        if ($totalsKnown) {
            for ($index = 0; $index < $total; ++$index) {
                if (!is_array($plans[$index] ?? null)) {
                    $totalsKnown = false;
                    break;
                }
                $filesTotal += (int) ($plans[$index]['files'] ?? 0);
                $bytesTotal += (int) ($plans[$index]['bytes'] ?? 0);
            }
        }

        if ($phase === 'plan') {
            $planned = (int) ($state['plan_index'] ?? 0);
            $percent = $total > 0 ? (int) round(10 * min(1, $planned / $total)) : 0;
        } elseif ($phase === 'finalize') {
            $percent = 95;
        } elseif ($phase === 'done') {
            $percent = 100;
        } else {
            $sourceIndex = (int) ($state['source_index'] ?? 0);
            $fraction = 0.0;
            $plan = is_array($plans[$sourceIndex] ?? null) ? $plans[$sourceIndex] : null;

            if ($plan !== null) {
                $plannedBytes = (int) ($plan['bytes'] ?? 0);
                $plannedFiles = (int) ($plan['files'] ?? 0);
                if ($plannedBytes > 0) {
                    $fraction = min(1, $collectedBytes / $plannedBytes);
                } elseif ($plannedFiles > 0) {
                    $fraction = min(1, $collectedFiles / $plannedFiles);
                } else {
                    $fraction = 1.0;
                }
            } elseif (($current['type'] ?? '') === 'database') {
                // Base de données : progression par table terminée.
                $db = is_array($current['db'] ?? null) ? $current['db'] : [];
                $tablesTotal = (int) ($db['tables_total'] ?? 0);
                if ($tablesTotal > 0) {
                    $fraction = min(1, (int) ($db['tables_done'] ?? 0) / $tablesTotal);
                }
            }

            $percent = 10 + (int) round(80 * min(1, ($sourceIndex + $fraction) / max(1, $total)));
        }

        return [
            'percent' => $percent,
            'bytes_done' => (int) ($state['totals']['bytes'] ?? 0) + $collectedBytes,
            'bytes_total' => $totalsKnown ? $bytesTotal : 0,
            'items_done' => (int) ($state['totals']['files'] ?? 0) + $collectedFiles,
            'items_total' => $totalsKnown ? $filesTotal : 0,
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
        $dumper = new DatabaseDumper(
            $source,
            $dir,
            is_string($policy) && in_array($policy, ['strip', 'current_user', 'preserve'], true)
                ? $policy
                : $this->backups->definerPolicy(),
        );

        // Expose la progression par table au heartbeat et à la barre.
        $state['current']['db'] = [
            'tables_done' => 0,
            'tables_total' => 0,
            'rows_done' => 0,
            'table' => null,
        ];
        $info = $dumper->dump(function (int $tablesDone, int $tablesTotal, int $rowsDone, ?string $table) use (&$state): void {
            if (!is_array($state['current'] ?? null)) {
                return;
            }
            $state['current']['db'] = [
                'tables_done' => $tablesDone,
                'tables_total' => $tablesTotal,
                'rows_done' => $rowsDone,
                'table' => $table,
            ];
            $this->beat($state);
        });

        $archiveBase = (string) ($source['archive_path'] ?? 'db');
        $files = glob($dir . DIRECTORY_SEPARATOR . '*') ?: [];

        foreach ($files as $file) {
            $entry = $archiveBase . '/' . basename($file);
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
            'file_count' => count($files),
            'total_bytes' => $bytes,
            'complete' => (bool) ($info['complete'] ?? false),
            'tables' => (int) ($info['tables'] ?? 0),
            'rows' => (int) ($info['rows'] ?? 0),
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
