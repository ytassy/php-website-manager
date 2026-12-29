<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use PDO;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\Paths;

/** Restauration progressive des sources de bases de données. */
final class RestoreDatabase
{
    public function __construct(
        private readonly Configuration $config,
        private readonly RestoreArchive $archive,
        private readonly RestoreTargets $targets,
        private readonly RestoreSessionStore $sessions,
    ) {
    }

    /** @param array<string, mixed> $session */
    public function step(array &$session): void
    {
        if (!isset($session['db']['sources'])) {
            $this->prepare($session);
            return;
        }
        $deadline = $this->deadline();
        $count = count($session['db']['sources']);
        $index = (int) ($session['db']['index'] ?? 0);

        while ($index < $count) {
            $dbSource = &$session['db']['sources'][$index];
            $source = $this->targets->databaseSourceConfig($session['group'], (string) $dbSource['source_id']);
            $pdo = $this->connect($source);
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            try {
                while ((int) $dbSource['table_index'] < count($dbSource['tables']) && microtime(true) < $deadline) {
                    $position = (int) $dbSource['table_index'];
                    $this->restoreTable($session, $pdo, $dbSource, $position, $deadline);
                    if (($dbSource['tables'][$position]['state'] ?? '') === 'done') {
                        ++$dbSource['table_index'];
                        ++$session['progress']['tables_done'];
                        $this->sessions->save($session);
                    }
                }
                if ((int) $dbSource['table_index'] < count($dbSource['tables'])) {
                    unset($dbSource);
                    return; // budget épuisé : reprise à l'étape suivante
                }
                $objects = is_array($dbSource['objects'] ?? null) ? $dbSource['objects'] : [];
                while ((int) ($dbSource['object_index'] ?? 0) < count($objects) && microtime(true) < $deadline) {
                    $object = $objects[(int) $dbSource['object_index']];
                    $sql = base64_decode((string) ($object['sql'] ?? ''), true);
                    if (is_string($sql) && $sql !== '') $pdo->exec($sql);
                    ++$dbSource['object_index'];
                    ++$session['progress']['objects_done'];
                    $this->sessions->save($session);
                }
                if ((int) ($dbSource['object_index'] ?? 0) < count($objects)) {
                    unset($dbSource);
                    return; // budget épuisé : reprise à l'étape suivante
                }
            } finally {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            }
            unset($dbSource);
            ++$index;
            $session['db']['index'] = $index;
            $this->sessions->save($session);
            if (microtime(true) >= $deadline) return;
        }

        $session['phase'] = 'done';
    }

    /** @param array<string, mixed> $session */
    private function prepare(array &$session): void
    {
        $zip = $this->archive->openSessionZip($session);
        try {
            $sources = [];
            $tablesTotal = 0;
            $rowsTotal = 0;
            $objectsTotal = 0;
            foreach ($session['scope']['database']['sources'] as $entry) {
                $state = $this->prepareSource($session, $zip, (string) $entry['source_id']);
                $tablesTotal += count($state['tables']);
                foreach ($state['tables'] as $table) {
                    $rowsTotal += max(0, (int) ($table['row_count'] ?? 0));
                }
                $objectsTotal += count($state['objects'] ?? []);
                $sources[] = $state;
            }
            $session['db'] = ['index' => 0, 'sources' => $sources];
            $session['progress']['tables_total'] = $tablesTotal;
            $session['progress']['rows_total'] = $rowsTotal;
            $session['progress']['objects_total'] = $objectsTotal;
            $session['progress']['objects_done'] = 0;
        } finally {
            $zip->close();
        }
    }

    /** @param array<string, mixed> $session
     *  @return array<string, mixed>
     */
    private function prepareSource(array &$session, \ZipArchive $archive, string $sourceId): array
    {
        $manifest = $session['archive']['manifest'];
        $source = $this->archive->sourceById($manifest, $sourceId);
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
            'object_index' => 0,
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
            $this->sessions->save($session);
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
            $this->sessions->save($session);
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
                        $this->sessions->save($session);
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
            $this->sessions->save($session);
            $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
            if ($count === (int) $table['row_count']) {
                $table['state'] = 'done';
                $this->sessions->save($session);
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

    /** @param array<string, mixed> $source */
    private function connect(array $source): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', (string) ($source['host'] ?? '127.0.0.1'), (int) ($source['port'] ?? 3306), (string) ($source['database'] ?? ''), (string) ($source['charset'] ?? 'utf8mb4'));
        return new PDO($dsn, (string) ($source['username'] ?? ''), (string) ($source['password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    }
}
