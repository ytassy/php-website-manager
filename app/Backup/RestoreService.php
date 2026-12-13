<?php

declare(strict_types=1);

namespace WebsiteManager\Backup;

use PDO;
use WebsiteManager\Config\Configuration;
use WebsiteManager\FileManager\RootCollection;
use WebsiteManager\Support\AtomicFile;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Paths;

/** Restauration locale progressive de fichiers et de bases. */
final class RestoreService
{
    private readonly string $restoresDir;
    private readonly RootCollection $roots;

    public function __construct(
        private readonly Configuration $config,
        private readonly BackupConfiguration $backups,
    ) {
        $this->restoresDir = $config->dataDir() . DIRECTORY_SEPARATOR . 'restores';
        Paths::directory($this->restoresDir);
        $this->roots = RootCollection::fromConfiguration($config);
    }

    /** @return array<string, mixed> */
    public function inspect(string $archiveName): array
    {
        $archive = $this->verifyArchive($archiveName);
        return [
            'archive' => $archiveName,
            'manifest' => $archive['manifest'],
            'sources' => $archive['manifest']['sources'] ?? [],
            'complete' => (bool) ($archive['manifest']['complete'] ?? false),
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
            $sourceId = (string) ($files['source_id'] ?? '');
            $targetRoot = (string) ($files['target_root'] ?? '');
            $mode = (string) ($files['mode'] ?? 'overwrite');
            if (!in_array($mode, ['overwrite', 'alternate'], true)) throw new BackupException('Mode de restauration fichiers invalide.');
            if ($mode === 'overwrite' && $targetRoot === '') throw new BackupException('Racine cible manquante.');
            if ($mode === 'overwrite') $this->roots->get($targetRoot);
            $source = $this->sourceById($archive['manifest'], $sourceId);
            if ($source === null || $source['type'] !== 'dir') throw new BackupException('Source fichiers absente de l’archive.');
            $files['target_root'] = $targetRoot;
            $files['mode'] = $mode;
        }
        if (is_array($database)) {
            $sourceId = (string) ($database['source_id'] ?? '');
            $source = $this->sourceById($archive['manifest'], $sourceId);
            if ($source === null || $source['type'] !== 'database') throw new BackupException('Source base absente de l’archive.');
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
            'zip_cursor' => 0, 'error' => null, 'warnings' => [],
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
        $archive = $this->openZip($session['archive'], $this->backups->encryptionKeyById($session['archive']['key_id']));
        try {
            $source = $this->sourceById($session['archive']['manifest'], (string) $files['source_id']);
            if ($source === null) throw new BackupException('Source fichiers absente.');
            $prefix = rtrim((string) ($source['archive_path'] ?? ''), '/') . '/';
            $mode = (string) $files['mode'];
            $targetBase = $mode === 'alternate'
                ? $session['workdir'] . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . $source['id']
                : $this->roots->get((string) $files['target_root'])->path;
            if ($mode === 'overwrite' && $targetBase === '') throw new BackupException('Racine cible invalide.');
            if ($mode === 'alternate') Paths::directory($targetBase);
            $session['progress']['files_total'] = $archive->numFiles;
            $processed = 0;
            for ($i = (int) $session['zip_cursor']; $i < $archive->numFiles && $processed < 100; $i++) {
                $name = $archive->getNameIndex($i);
                if (!is_string($name) || !str_starts_with($name, $prefix)) { $session['zip_cursor'] = $i + 1; continue; }
                $relative = substr($name, strlen($prefix));
                $relative = str_replace('\\', '/', $relative);
                if ($relative === '' || str_starts_with($relative, '/') || str_contains('/' . $relative . '/', '/../')) {
                    throw new BackupException('Chemin d’archive interdit.');
                }
                $stat = $archive->statIndex($i);
                $opsys = 0; $attributes = 0;
                if ($archive->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === 3 && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new BackupException('Lien symbolique refusé dans l’archive.');
                }
                $target = $targetBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $this->assertSafeParents($targetBase, $relative);
                if (str_ends_with($relative, '/')) {
                    if (!@mkdir($target, 0755, true) && !is_dir($target)) throw new BackupException('Création du dossier impossible.');
                } else {
                    $parent = dirname($target);
                    if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) throw new BackupException('Création du dossier impossible.');
                    if (is_link($target) || (file_exists($target) && is_dir($target))) throw new BackupException('Cible de fichier invalide.');
                    $contents = $archive->getFromIndex($i);
                    if (!is_string($contents)) throw new BackupException('Lecture de l’entrée ZIP impossible.');
                    AtomicFile::write($target, $contents, (($attributes >> 16) & 0777) ?: 0644);
                    if (isset($stat['mtime'])) @touch($target, (int) $stat['mtime']);
                }
                $session['zip_cursor'] = $i + 1;
                ++$processed;
                ++$session['progress']['files_done'];
            }
            if ($session['zip_cursor'] >= $archive->numFiles) {
                $session['progress']['files_done'] = $session['progress']['files_total'];
                $session['phase'] = isset($session['scope']['database']) ? 'database' : 'done';
            }
        } finally {
            $archive->close();
        }
    }

    /** @param array<string, mixed> $session */
    private function stepDatabase(array &$session): void
    {
        $sourceId = (string) $session['scope']['database']['source_id'];
        $archive = $this->openZip($session['archive'], $this->backups->encryptionKeyById($session['archive']['key_id']));
        try {
            $source = $this->sourceById($session['archive']['manifest'], $sourceId);
            if ($source === null) throw new BackupException('Source base absente.');
            $base = rtrim((string) ($source['archive_path'] ?? ''), '/');
            $jsonl = $archive->getFromName($base . '/database.jsonl');
            if (!is_string($jsonl)) throw new BackupException('JSONL de base absent.');
            $info = $archive->getFromName($base . '/info.json');
            $databaseInfo = is_string($info) ? json_decode($info, true) : null;
            if (is_array($databaseInfo) && ($databaseInfo['complete'] ?? true) !== true) {
                throw new BackupException('Export de base incomplet.');
            }
            $config = $this->databaseSourceConfig($session['group'], $sourceId);
            $pdo = $this->connect($config);
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
            $lines = preg_split('/\R/', $jsonl) ?: [];
            $currentTable = null;
            $columns = [];
            $insert = null;
            foreach ($lines as $line) {
                if ($line === '') continue;
                $record = json_decode($line, true);
                if (!is_array($record)) continue;
                if (($record['type'] ?? '') === 'table') {
                    $currentTable = (string) ($record['name'] ?? '');
                    $columns = is_array($record['columns'] ?? null) ? $record['columns'] : [];
                    $sql = base64_decode((string) ($record['sql'] ?? ''), true);
                    if ($sql === false || $currentTable === '') throw new BackupException('Table de sauvegarde invalide.');
                    $quoted = '`' . str_replace('`', '``', $currentTable) . '`';
                    $pdo->exec('DROP TABLE IF EXISTS ' . $quoted);
                    $pdo->exec($sql);
                    $insert = $pdo->prepare('INSERT INTO ' . $quoted . ' (' . implode(',', array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', $columns)) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')');
                    ++$session['progress']['tables_done'];
                } elseif (($record['type'] ?? '') === 'row' && $insert !== null) {
                    $values = [];
                    foreach (($record['values'] ?? []) as $value) {
                        if (is_array($value) && isset($value['base64'])) $values[] = base64_decode((string) $value['base64'], true);
                        else $values[] = $value;
                    }
                    $pdo->beginTransaction();
                    try { $insert->execute($values); $pdo->commit(); } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
                    ++$session['progress']['rows_done'];
                } elseif (($record['type'] ?? '') === 'object') {
                    $sql = base64_decode((string) ($record['sql'] ?? ''), true);
                    if (is_string($sql) && $sql !== '') $pdo->exec($sql);
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            $session['phase'] = 'done';
        } finally {
            $archive->close();
        }
    }

    /** @return array<string, mixed> */
    private function verifyArchive(string $name, ?string $group = null, bool $allowPartial = false): array
    {
        if (preg_match('/\A[a-z0-9-]+_\d{4}-\d{2}-\d{2}__\d{2}-\d{2}-\d{2}(?:-[0-9a-f]{4})?\.zip\z/', $name) !== 1) {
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
        $password = (string) ($meta['encrypted'] ?? false) ? $this->backups->encryptionKeyById($keyId) : '';
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) throw new BackupException('Archive ZIP illisible.');
        try {
            if ($password !== '') $zip->setPassword($password);
            $manifestJson = $zip->getFromName('manifest.json');
            if (!is_string($manifestJson)) throw new BackupException('Manifeste absent ou illisible.');
            $manifest = json_decode($manifestJson, true);
            if (!is_array($manifest) || ($manifest['format'] ?? '') !== 'wm-backup') throw new BackupException('Manifeste invalide.');
            $groupId = (string) ($manifest['group']['id'] ?? '');
            if ($group !== null && $groupId !== $group) throw new BackupException('L’archive appartient à un autre groupe.');
            if (!(bool) ($manifest['complete'] ?? false) && !$allowPartial) throw new BackupException('Archive partielle : confirmation explicite requise.');
        } finally {
            $zip->close();
        }
        return ['path' => $path, 'sha256' => $sha, 'size' => (int) filesize($path), 'key_id' => $keyId, 'encrypted' => $password !== '', 'manifest' => $manifest];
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

    /** @param array<string, mixed> $session */
    private function openZip(array $session, string $password): \ZipArchive
    {
        $zip = new \ZipArchive();
        $path = $this->config->archiveDir() . DIRECTORY_SEPARATOR . (string) $session['name'];
        if ($zip->open($path) !== true) throw new BackupException('Archive illisible.');
        if ($password !== '') $zip->setPassword($password);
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
