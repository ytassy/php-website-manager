<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\Paths;

/** Restauration progressive des sources de fichiers. */
final class RestoreFiles
{
    public function __construct(
        private readonly Configuration $config,
        private readonly RestoreArchive $archive,
        private readonly RestoreTargets $targets,
    ) {
    }

    /** @param array<string, mixed> $session */
    public function step(array &$session): void
    {
        $files = $session['scope']['files'];
        $sourcesScope = is_array($files['sources'] ?? null) ? $files['sources'] : [];
        if ($sourcesScope === []) throw new BackupException('Aucune source fichiers sélectionnée.');
        $manifest = $session['archive']['manifest'];

        $zip = $this->archive->openSessionZip($session);
        try {
            // Plages d'entrées par source, calculées une seule fois : plusieurs
            // dossiers peuvent ainsi être restaurés dans la même session avec
            // un curseur propre à chaque source.
            if (!isset($sourcesScope[0]['end'])
                || !isset($sourcesScope[0]['total'])
                || !isset($sourcesScope[0]['done'])) {
                foreach ($sourcesScope as $position => $entry) {
                    $source = $this->archive->sourceById($manifest, (string) $entry['source_id']);
                    if ($source === null) throw new BackupException('Source fichiers absente.');
                    $prefix = rtrim((string) ($source['archive_path'] ?? ''), '/') . '/';
                    $start = null;
                    $end = 0;
                    $entries = 0;
                    for ($i = 0; $i < $zip->numFiles; ++$i) {
                        $name = $zip->getNameIndex($i);
                        if (!is_string($name) || !str_starts_with($name, $prefix)) continue;
                        if ($start === null) $start = $i;
                        $end = $i + 1;
                        ++$entries;
                    }
                    $sourcesScope[$position]['start'] = $start ?? 0;
                    $sourcesScope[$position]['end'] = $start === null ? 0 : $end;
                    $sourcesScope[$position]['total'] = $entries;
                }
                // Reprise d'une session antérieure : répartit le compteur
                // global sur les sources déjà traitées et la source courante.
                $filesIndex = (int) ($session['files_index'] ?? 0);
                $filesDone = (int) ($session['progress']['files_done'] ?? 0);
                $previousTotal = 0;
                foreach ($sourcesScope as $position => &$entry) {
                    $total = (int) $entry['total'];
                    if ($position < $filesIndex) {
                        $entry['done'] = $total;
                    } elseif ($position === $filesIndex) {
                        $entry['done'] = max(0, min($total, $filesDone - $previousTotal));
                    } else {
                        $entry['done'] = 0;
                    }
                    $previousTotal += $total;
                }
                unset($entry);
                $session['scope']['files']['sources'] = $sourcesScope;
                $total = 0;
                foreach ($sourcesScope as $entry) {
                    $total += (int) $entry['total'];
                }
                $session['progress']['files_total'] = $total;
            }

            $filesPerStep = $this->filesPerStep();
            $count = count($sourcesScope);
            $index = (int) ($session['files_index'] ?? 0);
            $processed = 0;

            while ($index < $count && $processed < $filesPerStep) {
                $entry = $sourcesScope[$index];
                $mode = (string) ($entry['mode'] ?? $files['mode'] ?? 'overwrite');
                $mirror = $mode === 'mirror';
                $source = $this->archive->sourceById($manifest, (string) $entry['source_id']);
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
                    $name = $zip->getNameIndex($i);
                    if (!is_string($name) || !str_starts_with($name, $prefix)) {
                        $session['zip_cursor'] = $i + 1;
                        continue;
                    }
                    $relative = substr($name, strlen($prefix));
                    $relative = str_replace('\\', '/', $relative);
                    if ($relative === '' || str_starts_with($relative, '/') || str_contains('/' . $relative . '/', '/../')) {
                        throw new BackupException('Chemin d’archive interdit.');
                    }
                    $stat = $zip->statIndex($i);
                    $opsys = 0;
                    $attributes = 0;
                    if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === 3 && (($attributes >> 16) & 0170000) === 0120000) {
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
                        $contents = $zip->getFromIndex($i);
                        if (!is_string($contents)) throw new BackupException('Lecture de l’entrée ZIP impossible.');
                        AtomicFile::write($target, $contents, (($attributes >> 16) & 0777) ?: 0644);
                        if (isset($stat['mtime'])) @touch($target, (int) $stat['mtime']);
                    }
                    $session['zip_cursor'] = $i + 1;
                    ++$processed;
                    ++$session['progress']['files_done'];
                    ++$sourcesScope[$index]['done'];
                }

                if ((int) $session['zip_cursor'] >= $end) {
                    $this->finishFilesSource($session, $zip, $targetBase, $mirror, $prefix);
                    ++$index;
                    $session['files_index'] = $index;
                    if ($index < $count) {
                        $session['zip_cursor'] = (int) ($sourcesScope[$index]['start'] ?? 0);
                    } else {
                        $session['zip_cursor'] = $zip->numFiles;
                    }
                }
            }

            $session['scope']['files']['sources'] = $sourcesScope;
            if ($index >= $count) {
                $session['progress']['files_done'] = (int) ($session['progress']['files_total'] ?? $session['progress']['files_done']);
                $session['phase'] = isset($session['scope']['database']) ? 'database' : 'done';
            }
        } finally {
            $zip->close();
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
        $targetBase = $this->targets->configuredSourcePath((string) $session['group'], (string) ($source['id'] ?? ''));
        if ($targetBase === '') throw new BackupException('Source fichiers absente de la configuration.');
        if (!isset($entry['target_path']) || !$this->targets->samePath((string) $entry['target_path'], $targetBase)) {
            throw new BackupException('La cible de restauration ne correspond plus au dossier source configuré.');
        }
        $this->targets->assertRestoreTarget($targetBase);
        if ($mode === 'mirror') {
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
        foreach ($this->targets->protectedPaths() as $protected) {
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
}
