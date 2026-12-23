<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use PDO;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Restauration locale progressive de fichiers et de bases. */
final class RestoreService
{
    private readonly string $restoresDir;
    /** @var list<string> */
    private readonly array $protectedPaths;

    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $this->restoresDir = $config->dataDir() . DIRECTORY_SEPARATOR . 'restores';
        Paths::directory($this->restoresDir);
        $archiveDir = rtrim($config->archiveDir(), DIRECTORY_SEPARATOR);
        $real = realpath($archiveDir);
        $this->protectedPaths = array_values(array_filter(
            array_unique([$real !== false ? rtrim($real, DIRECTORY_SEPARATOR) : $archiveDir]),
            static fn (string $path): bool => $path !== '',
        ));
    }

    /** @return array<string, mixed> */
    public function inspect(string $archiveName): array
    {
        $archive = $this->verifyArchive($archiveName);
        $manifest = $archive['manifest'];
        $groupId = is_array($manifest['group'] ?? null) ? (string) ($manifest['group']['id'] ?? '') : '';
        $sources = [];
        foreach ((array) ($manifest['sources'] ?? []) as $source) {
            if (!is_array($source)) {
                continue;
            }
            $id = (string) ($source['id'] ?? '');
            $type = (string) ($source['type'] ?? '');
            $configured = $this->configuredSource($groupId, $id);
            $configuredPath = $configured !== null ? trim((string) ($configured['path'] ?? '')) : '';
            // La source existe-t-elle encore dans la configuration du groupe,
            // avec le même type ?
            $source['configured'] = $configured !== null && (string) ($configured['type'] ?? '') === $type;
            $source['configured_path'] = $configuredPath !== '' ? $configuredPath : null;
            if ($type === 'dir') {
                $savedPath = trim((string) ($source['path'] ?? ''));
                $source['path_mismatch'] = $source['configured']
                    && $savedPath !== '' && $configuredPath !== ''
                    && !$this->samePath($savedPath, $configuredPath);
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
                        $this->assertRestoreTarget($configuredPath);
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

    /** @param array<string, mixed> $options
     *  @return array<string, mixed>
     */
    public function start(array $options, string $userId): array
    {
        $group = (string) ($options['group'] ?? '');
        $archiveName = (string) ($options['archive'] ?? '');
        $this->backups->group($group);
        $archive = $this->verifyArchive($archiveName, $group, (bool) ($options['allow_partial'] ?? false));
        $scope = is_array($options['scope'] ?? null) ? $options['scope'] : [];
        $files = $scope['files'] ?? null;
        $database = $scope['database'] ?? null;
        if (!is_array($files) && !is_array($database)) throw new BackupException('Aucune portée de restauration sélectionnée.');
        $filesOnlyAlternate = is_array($files) && (($files['mode'] ?? '') === 'alternate') && !is_array($database);
        if (!(bool) ($options['skip_safety'] ?? false) && !$filesOnlyAlternate && !$this->hasSafetyBackup($group, $archiveName)) {
            throw new BackupException('SAFETY_BACKUP_REQUIRED');
        }
        if (is_array($files)) {
            $sourceId = $files['source_id'] ?? null;
            if (!is_string($sourceId) || $sourceId === '') {
                throw new BackupException('Aucune source fichiers sélectionnée.');
            }
            $mode = (string) ($files['mode'] ?? 'overwrite');
            if (!in_array($mode, ['overwrite', 'alternate', 'mirror'], true)) {
                throw new BackupException('Mode de restauration fichiers invalide.');
            }
            $source = $this->sourceById($archive['manifest'], $sourceId);
            if ($source === null || (string) ($source['type'] ?? '') !== 'dir') {
                throw new BackupException('Source fichiers absente de l’archive.');
            }
            $entry = ['source_id' => $sourceId];
            if ($mode !== 'alternate') {
                // Cible = dossier source déclaré pour ce groupe. On refuse dès
                // que le dossier réellement sauvegardé ne lui correspond plus.
                $configured = $this->configuredSource($group, $sourceId);
                if ($configured === null || (string) ($configured['type'] ?? '') !== 'dir') {
                    throw new BackupException('Source fichiers absente de la configuration : restauration refusée.');
                }
                $savedPath = trim((string) ($source['path'] ?? ''));
                $configuredPath = trim((string) ($configured['path'] ?? ''));
                if ($configuredPath === '') {
                    throw new BackupException('Chemin source absent de la configuration.');
                }
                if ($savedPath === '') {
                    throw new BackupException('Chemin sauvegardé absent du manifeste : archive non supportée, recréez la sauvegarde.');
                }
                if (!$this->samePath($savedPath, $configuredPath)) {
                    throw new BackupException(sprintf(
                        'Le dossier sauvegardé (%s) diffère du dossier configuré (%s) : restauration refusée.',
                        $savedPath,
                        $configuredPath,
                    ));
                }
                $this->assertRestoreTarget($configuredPath);
                if (!(bool) ($options['confirm_target'] ?? false)) {
                    throw new BackupException('CONFIRM_TARGET_REQUIRED');
                }
                $entry['target_path'] = $configuredPath;
            }
            if ($mode === 'mirror') {
                $archivePath = trim((string) ($source['archive_path'] ?? ''), '/');
                if ($archivePath === '') {
                    throw new BackupException('Mode miroir refusé : archive_path absent dans le manifeste.');
                }
                if ((bool) ($archive['manifest']['complete'] ?? false) !== true || (bool) ($source['complete'] ?? true) !== true) {
                    throw new BackupException('Mode miroir refusé : archive ou source incomplète.');
                }
                if ((int) ($source['skipped_unreadable'] ?? 0) > 0 || (int) ($source['skipped_symlinks'] ?? 0) > 0) {
                    throw new BackupException('Mode miroir refusé : la sauvegarde a ignoré des fichiers ou liens.');
                }
                if (!(bool) ($options['confirm_mirror'] ?? false)) {
                    throw new BackupException('MIRROR_CONFIRMATION_REQUIRED');
                }
            }
            $files = ['mode' => $mode, 'sources' => [$entry]];
        }
        if (is_array($database)) {
            $sourceId = $database['source_id'] ?? null;
            if (!is_string($sourceId) || $sourceId === '') {
                throw new BackupException('Aucune source base sélectionnée.');
            }
            $source = $this->sourceById($archive['manifest'], $sourceId);
            if ($source === null || (string) ($source['type'] ?? '') !== 'database') {
                throw new BackupException('Source base absente de l’archive.');
            }
            $this->databaseSourceConfig($group, $sourceId);
            $database = ['sources' => [['source_id' => $sourceId]]];
        }
        $id = $this->uuid();
        $session = [
            'schema' => 1, 'id' => $id, 'user_id' => $userId, 'group' => $group,
            'created_at' => gmdate('c'), 'updated_at' => gmdate('c'),
            'expires_at' => gmdate('c', time() + 86400), 'archive' => [
                'name' => $archiveName, 'sha256' => $archive['sha256'], 'size' => $archive['size'],
                'key_id' => $archive['key_id'], 'encrypted' => $archive['encrypted'], 'manifest' => $archive['manifest'],
            ],
            'scope' => array_filter(['files' => $files, 'database' => $database]), 'phase' => 'prepared',
            'progress' => ['files_done' => 0, 'files_total' => 0, 'tables_done' => 0, 'rows_done' => 0],
            'zip_cursor' => 0, 'files_index' => 0, 'removed' => 0, 'error' => null, 'warnings' => [],
            'workdir' => $this->restoresDir . DIRECTORY_SEPARATOR . $id,
        ];
        Paths::directory($session['workdir']);
        $this->save($session);
        return $this->publicSession($session);
    }

    /** @return array<string, mixed> */
    public function step(string $id): array
    {
        $session = $this->load($id);
        if (in_array($session['phase'], ['done', 'failed', 'cancelled'], true)) return $this->publicSession($session);
        $handle = @fopen($this->restoresDir . DIRECTORY_SEPARATOR . $id . '.lock', 'c');
        if ($handle !== false) {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); throw new BackupException('Restauration déjà en cours.'); }
        }
        try {
            $session['phase'] = $session['phase'] === 'prepared' ? 'files' : $session['phase'];
            if (!isset($session['scope']['files']) && $session['phase'] === 'files') $session['phase'] = 'database';
            if ($session['phase'] === 'files') $this->stepFiles($session);
            elseif ($session['phase'] === 'database') $this->stepDatabase($session);
            else $session['phase'] = 'done';
            $session['updated_at'] = gmdate('c');
            $this->save($session);
            return $this->publicSession($session);
        } catch (\Throwable $error) {
            $session['phase'] = 'failed';
            $session['error'] = $error->getMessage();
            $session['updated_at'] = gmdate('c');
            $this->save($session);
            return $this->publicSession($session);
        } finally {
            if (is_resource($handle)) { flock($handle, LOCK_UN); fclose($handle); }
        }
    }

    /** @return array<string, mixed> */
    public function cancel(string $id): array
    {
        $session = $this->load($id);
        if (in_array($session['phase'], ['done'], true)) return $this->publicSession($session);
        $session['phase'] = 'cancelled';
        $session['updated_at'] = gmdate('c');
        $this->save($session);
        return $this->publicSession($session);
    }

    /** @return list<array<string, mixed>> */
    public function list(int $limit = 30): array
    {
        $items = [];
        foreach (glob($this->restoresDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $path) {
            try {
                $session = JsonFile::read($path, 1048576);
                $items[] = $this->publicSession($session);
            } catch (\Throwable) {}
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        return array_slice($items, 0, $limit);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        return $this->publicSession($this->load($id));
    }

    /** @param array<string, mixed> $session */
    private function stepFiles(array &$session): void
    {
        $files = $session['scope']['files'];
        $mode = (string) ($files['mode'] ?? 'overwrite');
        $mirror = $mode === 'mirror';
        $sourcesScope = is_array($files['sources'] ?? null) ? $files['sources'] : [];
        if ($sourcesScope === []) throw new BackupException('Aucune source fichiers sélectionnée.');
        $manifest = $session['archive']['manifest'];

        $archive = $this->openZip($session, $this->archivePassword($session['archive']));
        try {
            // Plages d'entrées par source, calculées une seule fois : plusieurs
            // dossiers peuvent ainsi être restaurés dans la même session avec
            // un curseur propre à chaque source.
            if (!isset($sourcesScope[0]['end'])) {
                foreach ($sourcesScope as $position => $entry) {
                    $source = $this->sourceById($manifest, (string) $entry['source_id']);
                    if ($source === null) throw new BackupException('Source fichiers absente.');
                    $prefix = rtrim((string) ($source['archive_path'] ?? ''), '/') . '/';
                    $start = null;
                    $end = 0;
                    for ($i = 0; $i < $archive->numFiles; ++$i) {
                        $name = $archive->getNameIndex($i);
                        if (!is_string($name) || !str_starts_with($name, $prefix)) continue;
                        if ($start === null) $start = $i;
                        $end = $i + 1;
                    }
                    $sourcesScope[$position]['start'] = $start ?? 0;
                    $sourcesScope[$position]['end'] = $start === null ? 0 : $end;
                }
                $session['scope']['files']['sources'] = $sourcesScope;
                $total = 0;
                foreach ($sourcesScope as $entry) {
                    $total += max(0, (int) $entry['end'] - (int) $entry['start']);
                }
                $session['progress']['files_total'] = $total;
            }

            $filesPerStep = $this->filesPerStep();
            $count = count($sourcesScope);
            $index = (int) ($session['files_index'] ?? 0);
            $processed = 0;

            while ($index < $count && $processed < $filesPerStep) {
                $entry = $sourcesScope[$index];
                $source = $this->sourceById($manifest, (string) $entry['source_id']);
                if ($source === null) throw new BackupException('Source fichiers absente.');
                $prefix = rtrim((string) ($source['archive_path'] ?? ''), '/') . '/';
                $start = (int) ($entry['start'] ?? 0);
                $end = (int) ($entry['end'] ?? 0);
                $targetBase = $this->filesTarget($session, $mode, $source, $entry);

                if ((int) ($session['zip_cursor'] ?? 0) < $start) {
                    $session['zip_cursor'] = $start;
                }
                while ((int) $session['zip_cursor'] < $end && $processed < $filesPerStep) {
                    $i = (int) $session['zip_cursor'];
                    $name = $archive->getNameIndex($i);
                    if (!is_string($name) || !str_starts_with($name, $prefix)) {
                        $session['zip_cursor'] = $i + 1;
                        continue;
                    }
                    $relative = substr($name, strlen($prefix));
                    $relative = str_replace('\\', '/', $relative);
                    if ($relative === '' || str_starts_with($relative, '/') || str_contains('/' . $relative . '/', '/../')) {
                        throw new BackupException('Chemin d’archive interdit.');
                    }
                    $stat = $archive->statIndex($i);
                    $opsys = 0;
                    $attributes = 0;
                    if ($archive->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === 3 && (($attributes >> 16) & 0170000) === 0120000) {
                        throw new BackupException('Lien symbolique refusé dans l’archive.');
                    }
                    $target = $targetBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                    if (str_ends_with($relative, '/')) $target = rtrim($target, DIRECTORY_SEPARATOR);
                    $this->assertSafeParents($targetBase, $relative);
                    if (str_ends_with($relative, '/')) {
                        if ($mirror && (is_link($target) || (file_exists($target) && !is_dir($target)))) {
                            $session['removed'] = (int) ($session['removed'] ?? 0) + $this->removePath($target);
                        }
                        if (!@mkdir($target, 0755, true) && !is_dir($target)) throw new BackupException('Création du dossier impossible : ' . $relative . '.');
                    } else {
                        $parent = dirname($target);
                        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) throw new BackupException('Création du dossier parent impossible : ' . $relative . '.');
                        if ($mirror && (is_link($target) || (file_exists($target) && is_dir($target)))) {
                            $session['removed'] = (int) ($session['removed'] ?? 0) + $this->removePath($target);
                        } elseif (is_link($target) || (file_exists($target) && is_dir($target))) {
                            throw new BackupException('Cible de fichier invalide.');
                        }
                        $contents = $archive->getFromIndex($i);
                        if (!is_string($contents)) throw new BackupException('Lecture de l’entrée ZIP impossible.');
                        AtomicFile::write($target, $contents, (($attributes >> 16) & 0777) ?: 0644);
                        if (isset($stat['mtime'])) @touch($target, (int) $stat['mtime']);
                    }
                    $session['zip_cursor'] = $i + 1;
                    ++$processed;
                    ++$session['progress']['files_done'];
                }

                if ((int) $session['zip_cursor'] >= $end) {
                    $this->finishFilesSource($session, $archive, $targetBase, $mirror, $prefix);
                    ++$index;
                    $session['files_index'] = $index;
                    if ($index < $count) {
                        $session['zip_cursor'] = (int) ($sourcesScope[$index]['start'] ?? 0);
                    } else {
                        $session['zip_cursor'] = $archive->numFiles;
                    }
                }
            }

            if ($index >= $count) {
                $session['progress']['files_done'] = (int) ($session['progress']['files_total'] ?? $session['progress']['files_done']);
                $session['phase'] = isset($session['scope']['database']) ? 'database' : 'done';
            }
        } finally {
            $archive->close();
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $source
     * @param array<string, mixed> $entry
     */
    private function filesTarget(array $session, string $mode, array $source, array $entry): string
    {
        if ($mode === 'alternate') {
            $target = $session['workdir'] . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . (string) $source['id'];
            Paths::directory($target);
            return $target;
        }
        // Recalcul serveur : une configuration modifiée entre-temps ne doit
        // jamais rediriger l'écriture vers un autre dossier.
        $targetBase = $this->configuredSourcePath((string) $session['group'], (string) ($source['id'] ?? ''));
        if ($targetBase === '') throw new BackupException('Source fichiers absente de la configuration.');
        if (!isset($entry['target_path']) || !$this->samePath((string) $entry['target_path'], $targetBase)) {
            throw new BackupException('La cible de restauration ne correspond plus au dossier source configuré.');
        }
        $this->assertRestoreTarget($targetBase);
        if ((string) ($session['scope']['files']['mode'] ?? '') === 'mirror') {
            if ((bool) ($session['archive']['manifest']['complete'] ?? false) !== true
                || (bool) ($source['complete'] ?? true) !== true
                || (int) ($source['skipped_unreadable'] ?? 0) > 0
                || (int) ($source['skipped_symlinks'] ?? 0) > 0) {
                throw new BackupException('Mode miroir refusé : archive ou source incomplète.');
            }
        }
        return $targetBase;
    }

    /** @param array<string, mixed> $session */
    private function finishFilesSource(array &$session, \ZipArchive $archive, string $targetBase, bool $mirror, string $prefix): void
    {
        if ($mirror) {
            $expected = $this->expectedEntries($archive, $prefix);
            if ($expected === []) {
                throw new BackupException('Mode miroir refusé : aucune entrée de cette source dans l’archive.');
            }
            $session['removed'] = (int) ($session['removed'] ?? 0) + $this->pruneMirror($targetBase, $expected);
        }
        if ($this->directoryModesEnabled() && (bool) ($session['archive']['manifest']['directory_modes'] ?? false)) {
            DirectoryModes::apply($targetBase, DirectoryModes::collect($archive, $prefix));
        }
    }

    /**
     * Entrées attendues de la source, pour le mode miroir.
     *
     * @return array<string, string> chemin relatif => 'file' | 'dir'
     */
    private function expectedEntries(\ZipArchive $archive, string $prefix): array
    {
        $expected = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = $archive->getNameIndex($i);
            if (!is_string($name) || !str_starts_with($name, $prefix)) continue;
            $relative = str_replace('\\', '/', substr($name, strlen($prefix)));
            if ($relative === '') continue;
            if (str_contains($relative, "\0") || str_starts_with($relative, '/') || str_contains('/' . $relative . '/', '/../')) {
                throw new BackupException('Chemin d’archive interdit.');
            }
            $isDir = str_ends_with($relative, '/');
            $relative = rtrim($relative, '/');
            if ($relative === '') continue;
            $expected[$relative] = $isDir ? 'dir' : 'file';
            $parent = dirname($relative);
            while ($parent !== '.' && $parent !== '/') {
                $expected[$parent] = 'dir';
                $parent = dirname($parent);
            }
        }
        return $expected;
    }

    /**
     * Dossier d'archives ZIP : jamais supprimé, ni ses ancêtres, ni son contenu.
     */
    private function isProtectedPath(string $path): bool
    {
        $path = rtrim($path, DIRECTORY_SEPARATOR);
        if ($path === '') return true;
        foreach ($this->protectedPaths as $protected) {
            if ($path === $protected
                || str_starts_with($path . DIRECTORY_SEPARATOR, $protected . DIRECTORY_SEPARATOR)
                || str_starts_with($protected . DIRECTORY_SEPARATOR, $path . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, string> $expected */
    private function pruneMirror(string $base, array $expected): int
    {
        return $this->pruneDirectory($base, '', $expected);
    }

    /**
     * Supprime les entrées qui ne figurent pas dans l'archive.
     *
     * @param array<string, string> $expected
     */
    private function pruneDirectory(string $base, string $relative, array $expected): int
    {
        $dir = $relative === '' ? $base : $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $names = @scandir($dir);
        if ($names === false) throw new BackupException('Dossier cible illisible : ' . ($relative === '' ? '.' : $relative) . '.');
        $removed = 0;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $childRelative = $relative === '' ? $name : $relative . '/' . $name;
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if ($this->isProtectedPath($path)) continue;
            $type = $expected[$childRelative] ?? null;
            if (is_link($path)) {
                // Aucune archive ne contient de lien symbolique : un lien sur la
                // cible est toujours un intrus et n'est jamais suivi.
                if ($type === null) {
                    if (!@unlink($path)) throw new BackupException('Suppression impossible : ' . $childRelative . '.');
                    ++$removed;
                }
                continue;
            }
            if (is_dir($path)) {
                if ($type !== 'dir') {
                    $removed += $this->removePath($path);
                } else {
                    $removed += $this->pruneDirectory($base, $childRelative, $expected);
                }
                continue;
            }
            if ($type !== 'file') {
                if (!@unlink($path)) throw new BackupException('Suppression impossible : ' . $childRelative . '.');
                ++$removed;
            }
        }
        return $removed;
    }

    /** Supprime un fichier, un lien ou une arborescence sans suivre les liens. */
    private function removePath(string $path): int
    {
        if ($this->isProtectedPath($path)) {
            throw new BackupException('Suppression refusée : dossier des archives protégé.');
        }
        if (is_link($path) || !is_dir($path)) {
            if (!@unlink($path)) throw new BackupException('Suppression impossible.');
            return 1;
        }
        // Autoriser la suppression du contenu d'un dossier déjà en lecture seule.
        @chmod($path, 0700);
        $names = @scandir($path);
        if ($names === false) throw new BackupException('Dossier cible illisible.');
        $removed = 1;
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') continue;
            $removed += $this->removePath($path . DIRECTORY_SEPARATOR . $name);
        }
        if (!@rmdir($path)) throw new BackupException('Suppression du dossier impossible.');
        return $removed;
    }

    /** @param array<string, mixed> $session */
    private function stepDatabase(array &$session): void
    {
        if (!isset($session['db']['sources'])) {
            $this->prepareDatabase($session);
            return;
        }
        $deadline = $this->deadline();
        $count = count($session['db']['sources']);
        $index = (int) ($session['db']['index'] ?? 0);

        while ($index < $count) {
            $dbSource = &$session['db']['sources'][$index];
            $source = $this->databaseSourceConfig($session['group'], (string) $dbSource['source_id']);
            $pdo = $this->connect($source);
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            try {
                while ((int) $dbSource['table_index'] < count($dbSource['tables']) && microtime(true) < $deadline) {
                    $position = (int) $dbSource['table_index'];
                    $this->restoreTable($session, $pdo, $dbSource, $position, $deadline);
                    if (($dbSource['tables'][$position]['state'] ?? '') === 'done') {
                        ++$dbSource['table_index'];
                        ++$session['progress']['tables_done'];
                        $this->save($session);
                    }
                }
                if ((int) $dbSource['table_index'] < count($dbSource['tables'])) {
                    unset($dbSource);
                    return; // budget épuisé : reprise à l'étape suivante
                }
                foreach (($dbSource['objects'] ?? []) as $object) {
                    $sql = base64_decode((string) ($object['sql'] ?? ''), true);
                    if (is_string($sql) && $sql !== '') $pdo->exec($sql);
                }
            } finally {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            }
            unset($dbSource);
            ++$index;
            $session['db']['index'] = $index;
            $this->save($session);
            if (microtime(true) >= $deadline) return;
        }

        $session['phase'] = 'done';
    }

    /** @param array<string, mixed> $session */
    private function prepareDatabase(array &$session): void
    {
        $archive = $this->openZip($session, $this->archivePassword($session['archive']));
        try {
            $sources = [];
            $tablesTotal = 0;
            foreach ($session['scope']['database']['sources'] as $entry) {
                $state = $this->prepareDatabaseSource($session, $archive, (string) $entry['source_id']);
                $tablesTotal += count($state['tables']);
                $sources[] = $state;
            }
            $session['db'] = ['index' => 0, 'sources' => $sources];
            $session['progress']['tables_total'] = $tablesTotal;
        } finally {
            $archive->close();
        }
    }

    /** @param array<string, mixed> $session
     *  @return array<string, mixed>
     */
    private function prepareDatabaseSource(array &$session, \ZipArchive $archive, string $sourceId): array
    {
        $manifest = $session['archive']['manifest'];
        $source = $this->sourceById($manifest, $sourceId);
        if ($source === null || (string) ($source['type'] ?? '') !== 'database') {
            throw new BackupException('Source base absente : ' . $sourceId . '.');
        }
        $base = rtrim((string) ($source['archive_path'] ?? ''), '/');
        $jsonl = $archive->getFromName($base . '/database.jsonl');
        $indexJson = $archive->getFromName($base . '/restore-index.json');
        $info = $archive->getFromName($base . '/info.json');
        if (!is_string($jsonl) || !is_string($indexJson)) throw new BackupException('Export JSONL ou index de restauration absent.');
        $databaseInfo = json_decode(is_string($info) ? $info : '', true);
        if (is_array($databaseInfo) && ($databaseInfo['complete'] ?? true) !== true) {
            throw new BackupException('Export de base incomplet.');
        }
        $index = json_decode($indexJson, true);
        if (!is_array($index) || ($index['format'] ?? '') !== 'wm-db-restore-index') throw new BackupException('Index de restauration invalide.');
        if (!hash_equals((string) ($index['jsonl_sha256'] ?? ''), hash('sha256', $jsonl))) throw new BackupException('SHA-256 du JSONL invalide.');
        $workdir = $session['workdir'] . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . $sourceId;
        Paths::directory($workdir);
        $jsonlPath = $workdir . DIRECTORY_SEPARATOR . 'database.jsonl';
        AtomicFile::write($jsonlPath, $jsonl, 0600);
        AtomicFile::write($workdir . DIRECTORY_SEPARATOR . 'restore-index.json', $indexJson, 0600);
        $handle = fopen($jsonlPath, 'rb');
        if ($handle === false) throw new BackupException('JSONL illisible.');
        $tables = [];
        $objects = [];
        $offset = 0;
        $current = null;
        while (($line = fgets($handle)) !== false) {
            $start = $offset;
            $offset += strlen($line);
            $record = json_decode(trim($line), true);
            if (!is_array($record)) continue;
            if (($record['type'] ?? '') === 'table') {
                $current = count($tables);
                $tables[] = [
                    'name' => (string) ($record['name'] ?? ''),
                    'columns' => is_array($record['columns'] ?? null) ? $record['columns'] : [],
                    'sql' => (string) ($record['sql'] ?? ''),
                    'header_offset' => $start,
                    'rows_offset' => $offset,
                    'row_count' => 0,
                    'rows_done' => 0,
                    'state' => 'pending',
                ];
            } elseif (($record['type'] ?? '') === 'row' && $current !== null) {
                ++$tables[$current]['row_count'];
            } elseif (($record['type'] ?? '') === 'object') {
                $objects[] = ['sql' => (string) ($record['sql'] ?? '')];
            }
        }
        fclose($handle);
        return [
            'source_id' => $sourceId,
            'jsonl' => $jsonlPath,
            'tables' => $tables,
            'objects' => $objects,
            'table_index' => 0,
        ];
    }

    /** @param array<string, mixed> $session
     *  @param array<string, mixed> $dbSource
     */
    private function restoreTable(array &$session, PDO $pdo, array &$dbSource, int $index, float $deadline): void
    {
        $table = &$dbSource['tables'][$index];
        $name = (string) ($table['name'] ?? '');
        $quoted = '`' . str_replace('`', '``', $name) . '`';
        if (($table['state'] ?? 'pending') === 'pending') {
            $sql = base64_decode((string) ($table['sql'] ?? ''), true);
            if (!is_string($sql) || $name === '') throw new BackupException('Définition de table invalide.');
            $pdo->exec('DROP TABLE IF EXISTS ' . $quoted);
            $pdo->exec($sql);
            $table['state'] = 'loading';
            $table['rows_done'] = 0;
            $this->save($session);
        }
        $columns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
        $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
        if ($count > (int) $table['rows_done']) {
            // Le COUNT cible est la source de vérité : un commit peut précéder
            // l'écriture de la session.
            $table['rows_done'] = $count;
        }
        if ((int) $table['rows_done'] >= (int) $table['row_count']) {
            if ($count !== (int) $table['row_count']) throw new BackupException('Nombre de lignes incohérent pour la table ' . $name . '.');
            $table['state'] = 'done';
            $this->save($session);
            return;
        }
        $handle = fopen((string) $dbSource['jsonl'], 'rb');
        if ($handle === false) throw new BackupException('JSONL illisible.');
        try {
            if (fseek($handle, (int) $table['rows_offset']) !== 0) throw new BackupException('Offset JSONL invalide.');
            $columnSql = implode(',', array_map(static fn (string $column): string => '`' . str_replace('`', '``', $column) . '`', $columns));
            $placeholder = '(' . implode(',', array_fill(0, max(1, count($columns)), '?')) . ')';
            $insert = $pdo->prepare('INSERT INTO ' . $quoted . ' (' . $columnSql . ') VALUES ' . $placeholder);
            $skip = (int) $table['rows_done'];
            $batch = [];
            $doneThisStep = 0;
            while (!feof($handle) && microtime(true) < $deadline) {
                $line = fgets($handle);
                if ($line === false) break;
                $record = json_decode(trim($line), true);
                if (!is_array($record)) continue;
                if (($record['type'] ?? '') === 'row') {
                    if ($skip > 0) { --$skip; continue; }
                    $values = [];
                    foreach (($record['values'] ?? []) as $value) {
                        if (is_array($value) && isset($value['base64'])) $values[] = base64_decode((string) $value['base64'], true);
                        else $values[] = $value;
                    }
                    $batch[] = $values;
                    ++$doneThisStep;
                    if (count($batch) >= $this->batchRows()) {
                        $this->insertBatch($pdo, $insert, $batch);
                        $table['rows_done'] += count($batch);
                        $session['progress']['rows_done'] += count($batch);
                        $batch = [];
                        $this->save($session);
                    }
                } elseif (($record['type'] ?? '') === 'table' || ($record['type'] ?? '') === 'end') {
                    break;
                }
            }
            if ($batch !== []) {
                $this->insertBatch($pdo, $insert, $batch);
                $table['rows_done'] += count($batch);
                $session['progress']['rows_done'] += count($batch);
            }
            $this->save($session);
            $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
            if ($count === (int) $table['row_count']) {
                $table['state'] = 'done';
                $this->save($session);
            }
        } finally {
            fclose($handle);
        }
    }

    /** @param list<list<mixed>> $batch
     *  @param \PDOStatement $insert
     */
    private function insertBatch(PDO $pdo, \PDOStatement $insert, array $batch): void
    {
        if ($batch === []) return;
        $pdo->beginTransaction();
        try {
            foreach ($batch as $values) $insert->execute($values);
            $pdo->commit();
        } catch (\Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    private function deadline(): float
    {
        $all = $this->config->all();
        $restore = is_array($all['restore'] ?? null) ? $all['restore'] : [];
        $step = (int) ($restore['step_seconds'] ?? 8);
        $step = max(1, min(30, $step));
        $margin = (int) ($restore['time_margin_seconds'] ?? 20);
        $margin = max(0, min(120, $margin));
        // max_execution_time peut être absent, vide, false ou 0 selon
        // l'hébergement. Dans ce cas on conserve le budget court configuré.
        $max = (int) ini_get('max_execution_time');
        if ($max < 0) $max = 0;
        if ($max > 0) {
            $step = min($step, max(1, $max - $margin));
        }
        return microtime(true) + $step;
    }

    private function batchRows(): int
    {
        $all = $this->config->all();
        $restore = is_array($all['restore'] ?? null) ? $all['restore'] : [];
        return max(25, min(1000, (int) ($restore['batch_rows'] ?? 200)));
    }

    private function filesPerStep(): int
    {
        $all = $this->config->all();
        $restore = is_array($all['restore'] ?? null) ? $all['restore'] : [];
        return max(10, min(1000, (int) ($restore['files_per_step'] ?? 100)));
    }

    /** Applique les modes de dossiers enregistrés, sauf désactivation explicite. */
    private function directoryModesEnabled(): bool
    {
        $all = $this->config->all();
        $restore = is_array($all['restore'] ?? null) ? $all['restore'] : [];
        $value = $restore['directory_modes'] ?? true;
        return is_bool($value) ? $value : true;
    }

    /** @return array<string, mixed> */
    private function verifyArchive(string $name, ?string $group = null, bool $allowPartial = false): array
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

    private function assertSafeParents(string $base, string $relative): void
    {
        $parts = explode('/', trim(dirname($relative), '.'));
        $current = $base;
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') continue;
            $current .= DIRECTORY_SEPARATOR . $part;
            if (is_link($current)) throw new BackupException('Chemin cible contenant un lien symbolique.');
            if (file_exists($current) && !is_dir($current)) throw new BackupException('Parent de fichier invalide.');
        }
    }

    private function hasSafetyBackup(string $group, string $exclude = ''): bool
    {
        foreach (glob($this->config->archiveDir() . DIRECTORY_SEPARATOR . $group . '_*.zip') ?: [] as $path) {
            if (basename($path) === $exclude) continue;
            if (is_file($path) && filemtime($path) >= time() - 86400) return true;
        }
        return false;
    }

    /** @param array<string, mixed> $archive */
    private function archivePassword(array $archive): string
    {
        if (!(bool) ($archive['encrypted'] ?? false)) return '';
        return $this->backups->encryptionKeyById((string) ($archive['key_id'] ?? ''));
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

    /** @param array<string, mixed> $manifest
     *  @return array<string, mixed>|null
     */
    private function sourceById(array $manifest, string $id): ?array
    {
        foreach (($manifest['sources'] ?? []) as $source) if (is_array($source) && ($source['id'] ?? '') === $id) return $source;
        return null;
    }

    /**
     * Source configurée du groupe portant cet identifiant, ou null.
     *
     * @return array<string, mixed>|null
     */
    private function configuredSource(string $group, string $sourceId): ?array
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
    private function configuredSourcePath(string $group, string $sourceId): string
    {
        $source = $this->configuredSource($group, $sourceId);
        return $source !== null && ($source['type'] ?? '') === 'dir' ? (string) ($source['path'] ?? '') : '';
    }

    /** Deux chemins désignent-ils le même dossier (réels si possible) ? */
    private function samePath(string $left, string $right): bool
    {
        $normalize = static function (string $path): string {
            $real = realpath($path);
            $path = $real !== false ? $real : $path;
            return rtrim($path, DIRECTORY_SEPARATOR);
        };
        return $normalize($left) === $normalize($right);
    }

    /**
     * Refuse une cible qui contiendrait l'application ou ses données : une
     * restauration ne doit jamais écraser le code, les archives ou les sessions.
     */
    private function assertRestoreTarget(string $path): void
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

    /** @return array<string, mixed> */
    private function databaseSourceConfig(string $group, string $sourceId): array
    {
        foreach ($this->backups->sources($this->backups->group($group)) as $source) {
            if (($source['id'] ?? '') === $sourceId && ($source['type'] ?? '') === 'database') return $source;
        }
        throw new BackupException('Configuration de base cible introuvable.');
    }

    /** @param array<string, mixed> $source */
    private function connect(array $source): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', (string) ($source['host'] ?? '127.0.0.1'), (int) ($source['port'] ?? 3306), (string) ($source['database'] ?? ''), (string) ($source['charset'] ?? 'utf8mb4'));
        return new PDO($dsn, (string) ($source['username'] ?? ''), (string) ($source['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }

    /** @param array<string, mixed> $session */
    private function save(array $session): void
    {
        JsonFile::write($this->restoresDir . DIRECTORY_SEPARATOR . $session['id'] . '.json', $session, 0600);
    }

    /** @return array<string, mixed> */
    private function load(string $id): array
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/', $id) !== 1) throw new BackupException('Session invalide.');
        $path = $this->restoresDir . DIRECTORY_SEPARATOR . $id . '.json';
        if (!is_file($path)) throw new BackupException('Session introuvable.');
        return JsonFile::read($path, 1048576);
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function publicSession(array $session): array
    {
        unset($session['workdir']);
        if (isset($session['archive']['manifest'])) unset($session['archive']['manifest']);
        return $session;
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
