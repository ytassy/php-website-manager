<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/** Normalisation et validation de la portée d'une session de restauration. */
final class RestoreScope
{
    public function __construct(
        private readonly RestoreArchive $archive,
        private readonly RestoreTargets $targets,
    ) {
    }

    /**
     * Normalise la sélection de fichiers : nouvelle forme `sources` (une
     * entrée par dossier) ou ancienne forme `source_id`/`mode`.
     *
     * @param array<string, mixed> $files
     * @param array<string, mixed> $archive
     * @return array{sources:list<array<string, mixed>>}
     */
    public function prepareFiles(array $files, array $archive, string $group, bool $confirmTarget, bool $confirmMirror): array
    {
        $rawSources = $files['sources'] ?? null;
        if ($rawSources === null && isset($files['source_id'])) {
            $rawSources = [[
                'source_id' => $files['source_id'],
                'mode' => $files['mode'] ?? 'mirror',
            ]];
        }
        if (!is_array($rawSources) || !array_is_list($rawSources) || $rawSources === []) {
            throw new BackupException('Aucune source fichiers sélectionnée.');
        }
        $entries = [];
        $seen = [];
        foreach ($rawSources as $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new BackupException('Source fichiers invalide.');
            }
            $sourceId = $raw['source_id'] ?? null;
            if (!is_string($sourceId) || $sourceId === '') {
                throw new BackupException('Aucune source fichiers sélectionnée.');
            }
            if (isset($seen[$sourceId])) {
                throw new BackupException('Source fichiers sélectionnée plusieurs fois : ' . $sourceId . '.');
            }
            $seen[$sourceId] = true;
            $mode = (string) ($raw['mode'] ?? $files['mode'] ?? 'mirror');
            if (!in_array($mode, ['overwrite', 'alternate', 'mirror'], true)) {
                throw new BackupException('Mode de restauration fichiers invalide.');
            }
            $source = $this->archive->sourceById($archive['manifest'], $sourceId);
            if ($source === null || (string) ($source['type'] ?? '') !== 'dir') {
                throw new BackupException('Source fichiers absente de l’archive.');
            }
            $entry = ['source_id' => $sourceId, 'mode' => $mode];
            if ($mode !== 'alternate') {
                // Cible = dossier source déclaré pour ce groupe. On refuse dès
                // que le dossier réellement sauvegardé ne lui correspond plus.
                $configured = $this->targets->configuredSource($group, $sourceId);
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
                if (!$this->targets->samePath($savedPath, $configuredPath)) {
                    throw new BackupException(sprintf(
                        'Le dossier sauvegardé (%s) diffère du dossier configuré (%s) : restauration refusée.',
                        $savedPath,
                        $configuredPath,
                    ));
                }
                $this->targets->assertRestoreTarget($configuredPath);
                if (!$confirmTarget) {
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
                if (!$confirmMirror) {
                    throw new BackupException('MIRROR_CONFIRMATION_REQUIRED');
                }
            }
            $entries[] = $entry;
        }
        return ['sources' => $entries];
    }

    /**
     * Normalise la sélection de bases : nouvelle forme `sources` ou ancienne
     * forme `source_id`. Le mode `mirror` (vidage de la cible avant
     * restauration) est le défaut ; il exige une confirmation explicite.
     *
     * @param array<string, mixed> $database
     * @param array<string, mixed> $archive
     * @return array{sources:list<array{source_id:string,mode:string}>}
     */
    public function prepareDatabase(
        array $database,
        array $archive,
        string $group,
        bool $confirmDatabaseMirror = false,
    ): array
    {
        $rawSources = $database['sources'] ?? null;
        if ($rawSources === null && isset($database['source_id'])) {
            $rawSources = [[
                'source_id' => $database['source_id'],
                'mode' => $database['mode'] ?? 'mirror',
            ]];
        }
        if (!is_array($rawSources) || !array_is_list($rawSources) || $rawSources === []) {
            throw new BackupException('Aucune source base sélectionnée.');
        }
        $entries = [];
        $seen = [];
        foreach ($rawSources as $raw) {
            if (!is_array($raw) || array_is_list($raw)) {
                throw new BackupException('Source base invalide.');
            }
            $sourceId = $raw['source_id'] ?? null;
            if (!is_string($sourceId) || $sourceId === '') {
                throw new BackupException('Aucune source base sélectionnée.');
            }
            if (isset($seen[$sourceId])) {
                throw new BackupException('Source base sélectionnée plusieurs fois : ' . $sourceId . '.');
            }
            $seen[$sourceId] = true;
            $mode = (string) ($raw['mode'] ?? $database['mode'] ?? 'mirror');
            if (!in_array($mode, ['mirror', 'overwrite'], true)) {
                throw new BackupException('Mode de restauration de base invalide.');
            }
            $source = $this->archive->sourceById($archive['manifest'], $sourceId);
            if ($source === null || (string) ($source['type'] ?? '') !== 'database') {
                throw new BackupException('Source base absente de l’archive.');
            }
            $this->targets->databaseSourceConfig($group, $sourceId);
            if ($mode === 'mirror'
                && ((bool) ($archive['manifest']['complete'] ?? false) !== true
                    || (bool) ($source['complete'] ?? true) !== true)) {
                throw new BackupException('Mode miroir refusé : archive ou source incomplète.');
            }
            if ($mode === 'mirror' && !$confirmDatabaseMirror) {
                throw new BackupException('DATABASE_MIRROR_CONFIRMATION_REQUIRED');
            }
            $entries[] = ['source_id' => $sourceId, 'mode' => $mode];
        }
        return ['sources' => $entries];
    }
}
