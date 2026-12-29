<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

/** Calcul de la progression globale d'une session de restauration. */
final class RestoreProgress
{
    /**
     * Tâches de restauration, une par source sélectionnée (fichiers puis
     * bases). L'ordre correspond à celui des étapes.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, mixed>|null $files
     * @param array<string, mixed>|null $database
     * @return list<array<string, mixed>>
     */
    public function buildTasks(array $manifest, ?array $files, ?array $database): array
    {
        $tasks = [];
        foreach (($files['sources'] ?? []) as $entry) {
            $sourceId = (string) ($entry['source_id'] ?? '');
            if ($sourceId === '') continue;
            $tasks[] = [
                'id' => 'files:' . $sourceId,
                'kind' => 'files',
                'source_id' => $sourceId,
                'label' => $this->sourceLabel($manifest, $sourceId),
            ];
        }
        foreach (($database['sources'] ?? []) as $entry) {
            $sourceId = (string) ($entry['source_id'] ?? '');
            if ($sourceId === '') continue;
            if ((string) ($entry['mode'] ?? 'overwrite') === 'mirror') {
                $tasks[] = [
                    'id' => 'database-cleanup:' . $sourceId,
                    'kind' => 'database-cleanup',
                    'source_id' => $sourceId,
                    'label' => 'Vidage — ' . $this->sourceLabel($manifest, $sourceId),
                ];
            }
            $tasks[] = [
                'id' => 'database:' . $sourceId,
                'kind' => 'database',
                'source_id' => $sourceId,
                'label' => $this->sourceLabel($manifest, $sourceId),
            ];
        }
        return $tasks;
    }

    /**
     * Calcule un pourcentage global à partir des tâches. Le résultat n'est
     * pas persisté : il est recalculé à chaque lecture, ce qui permet aussi
     * de reprendre une session créée avant l'introduction des tâches.
     *
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    public function attach(array $session): array
    {
        $phase = (string) ($session['phase'] ?? 'prepared');
        $manifest = is_array($session['archive']['manifest'] ?? null) ? $session['archive']['manifest'] : [];
        $filesSources = is_array($session['scope']['files']['sources'] ?? null)
            ? array_values($session['scope']['files']['sources'])
            : [];
        $databaseSources = is_array($session['scope']['database']['sources'] ?? null)
            ? array_values($session['scope']['database']['sources'])
            : [];
        $tasks = is_array($session['tasks'] ?? null) && array_is_list($session['tasks']) && $session['tasks'] !== []
            ? $session['tasks']
            : $this->buildTasks(
                $manifest,
                $filesSources === [] ? null : ['sources' => $filesSources],
                $databaseSources === [] ? null : ['sources' => $databaseSources],
            );
        if ((bool) ($session['archive']['encrypted'] ?? false)) {
            $hasDecrypt = false;
            foreach ($tasks as $task) {
                if (is_array($task) && ($task['kind'] ?? '') === 'decrypt') {
                    $hasDecrypt = true;
                    break;
                }
            }
            if (!$hasDecrypt) {
                array_unshift($tasks, [
                    'id' => 'decrypt',
                    'kind' => 'decrypt',
                    'source_id' => '',
                    'label' => 'Déchiffrement de l’archive',
                ]);
            }
        }
        $dbSources = is_array($session['db']['sources'] ?? null)
            ? array_values($session['db']['sources'])
            : [];
        $filesPositions = [];
        foreach ($filesSources as $position => $entry) {
            if (is_array($entry)) $filesPositions[(string) ($entry['source_id'] ?? '')] = (int) $position;
        }
        $dbPositions = [];
        foreach ($databaseSources as $position => $entry) {
            if (is_array($entry)) $dbPositions[(string) ($entry['source_id'] ?? '')] = (int) $position;
        }
        $filesIndex = (int) ($session['files_index'] ?? 0);
        $dbIndex = (int) ($session['db']['index'] ?? 0);

        $sum = 0.0;
        $doneTasks = 0;
        foreach ($tasks as $taskKey => &$task) {
            if (!is_array($task)) {
                $task = [
                    'id' => 'task:' . $taskKey,
                    'kind' => '',
                    'source_id' => '',
                    'label' => 'Tâche',
                ];
            }
            $kind = (string) ($task['kind'] ?? '');
            $sourceId = (string) ($task['source_id'] ?? '');
            $progress = 0.0;
            $status = 'pending';
            $detail = '';
            if ($kind === 'decrypt') {
                [$progress, $status, $detail] = $this->decryptTaskProgress($session);
            } elseif ($kind === 'files' && isset($filesPositions[$sourceId])) {
                [$progress, $status, $detail] = $this->filesTaskProgress(
                    $session,
                    $filesPositions[$sourceId],
                    $filesSources,
                    $filesIndex,
                );
            } elseif ($kind === 'database-cleanup' && isset($dbPositions[$sourceId])) {
                [$progress, $status, $detail] = $this->databaseCleanupTaskProgress(
                    $session,
                    $dbPositions[$sourceId],
                    $dbSources,
                    $dbIndex,
                );
            } elseif ($kind === 'database' && isset($dbPositions[$sourceId])) {
                [$progress, $status, $detail] = $this->databaseTaskProgress(
                    $session,
                    $dbPositions[$sourceId],
                    $dbSources,
                    $dbIndex,
                );
            }
            $progress = max(0.0, min(1.0, $progress));
            $task['progress'] = round($progress, 4);
            $task['status'] = $status;
            if ($detail !== '') {
                $task['detail'] = $detail;
            } else {
                unset($task['detail']);
            }
            $sum += $progress;
            if ($status === 'done') ++$doneTasks;
        }
        unset($task);

        $count = count($tasks);
        $percent = $phase === 'done'
            ? 100
            : ($count > 0 ? (int) round(($sum / $count) * 100) : 0);
        if ($phase !== 'done') $percent = min(99, $percent);

        $session['tasks'] = $tasks;
        $session['progress']['percent'] = $percent;
        $session['progress']['tasks_total'] = $count;
        $session['progress']['tasks_done'] = $doneTasks;
        return $session;
    }

    /**
     * @param array<string, mixed> $session
     * @return array{0:float,1:string,2:string}
     */
    private function decryptTaskProgress(array $session): array
    {
        $phase = (string) ($session['phase'] ?? 'prepared');
        $archive = is_array($session['archive'] ?? null) ? $session['archive'] : [];
        if (!(bool) ($archive['encrypted'] ?? false) || in_array($phase, ['files', 'database', 'done'], true)) {
            return [1.0, 'done', ''];
        }
        $state = is_array($session['decrypt'] ?? null) ? $session['decrypt'] : [];
        $size = (int) ($state['size'] ?? $archive['inner_size'] ?? 0);
        $offset = min(max(0, (int) ($state['offset'] ?? 0)), max(0, $size));
        $detail = $size > 0
            ? $this->formatBytes($offset) . ' / ' . $this->formatBytes($size)
            : '';
        if (in_array($phase, ['failed', 'cancelled'], true)) {
            return [$size > 0 ? min(0.99, $offset / $size) : 0.0, $phase, $detail];
        }
        if ($phase === 'decrypt') {
            if ((bool) ($state['done'] ?? false)) {
                return [1.0, 'done', ''];
            }
            return $size > 0 ? [min(0.99, $offset / $size), 'running', $detail] : [0.0, 'running', 'Déchiffrement'];
        }
        return [0.0, 'pending', 'En attente'];
    }

    private function formatBytes(int $bytes): string
    {
        $units = ['o', 'Ko', 'Mo', 'Go', 'To'];
        $value = (float) max(0, $bytes);
        $index = 0;
        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            ++$index;
        }
        return number_format($value, $index === 0 ? 0 : 1, ',', ' ') . ' ' . $units[$index];
    }

    /** @param array<string, mixed> $manifest */
    private function sourceLabel(array $manifest, string $sourceId): string
    {
        $source = $this->sourceById($manifest, $sourceId);
        $label = trim((string) ($source['label'] ?? ''));
        return $label !== '' ? $label : $sourceId;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>|null
     */
    private function sourceById(array $manifest, string $id): ?array
    {
        foreach (($manifest['sources'] ?? []) as $source) {
            if (is_array($source) && ($source['id'] ?? '') === $id) return $source;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $session
     * @param list<array<string, mixed>> $filesSources
     * @return array{0:float,1:string,2:string}
     */
    private function filesTaskProgress(array $session, int $position, array $filesSources, int $filesIndex): array
    {
        $phase = (string) ($session['phase'] ?? 'prepared');
        $entry = is_array($filesSources[$position] ?? null) ? $filesSources[$position] : [];
        $total = max(0, (int) ($entry['total'] ?? max(0, (int) ($entry['end'] ?? 0) - (int) ($entry['start'] ?? 0))));
        $done = min($total, max(0, (int) ($entry['done'] ?? 0)));
        $progress = 0.0;
        $detail = '';

        if (in_array($phase, ['database', 'done'], true)) {
            $progress = 1.0;
        } elseif ($position < $filesIndex) {
            $progress = 1.0;
        } elseif ($position === $filesIndex && in_array($phase, ['files', 'failed', 'cancelled'], true)) {
            if ($total > 0) {
                $progress = $done / $total;
                $detail = $done . ' / ' . $total . ' entrées';
            } else {
                $detail = 'Analyse de l’archive';
            }
        }

        $status = $progress >= 1.0 ? 'done' : 'pending';
        if ($status !== 'done') {
            if ($phase === 'files' && $position === $filesIndex) {
                $status = 'running';
            } elseif ($phase === 'failed' && $position === $filesIndex) {
                $status = 'failed';
            } elseif ($phase === 'cancelled' && $position === $filesIndex) {
                $status = 'cancelled';
            }
        }
        return [$progress, $status, $detail];
    }

    /**
     * @param array<string, mixed> $session
     * @param list<array<string, mixed>> $dbSources
     * @return array{0:float,1:string,2:string}
     */
    private function databaseTaskProgress(array $session, int $position, array $dbSources, int $dbIndex): array
    {
        $phase = (string) ($session['phase'] ?? 'prepared');
        $progress = 0.0;
        $detail = '';
        $waitingForCleanup = false;

        if ($phase === 'done') {
            $progress = 1.0;
        } elseif ($position < $dbIndex) {
            $progress = 1.0;
        } elseif ($position === $dbIndex && in_array($phase, ['database', 'failed', 'cancelled'], true)) {
            $state = is_array($dbSources[$position] ?? null) ? $dbSources[$position] : null;
            if ($state === null) {
                $detail = 'Préparation de la base (extraction et vérification)';
            } else {
                $cleanup = is_array($state['cleanup'] ?? null) ? $state['cleanup'] : null;
                $waitingForCleanup = (string) ($state['mode'] ?? 'overwrite') === 'mirror'
                    && $cleanup !== null
                    && (string) ($cleanup['state'] ?? '') !== 'done';
                if ($waitingForCleanup) {
                    $detail = 'En attente du vidage de la base';
                }
            }
            if ($state !== null && !$waitingForCleanup) {
                $tables = is_array($state['tables'] ?? null) ? $state['tables'] : [];
                $tableCount = count($tables);
                $rowsTotal = 0;
                $rowsDone = 0;
                $tablesDone = 0;
                foreach ($tables as $table) {
                    if (!is_array($table)) continue;
                    $rowCount = max(0, (int) ($table['row_count'] ?? 0));
                    $rowsTotal += $rowCount;
                    $rowsDone += min($rowCount, max(0, (int) ($table['rows_done'] ?? 0)));
                    if (($table['state'] ?? '') === 'done') ++$tablesDone;
                }
                if ($rowsTotal > 0) {
                    $tableProgress = $rowsDone / $rowsTotal;
                } elseif ($tableCount > 0) {
                    $tableProgress = $tablesDone / $tableCount;
                } else {
                    $tableProgress = 1.0;
                }
                $tableIndex = (int) ($state['table_index'] ?? 0);
                $currentTable = $tableIndex < $tableCount
                    ? (string) ($tables[$tableIndex]['name'] ?? '')
                    : '';
                $objects = is_array($state['objects'] ?? null) ? $state['objects'] : [];
                $objectsTotal = count($objects);
                $objectsDone = min($objectsTotal, max(0, (int) ($state['object_index'] ?? 0)));

                if ($objectsTotal > 0) {
                    $objectProgress = $objectsDone / $objectsTotal;
                    $progress = 0.05 + (0.9 * $tableProgress) + (0.05 * $objectProgress);
                    if ($objectsDone >= $objectsTotal) {
                        $detail = 'Objets SQL terminés';
                    } elseif ($tableProgress < 1.0) {
                        $detail = $currentTable !== '' ? 'Table ' . $currentTable : 'Schéma des tables';
                    } else {
                        $detail = sprintf('Objets SQL (%d/%d)', $objectsDone, $objectsTotal);
                    }
                } else {
                    $progress = 0.05 + (0.94 * $tableProgress);
                    $detail = $currentTable !== '' ? 'Table ' . $currentTable : 'Finalisation de la base';
                }
                // Tant que la source n'est pas terminée (index avancé), on
                // ne doit pas afficher 100 % : les objets ou la finalisation
                // peuvent encore échouer.
                $progress = min($progress, 0.99);
            }
        }

        $status = $progress >= 1.0 ? 'done' : 'pending';
        if ($status !== 'done' && !$waitingForCleanup) {
            if ($phase === 'database' && $position === $dbIndex) {
                $status = 'running';
            } elseif ($phase === 'failed' && $position === $dbIndex) {
                $status = 'failed';
            } elseif ($phase === 'cancelled' && $position === $dbIndex) {
                $status = 'cancelled';
            }
        }
        return [$progress, $status, $detail];
    }

    /**
     * Progression de la tâche de vidage d'une base en mode miroir.
     *
     * @param array<string, mixed> $session
     * @param list<array<string, mixed>> $dbSources
     * @return array{0:float,1:string,2:string}
     */
    private function databaseCleanupTaskProgress(array $session, int $position, array $dbSources, int $dbIndex): array
    {
        $phase = (string) ($session['phase'] ?? 'prepared');
        $state = is_array($dbSources[$position] ?? null) ? $dbSources[$position] : null;
        $cleanup = $state !== null && is_array($state['cleanup'] ?? null) ? $state['cleanup'] : null;
        $total = $cleanup !== null ? max(0, (int) ($cleanup['total'] ?? 0)) : 0;
        $done = $cleanup !== null ? min($total, max(0, (int) ($cleanup['done'] ?? 0))) : 0;
        $finished = $cleanup !== null && (string) ($cleanup['state'] ?? '') === 'done';
        $detail = $total > 0 ? $done . ' / ' . $total . ' objets supprimés' : '';

        if ($phase === 'done' || $position < $dbIndex || $finished) {
            return [1.0, 'done', $finished && $total > 0 ? $total . ' objets supprimés' : ''];
        }
        if ($phase === 'database' && $position === $dbIndex) {
            if ($cleanup === null) {
                return [0.0, 'running', 'Préparation du vidage'];
            }
            if ((string) ($cleanup['state'] ?? '') === 'pending') {
                return [0.0, 'running', 'Planification du vidage'];
            }
            if ($total === 0) {
                return [0.0, 'running', 'Vidage de la base'];
            }

            return [min(0.99, $done / $total), 'running', $detail];
        }
        if ($phase === 'failed' && $position === $dbIndex && $cleanup !== null) {
            return [$total > 0 ? min(0.99, $done / $total) : 0.0, 'failed', $detail !== '' ? $detail : 'Vidage interrompu'];
        }
        if ($phase === 'cancelled' && $position === $dbIndex && $cleanup !== null) {
            return [$total > 0 ? min(0.99, $done / $total) : 0.0, 'cancelled', $detail !== '' ? $detail : 'Vidage annulé'];
        }

        return [0.0, 'pending', 'En attente'];
    }
}
