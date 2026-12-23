<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/**
 * Contrôles de fin de sauvegarde.
 *
 * 1. Le contrôle rapide (toujours actif) relit le répertoire central du ZIP et
 *    vérifie que chaque source, chaque total et chaque entrée concordent avec
 *    le manifeste, sans doublon ni entrée orpheline.
 *
 * 2. La vérification stricte (optionnelle) relit les sources locales et exige
 *    que chaque fichier encore présent sur le disque figure dans l'archive.
 */
final class BackupArchiveVerifier
{
    public const RECENT_IGNORE = 'ignore';
    public const RECENT_REQUIRE = 'require';
    public const MISSING_FAIL = 'fail';
    public const MISSING_WARN = 'warn';

    /**
     * Index des fichiers d'une archive ouverte (nom => taille décompressée).
     * Les dossiers, le manifeste et les entrées vides sont ignorés.
     *
     * @return array<string, int>
     */
    public static function fileEntries(\ZipArchive $zip): array
    {
        $entries = [];

        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $stat = $zip->statIndex($index);
            if (!is_array($stat)) {
                continue;
            }

            $name = (string) $stat['name'];
            if ($name === '' || $name === 'manifest.json' || str_ends_with($name, '/')) {
                continue;
            }

            $entries[$name] = (int) $stat['size'];
        }

        return $entries;
    }

    /**
     * Compare les fichiers réellement présents dans l'archive au manifeste.
     * Toute incohérence bloque la publication de la sauvegarde.
     */
    public static function quickVerify(string $zipPath, string $manifestJson): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new BackupException('Archive produite illisible.');
        }

        try {
            $manifest = $zip->getFromName('manifest.json');
            if (!is_string($manifest) || $manifest !== $manifestJson) {
                throw new BackupException('Manifeste de vérification incohérent.');
            }

            $data = json_decode($manifest, true);
            if (!is_array($data) || ($data['format'] ?? '') !== 'wm-backup') {
                throw new BackupException('Manifeste invalide.');
            }

            $reports = is_array($data['sources'] ?? null) ? array_values($data['sources']) : [];
            $prefixes = [];
            $expected = [];
            $actual = [];

            foreach ($reports as $position => $report) {
                if (!is_array($report)) {
                    throw new BackupException('Rapport de source invalide dans le manifeste.');
                }
                $prefix = trim((string) ($report['archive_path'] ?? ''), '/');
                if ($prefix === '') {
                    throw new BackupException('Source sans archive_path dans le manifeste.');
                }
                $prefixes[$position] = $prefix;
                $expected[$position] = [
                    'files' => (int) ($report['file_count'] ?? 0),
                    'bytes' => (int) ($report['total_bytes'] ?? 0),
                ];
                $actual[$position] = ['files' => 0, 'bytes' => 0];
            }

            $entries = [];
            for ($index = 0; $index < $zip->numFiles; ++$index) {
                $stat = $zip->statIndex($index);
                if (!is_array($stat)) {
                    continue;
                }

                $name = (string) $stat['name'];
                if ($name === '' || $name === 'manifest.json' || str_ends_with($name, '/')) {
                    continue;
                }
                if (isset($entries[$name])) {
                    throw new BackupException('Entrée ZIP en double : ' . $name . '.');
                }

                $entries[$name] = (int) $stat['size'];
                $matched = null;
                foreach ($prefixes as $position => $prefix) {
                    if ($name === $prefix || str_starts_with($name, $prefix . '/')) {
                        $matched = $position;
                        break;
                    }
                }
                if ($matched === null) {
                    throw new BackupException('Entrée ZIP hors source déclarée : ' . $name . '.');
                }

                ++$actual[$matched]['files'];
                $actual[$matched]['bytes'] += (int) $stat['size'];
            }

            $totalFiles = 0;
            $totalBytes = 0;
            foreach ($reports as $position => $report) {
                if ($actual[$position]['files'] !== $expected[$position]['files']
                    || $actual[$position]['bytes'] !== $expected[$position]['bytes']) {
                    throw new BackupException(sprintf(
                        'Incohérence de la source « %s » : manifeste %d fichier(s) / %d octets, archive %d fichier(s) / %d octets.',
                        (string) ($report['id'] ?? $position),
                        $expected[$position]['files'],
                        $expected[$position]['bytes'],
                        $actual[$position]['files'],
                        $actual[$position]['bytes'],
                    ));
                }
                $totalFiles += $expected[$position]['files'];
                $totalBytes += $expected[$position]['bytes'];
            }

            $manifestTotals = is_array($data['totals'] ?? null) ? $data['totals'] : [];
            if ((int) ($manifestTotals['files'] ?? 0) !== $totalFiles
                || (int) ($manifestTotals['bytes'] ?? 0) !== $totalBytes) {
                throw new BackupException('Totaux du manifeste incohérents avec les sources.');
            }

            if ($zip->numFiles < 1) {
                throw new BackupException('Archive vide.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Recherche les fichiers présents sur le disque mais absents du ZIP.
     *
     * Les sources incomplètes ou disparues du disque sont ignorées : le
     * contrôle rapide a déjà vérifié ce qui a été réellement archivé.
     *
     * @param array<string, int> $entries index retourné par fileEntries()
     * @param array<int, mixed> $sources sources configurées du groupe
     * @param array<int, mixed> $reports rapports du manifeste
     * @param array<string, string> $localSources chemins locaux des miroirs distants
     * @return array{count:int,samples:list<string>}
     */
    public static function strictMissing(
        array $entries,
        array $sources,
        array $reports,
        array $localSources,
        int $startedAt,
        string $recentPolicy,
    ): array {
        $completeById = [];
        foreach ($reports as $report) {
            if (is_array($report) && isset($report['id'])) {
                $completeById[(string) $report['id']] = (bool) ($report['complete'] ?? true);
            }
        }

        $missingCount = 0;
        $samples = [];

        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }

            $id = (string) ($source['id'] ?? '');
            if ($id === '' || !array_key_exists($id, $completeById) || !$completeById[$id]) {
                continue;
            }

            $type = (string) ($source['type'] ?? '');
            $path = $type === 'dir'
                ? (string) ($source['path'] ?? '')
                : (string) ($localSources[$id] ?? '');
            if ($path === '' || !is_dir($path)) {
                continue;
            }

            try {
                $walker = BackupDirectoryWalker::open($path, $source);
            } catch (BackupException) {
                continue;
            }

            $prefix = trim((string) ($source['archive_path'] ?? ''), '/');
            while (($event = $walker->next()) !== null) {
                if (($event['type'] ?? '') !== 'file') {
                    continue;
                }

                $entry = $prefix === '' ? (string) $event['relative'] : $prefix . '/' . $event['relative'];
                if (isset($entries[$entry])) {
                    continue;
                }

                // Un fichier créé après le début de la sauvegarde n'a pas pu
                // être oublié : on l'ignore si la politique le demande.
                if ($recentPolicy === self::RECENT_IGNORE && (int) $event['mtime'] > $startedAt) {
                    continue;
                }

                ++$missingCount;
                if (count($samples) < 5) {
                    $samples[] = $entry;
                }
            }
        }

        return ['count' => $missingCount, 'samples' => $samples];
    }
}
