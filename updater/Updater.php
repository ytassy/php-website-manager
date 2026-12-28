<?php

declare(strict_types=1);

namespace WebsiteManager\Updater;

use JsonException;
use RuntimeException;
use Throwable;
use ZipArchive;

/** Erreur de l'utilitaire de mise à jour. */
final class UpdaterException extends RuntimeException
{
    /** @param array<string, mixed> $details */
    public function __construct(
        string $message,
        public readonly int $status = 500,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }
}

/**
 * Utilitaire de mise à jour autonome.
 *
 * Ce fichier est copié dans public/updater_<id>/ par le tableau de bord. Il ne
 * charge ni vendor/autoload.php ni aucune classe de app/ : ces dossiers sont
 * remplacés pendant l'exécution. Toutes les opérations sont idempotentes et
 * reprennent à l'étape courante après une interruption.
 */
final class Updater
{
    /** @var array<int, string> */
    private const STEPS = [
        1 => 'Téléchargement',
        2 => 'Décompression',
        3 => 'Préparation',
        4 => 'Application',
        5 => 'Clôture',
    ];

    /** Dossiers release remplacés en bloc (aucune donnée utilisateur). */
    private const REPLACED_DIRECTORIES = ['app', 'bin', 'Docs', 'resources', 'vendor', 'updater'];

    /** Dossiers générés de public/ remplacés en bloc. */
    private const GENERATED_PUBLIC = ['assets', 'brand'];

    private const EXTRACT_BATCH = 300;
    private const MAX_ARCHIVE_BYTES = 200 * 1024 * 1024;

    private string $id;
    private string $root;
    private string $dataDir;
    private string $stateDir;

    /** @var array<string, mixed> */
    private array $config;

    /** @var array<string, mixed> */
    private array $state;

    public function __construct(private readonly string $dir)
    {
        $folder = basename($dir);
        if (preg_match('/\Aupdater_([a-f0-9]{16})\z/', $folder, $matches) !== 1
            || basename(dirname($dir)) !== 'public') {
            throw new UpdaterException('Utilitaire de mise à jour invalide.', 404);
        }
        $this->id = $matches[1];
        $this->root = dirname($dir, 2);
        $this->loadConfiguration();
        $this->stateDir = $this->dataDir . '/updates/' . $this->id;
        if (is_link($this->stateDir) || !is_dir($this->stateDir)) {
            throw new UpdaterException(
                'Préparez la mise à jour depuis le tableau de bord avant d’ouvrir cette page.',
                409,
            );
        }
        $this->state = $this->readState();
    }

    public function handlePost(): never
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        try {
            $this->assertSameOrigin();
            $raw = file_get_contents('php://input', false, null, 0, 4096);
            $body = [];
            if (is_string($raw) && trim($raw) !== '') {
                try {
                    $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    throw new UpdaterException('Corps de requête invalide.', 400);
                }
                if (!is_array($decoded) || array_is_list($decoded)) {
                    throw new UpdaterException('Corps de requête invalide.', 400);
                }
                $body = $decoded;
            }
            if (($body['action'] ?? null) !== 'next') {
                throw new UpdaterException('Action inconnue.', 400);
            }

            $result = $this->next();
            echo json_encode(
                ['ok' => true, 'data' => $result],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (UpdaterException $error) {
            http_response_code($error->status);
            echo json_encode([
                'ok' => false,
                'error' => ['message' => $error->getMessage(), 'details' => $error->details],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (Throwable $error) {
            $this->log('error', 'Erreur non gérée : ' . $error->getMessage());
            http_response_code(500);
            echo json_encode([
                'ok' => false,
                'error' => ['message' => 'Une erreur interne est survenue. Consultez les journaux.'],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    /** @return array<string, mixed> */
    public function next(): array
    {
        @set_time_limit(0);
        ignore_user_abort(true);
        $lock = $this->acquireLock();
        try {
            $this->state = $this->readState();
            $status = (string) ($this->state['status'] ?? '');
            if ($status === 'done') {
                return $this->outcome(6, null, true, false, 'Mise à jour déjà terminée.');
            }

            $step = (int) ($this->state['step'] ?? 0);
            if (!isset(self::STEPS[$step])) {
                throw new UpdaterException('Étape de mise à jour invalide.', 409);
            }

            $this->state['status'] = 'running';
            $this->state['error'] = null;
            $this->saveState();

            $result = match ($step) {
                1 => $this->stepDownload(),
                2 => $this->stepExtract(),
                3 => $this->stepPrepare(),
                4 => $this->stepApply(),
                5 => $this->stepFinish(),
            };

            if ($result['done'] === true) {
                $this->state['status'] = 'done';
                $this->state['step'] = 6;
                $this->state['finished_at'] = gmdate('c');
            } elseif ($result['paused'] === true) {
                $this->state['status'] = 'paused';
            } else {
                $this->state['status'] = 'running';
            }
            $this->saveState();

            return $this->outcome(
                (int) ($this->state['step'] ?? $step),
                $result['progress'],
                $result['done'],
                $result['paused'],
                $result['message'],
            );
        } catch (UpdaterException $error) {
            $this->state['status'] = 'error';
            $this->state['error'] = $error->getMessage();
            $this->saveState();
            throw $error;
        } catch (Throwable $error) {
            $this->state['status'] = 'error';
            $this->state['error'] = $error->getMessage();
            $this->saveState();
            $this->log('error', 'Étape échouée : ' . $error->getMessage());
            throw new UpdaterException('Étape échouée : ' . $error->getMessage(), 500);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /** @return array<string, mixed> */
    public function viewData(): array
    {
        $release = is_array($this->state['release'] ?? null) ? $this->state['release'] : [];
        $asset = is_array($release['asset'] ?? null) ? $release['asset'] : [];
        $extract = is_array($this->state['extract'] ?? null) ? $this->state['extract'] : [];
        $removals = is_array($this->state['removals'] ?? null) ? $this->state['removals'] : [];
        $backup = is_array($this->state['backup'] ?? null) ? $this->state['backup'] : null;
        $download = is_array($this->state['download'] ?? null) ? $this->state['download'] : [];

        return [
            'id' => $this->id,
            'app_name' => is_string($this->config['app']['name'] ?? null)
                ? $this->config['app']['name']
                : 'PHP Website Manager',
            'status' => is_string($this->state['status'] ?? null) ? $this->state['status'] : 'prepared',
            'step' => (int) ($this->state['step'] ?? 1),
            'steps' => self::STEPS,
            'current' => is_string($this->state['current'] ?? null) ? $this->state['current'] : '',
            'repository' => is_string($this->state['repository'] ?? null) ? $this->state['repository'] : '',
            'release' => [
                'version' => is_string($release['version'] ?? null) ? $release['version'] : '',
                'tag' => is_string($release['tag'] ?? null) ? $release['tag'] : '',
                'html_url' => is_string($release['html_url'] ?? null) ? $release['html_url'] : '',
                'published_at' => is_string($release['published_at'] ?? null) ? $release['published_at'] : null,
                'source' => is_string($release['source'] ?? null) ? $release['source'] : '',
                'asset' => [
                    'name' => is_string($asset['name'] ?? null) ? $asset['name'] : '',
                    'size' => is_int($asset['size'] ?? null) ? $asset['size'] : 0,
                    'sha256' => is_string($asset['sha256'] ?? null) ? $asset['sha256'] : '',
                ],
            ],
            'sha_expected' => is_string($asset['sha256'] ?? null) ? $asset['sha256'] : '',
            'sha_computed' => is_string($download['sha256'] ?? null) ? $download['sha256'] : '',
            'extract' => [
                'index' => is_int($extract['index'] ?? null) ? $extract['index'] : 0,
                'total' => is_int($extract['total'] ?? null) ? $extract['total'] : 0,
            ],
            'removals' => is_array($removals['paths'] ?? null) ? $removals['paths'] : [],
            'removals_warnings' => is_array($removals['warnings'] ?? null) ? $removals['warnings'] : [],
            'removals_removed' => is_array($removals['removed'] ?? null) ? $removals['removed'] : [],
            'removals_failed' => is_array($removals['failed'] ?? null) ? $removals['failed'] : [],
            'warnings' => is_array($this->state['warnings'] ?? null) ? $this->state['warnings'] : [],
            'error' => is_string($this->state['error'] ?? null) ? $this->state['error'] : null,
            'backup' => $backup,
            'log' => is_array($this->state['log'] ?? null) ? array_slice($this->state['log'], -30) : [],
            'dashboard_url' => self::dashboardUrl(),
        ];
    }

    /** @return array{progress:array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepDownload(): array
    {
        $release = $this->releaseData();
        $zipPath = $this->stateDir . '/release.zip';
        $expectedSha = $release['asset']['sha256'];
        $expectedSize = $release['asset']['size'];

        if (is_file($zipPath) && !is_link($zipPath)) {
            $existing = hash_file('sha256', $zipPath);
            if (is_string($existing) && hash_equals($expectedSha, $existing)) {
                $this->state['download'] = [
                    'sha256' => $existing,
                    'size' => (int) filesize($zipPath),
                    'verified_at' => gmdate('c'),
                ];
                $this->state['step'] = 2;
                $this->saveState();
                return $this->stepResult(1, 1, false, false, 'Archive déjà téléchargée et vérifiée.');
            }
            @unlink($zipPath);
        }

        $part = $zipPath . '.part';
        @unlink($part);
        $this->httpDownload($release['asset']['url'], $part);

        $size = @filesize($part);
        if (!is_int($size) || ($expectedSize > 0 && $size !== $expectedSize)) {
            @unlink($part);
            throw new UpdaterException('La taille de l’archive téléchargée est incorrecte.', 500);
        }
        $actual = hash_file('sha256', $part);
        if (!is_string($actual) || !hash_equals($expectedSha, $actual)) {
            @unlink($part);
            throw new UpdaterException(
                'Le SHA-256 de l’archive ne correspond pas à celui de la release.',
                500,
                ['expected' => $expectedSha, 'actual' => is_string($actual) ? $actual : null],
            );
        }
        if (!@rename($part, $zipPath)) {
            @unlink($part);
            throw new UpdaterException('Impossible de finaliser le téléchargement.', 500);
        }

        $this->state['download'] = [
            'sha256' => $actual,
            'size' => $size,
            'verified_at' => gmdate('c'),
        ];
        $this->state['step'] = 2;
        $this->saveState();
        $this->log('info', 'Archive téléchargée et vérifiée (SHA-256 ' . $actual . ').');

        return $this->stepResult(1, 1, false, false, 'Archive téléchargée et vérifiée.');
    }

    /** @return array{progress:array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepExtract(): array
    {
        $zipPath = $this->stateDir . '/release.zip';
        if (!is_file($zipPath) || is_link($zipPath)) {
            throw new UpdaterException('L’archive téléchargée est absente.', 409);
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new UpdaterException('L’archive ZIP est illisible.', 500);
        }

        try {
            $prefix = $this->findPrefix($zip);
            $files = $this->zipFiles($zip, $prefix);
            $total = count($files);
            if ($total === 0) {
                throw new UpdaterException('L’archive ZIP ne contient aucun fichier.', 500);
            }
            $index = (int) ($this->state['extract']['index'] ?? 0);
            if ($index < 0 || $index > $total) {
                $index = 0;
            }
            $destination = $this->stateDir . '/release';
            if ($index === 0) {
                if (is_dir($destination)) {
                    $this->removeTree($destination);
                }
                $this->ensureDirectory($destination, 0755);
            }

            $batch = array_slice($files, $index, self::EXTRACT_BATCH);
            $names = array_map(static fn (array $file): string => $file['name'], $batch);
            if ($names !== [] && !$zip->extractTo($destination, $names)) {
                throw new UpdaterException('La décompression de l’archive a échoué.', 500);
            }

            $index += count($batch);
            $this->state['extract'] = ['index' => $index, 'total' => $total, 'prefix' => $prefix];
            $this->saveState();

            if ($index < $total) {
                return $this->stepResult($index, $total, false, false, 'Décompression en cours…');
            }

            $base = $destination . '/' . $prefix;
            $this->verifyExtracted($base);
            $this->loadRemovals($base);
            $this->state['step'] = 3;
            $this->saveState();
            $this->log('info', 'Archive décompressée (' . $total . ' fichiers).');

            return $this->stepResult(
                $total,
                $total,
                true,
                false,
                'Archive décompressée. Vérifiez le SHA et les suppressions, puis appliquez.',
            );
        } finally {
            $zip->close();
        }
    }

    /** @return array{progress:array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepPrepare(): array
    {
        $release = $this->releaseData();
        $base = $this->stagingBase();
        foreach (['app', 'vendor'] as $required) {
            if (!is_dir($base . '/' . $required)) {
                throw new UpdaterException('L’archive ne contient pas ' . $required . '/.', 500);
            }
        }
        if (!is_dir($base . '/public/assets')) {
            throw new UpdaterException('L’archive ne contient pas public/assets/.', 500);
        }

        $this->writeMaintenance($release['version']);

        $suffix = is_string($this->state['backup']['suffix'] ?? null)
            ? $this->state['backup']['suffix']
            : gmdate('Ymd\THis') . '-' . bin2hex(random_bytes(2));
        $backedUp = is_array($this->state['backup']['dirs'] ?? null) ? $this->state['backup']['dirs'] : [];
        $this->state['backup'] = [
            'suffix' => $suffix,
            'dirs' => $backedUp,
            'removed' => [],
            'failed' => [],
        ];
        $this->saveState();

        foreach (self::REPLACED_DIRECTORIES as $name) {
            if (!is_dir($base . '/' . $name)) {
                continue;
            }
            $relative = $name;
            $this->renameForUpdate($relative, $suffix);
        }
        foreach (self::GENERATED_PUBLIC as $name) {
            if (!is_dir($base . '/public/' . $name)) {
                continue;
            }
            $this->renameForUpdate('public/' . $name, $suffix);
        }

        $this->applyRemovals();
        $this->state['step'] = 4;
        $this->saveState();

        return $this->stepResult(1, 1, false, false, 'Anciens dossiers conservés et suppressions appliquées.');
    }

    /** @return array{progress:array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepApply(): array
    {
        $base = $this->stagingBase();

        foreach (self::REPLACED_DIRECTORIES as $name) {
            $source = $base . '/' . $name;
            $destination = $this->root . '/' . $name;
            if (!is_dir($source)) {
                continue;
            }
            if (is_link($source)) {
                throw new UpdaterException('Lien symbolique refusé dans l’archive : ' . $name, 500);
            }
            if (is_dir($destination)) {
                $this->removeTree($destination);
            }
            $this->moveDirectory($source, $destination);
        }

        foreach (self::GENERATED_PUBLIC as $name) {
            $source = $base . '/public/' . $name;
            $destination = $this->root . '/public/' . $name;
            if (!is_dir($source)) {
                continue;
            }
            if (is_link($source)) {
                throw new UpdaterException('Lien symbolique refusé dans l’archive : public/' . $name, 500);
            }
            if (is_dir($destination)) {
                $this->removeTree($destination);
            }
            $this->moveDirectory($source, $destination);
        }

        $this->copyPublic($base . '/public');
        $this->copyConfig($base . '/config');
        $this->copyRootFiles($base);
        $this->copyTools($base . '/tools');
        @chmod($this->root . '/bin/wm', 0755);

        $this->state['step'] = 5;
        $this->saveState();
        $this->log('info', 'Nouveaux fichiers installés.');

        return $this->stepResult(1, 1, false, false, 'Nouveaux fichiers installés.');
    }

    /** @return array{progress:array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepFinish(): array
    {
        $release = $this->releaseData();
        $errors = [];

        $versionFile = $this->root . '/app/Support/Version.php';
        $versionContent = @file_get_contents($versionFile);
        if (!is_string($versionContent)
            || preg_match('/CURRENT\s*=\s*\'([^\']+)\'/', $versionContent, $matches) !== 1
            || $matches[1] !== $release['version']) {
            $errors[] = 'app/Support/Version.php ne correspond pas à la version cible.';
        }
        if (!is_file($this->root . '/vendor/autoload.php')) {
            $errors[] = 'vendor/autoload.php est absent.';
        }
        if (!is_file($this->root . '/public/index.php')) {
            $errors[] = 'public/index.php est absent.';
        }
        $manifest = $this->root . '/public/assets/.vite/manifest.json';
        if (!is_file($manifest)) {
            $errors[] = 'Le manifeste Vite est absent.';
        } else {
            $json = json_decode((string) @file_get_contents($manifest), true);
            if (!is_array($json)) {
                $errors[] = 'Le manifeste Vite est invalide.';
            }
        }
        if (!is_file($this->root . '/config/Configuration.php')) {
            $errors[] = 'config/Configuration.php est absent.';
        }
        if ($errors !== []) {
            $this->state['error'] = implode(' ', $errors);
            $this->saveState();
            throw new UpdaterException(
                'Vérifications finales échouées : ' . implode(' ', $errors),
                500,
                ['errors' => $errors, 'backup' => $this->state['backup']['dirs'] ?? []],
            );
        }

        $deleted = [];
        $backupDirs = is_array($this->state['backup']['dirs'] ?? null) ? $this->state['backup']['dirs'] : [];
        foreach ($backupDirs as $relative) {
            if (!is_string($relative)) {
                continue;
            }
            $path = $this->root . '/' . $relative;
            try {
                $this->removeTree($path);
                $deleted[] = $relative;
            } catch (Throwable) {
                $this->warning('Suppression incomplète de ' . $relative . '.');
            }
        }
        $this->state['backup']['deleted'] = $deleted;

        foreach (['release.zip', 'release.zip.part'] as $file) {
            @unlink($this->stateDir . '/' . $file);
        }
        $releaseDir = $this->stateDir . '/release';
        if (is_dir($releaseDir)) {
            $this->removeTree($releaseDir);
        }
        $this->removeMaintenance();
        $this->invalidateOpcache();

        $this->state['step'] = 6;
        $this->state['status'] = 'done';
        $this->state['finished_at'] = gmdate('c');
        $this->saveState();
        $this->log('info', 'Mise à jour terminée vers ' . $release['version'] . '.');

        return $this->stepResult(1, 1, false, true, 'Mise à jour terminée.');
    }

    /**
     * @return array{version:string, tag:string, html_url:string, published_at:?string, source:string, asset:array{name:string, url:string, size:int, sha256:string}}
     */
    private function releaseData(): array
    {
        $release = $this->state['release'] ?? null;
        if (!is_array($release) || !is_array($release['asset'] ?? null)) {
            throw new UpdaterException('L’état de mise à jour est incomplet.', 409);
        }
        $asset = $release['asset'];
        foreach (['version', 'tag', 'html_url'] as $key) {
            if (!is_string($release[$key] ?? null) || $release[$key] === '') {
                throw new UpdaterException('L’état de mise à jour est incomplet.', 409);
            }
        }
        foreach (['name', 'url', 'sha256'] as $key) {
            if (!is_string($asset[$key] ?? null) || $asset[$key] === '') {
                throw new UpdaterException('L’état de mise à jour est incomplet.', 409);
            }
        }
        if (preg_match('/\A[a-f0-9]{64}\z/', $asset['sha256']) !== 1) {
            throw new UpdaterException('Le SHA-256 de la release est invalide.', 409);
        }

        return [
            'version' => $release['version'],
            'tag' => $release['tag'],
            'html_url' => $release['html_url'],
            'published_at' => is_string($release['published_at'] ?? null) ? $release['published_at'] : null,
            'source' => is_string($release['source'] ?? null) ? $release['source'] : '',
            'asset' => [
                'name' => $asset['name'],
                'url' => $asset['url'],
                'size' => is_int($asset['size'] ?? null) ? $asset['size'] : 0,
                'sha256' => $asset['sha256'],
            ],
        ];
    }

    private function httpDownload(string $url, string $destination): void
    {
        $parts = parse_url($url);
        if ($parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== 'github.com') {
            throw new UpdaterException('URL d’archive invalide.', 400);
        }
        $handle = @fopen($destination, 'wb');
        if ($handle === false) {
            throw new UpdaterException('Impossible de créer le fichier de téléchargement.', 500);
        }
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($handle);
            throw new UpdaterException('Initialisation cURL impossible.', 500);
        }

        $options = [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_MAXFILESIZE => self::MAX_ARCHIVE_BYTES,
            CURLOPT_USERAGENT => 'php-website-manager-updater/1',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        unset($ch);
        fclose($handle);

        if ($ok === false || $status < 200 || $status >= 300) {
            @unlink($destination);
            throw new UpdaterException(
                'Téléchargement GitHub échoué'
                . ($status > 0 ? ' (HTTP ' . $status . ').' : '.')
                . ($error !== '' ? ' ' . $error : ''),
                502,
            );
        }
    }

    private function findPrefix(ZipArchive $zip): string
    {
        $prefix = null;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name)) {
                continue;
            }
            if (preg_match('#\A([^/]+)/app/Support/Version\.php\z#', $name, $matches) === 1) {
                if ($prefix !== null && $prefix !== $matches[1]) {
                    throw new UpdaterException('L’archive contient plusieurs racines.', 500);
                }
                $prefix = $matches[1];
            }
        }
        if ($prefix === null || preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $prefix) !== 1) {
            throw new UpdaterException('L’archive ne contient pas l’application attendue.', 500);
        }

        return $prefix;
    }

    /**
     * @return list<array{name:string, rel:string}>
     */
    private function zipFiles(ZipArchive $zip, string $prefix): array
    {
        $files = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = $zip->getNameIndex($index);
            if (!is_string($name) || !str_starts_with($name, $prefix . '/')) {
                continue;
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $relative = substr($name, strlen($prefix) + 1);
            if ($relative === ''
                || str_contains($relative, '\\')
                || str_contains($relative, "\0")
                || str_starts_with($relative, '/')) {
                throw new UpdaterException('Chemin d’archive invalide.', 500);
            }
            foreach (explode('/', $relative) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new UpdaterException('Chemin d’archive invalide : ' . $relative, 500);
                }
            }
            if ($this->isSymlink($zip, $index)) {
                throw new UpdaterException('Lien symbolique refusé dans l’archive : ' . $relative, 500);
            }
            $files[] = ['name' => $name, 'rel' => $relative];
        }

        return $files;
    }

    private function isSymlink(ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes)) {
            return false;
        }
        if ($opsys !== ZipArchive::OPSYS_UNIX) {
            return false;
        }

        return (($attributes >> 16) & 0xF000) === 0xA000;
    }

    private function verifyExtracted(string $base): void
    {
        $release = $this->releaseData();
        $versionFile = $base . '/app/Support/Version.php';
        $content = @file_get_contents($versionFile);
        if (!is_string($content)
            || preg_match('/CURRENT\s*=\s*\'([^\']+)\'/', $content, $matches) !== 1
            || $matches[1] !== $release['version']) {
            throw new UpdaterException('La version de l’archive ne correspond pas à la release.', 500);
        }

        $composerFile = $base . '/composer.json';
        $composer = @file_get_contents($composerFile);
        if (is_string($composer)) {
            $data = json_decode($composer, true);
            $constraint = is_array($data) ? ($data['require']['php'] ?? null) : null;
            if (is_string($constraint) && !$this->phpSatisfies(PHP_VERSION, $constraint)) {
                throw new UpdaterException(
                    'Cette release exige PHP ' . $constraint . ' ; le serveur utilise PHP ' . PHP_VERSION . '.',
                    500,
                );
            }
        }
    }

    private function phpSatisfies(string $current, string $constraint): bool
    {
        $constraint = trim($constraint);
        if (preg_match('/\A>=\s*([0-9][0-9.]*)\z/', $constraint, $matches) === 1) {
            return version_compare($current, $matches[1], '>=');
        }
        if (preg_match('/\A\^\s*([0-9]+)\.([0-9]+)(?:\.[0-9]+)?\z/', $constraint, $matches) === 1) {
            $major = (int) $matches[1];
            $minor = (int) $matches[2];
            if ($major === 0) {
                return version_compare($current, '0.' . $minor . '.0', '>=')
                    && version_compare($current, '0.' . ($minor + 1) . '.0', '<');
            }
            return version_compare($current, $major . '.' . $minor . '.0', '>=')
                && version_compare($current, ($major + 1) . '.0.0', '<');
        }
        if (preg_match('/\A~\s*([0-9]+)\.([0-9]+)(?:\.[0-9]+)?\z/', $constraint, $matches) === 1) {
            return version_compare($current, $matches[1] . '.' . $matches[2] . '.0', '>=')
                && version_compare($current, $matches[1] . '.' . ((int) $matches[2] + 1) . '.0', '<');
        }
        if (preg_match('/\A([0-9]+)\.([0-9]+)\.\*\z/', $constraint, $matches) === 1) {
            return str_starts_with($current, $matches[1] . '.' . $matches[2] . '.');
        }

        return true;
    }

    private function loadRemovals(string $base): void
    {
        $path = $base . '/updater/removals.json';
        $paths = [];
        $warnings = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            try {
                $data = json_decode((string) $raw, true, 16, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new UpdaterException('updater/removals.json est illisible.', 500);
            }
            if (!is_array($data) || array_is_list($data)) {
                throw new UpdaterException('updater/removals.json doit être un objet.', 500);
            }
            $list = $data['remove'] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                throw new UpdaterException('updater/removals.json : remove doit être une liste.', 500);
            }
            foreach ($list as $entry) {
                if (!is_string($entry)) {
                    $warnings[] = 'Entrée de suppression invalide ignorée.';
                    continue;
                }
                $check = self::validateRemovalPath($entry);
                if ($check['ok']) {
                    $paths[] = $check['path'];
                } else {
                    $warnings[] = $check['reason'];
                }
            }
        }

        $this->state['removals'] = ['paths' => $paths, 'warnings' => $warnings];
        $this->saveState();
    }

    private function applyRemovals(): void
    {
        $paths = is_array($this->state['removals']['paths'] ?? null) ? $this->state['removals']['paths'] : [];
        $removed = [];
        $failed = [];
        foreach ($paths as $relative) {
            if (!is_string($relative)) {
                continue;
            }
            $check = self::validateRemovalPath($relative);
            if (!$check['ok']) {
                $failed[] = $check['reason'];
                continue;
            }
            $target = $this->root . '/' . $check['path'];
            if (!file_exists($target) && !is_link($target)) {
                $removed[] = $check['path'] . ' (absent)';
                continue;
            }
            try {
                $this->deletePath($target);
                $removed[] = $check['path'];
            } catch (Throwable $error) {
                $failed[] = $check['path'] . ' : ' . $error->getMessage();
            }
        }
        $this->state['removals']['removed'] = $removed;
        $this->state['removals']['failed'] = $failed;
        $this->saveState();
    }

    /** @return array{ok:bool, path:string, reason:string} */
    public static function validateRemovalPath(string $path): array
    {
        $path = trim($path);
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return ['ok' => false, 'path' => '', 'reason' => 'Chemin de suppression invalide : ' . $path];
        }
        $segments = explode('/', $path);
        if (count($segments) < 2) {
            return ['ok' => false, 'path' => '', 'reason' => 'Suppression trop large refusée : ' . $path];
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return ['ok' => false, 'path' => '', 'reason' => 'Chemin de suppression invalide : ' . $path];
            }
        }
        $normalized = implode('/', $segments);
        $top = $segments[0];
        if ($top !== 'public' && $top !== 'var') {
            return ['ok' => false, 'path' => '', 'reason' => 'Suppression hors public/var refusée : ' . $path];
        }
        if ($normalized === 'public/.htaccess'
            || $normalized === 'public/.htpasswd'
            || $normalized === 'public/.user.ini'
            || str_starts_with($normalized, 'public/updater_')
            || str_starts_with($normalized, 'var/updates/')) {
            return ['ok' => false, 'path' => '', 'reason' => 'Chemin protégé refusé : ' . $path];
        }

        return ['ok' => true, 'path' => $normalized, 'reason' => ''];
    }

    private function deletePath(string $path): void
    {
        $parent = realpath(dirname($path));
        $root = realpath($this->root);
        if ($parent === false || $root === false || !str_starts_with($parent . '/', $root . '/')) {
            throw new RuntimeException('Chemin hors de la racine refusé.');
        }
        if (is_link($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException('Suppression du lien impossible.');
            }
            return;
        }
        if (is_file($path)) {
            if (!@unlink($path)) {
                throw new RuntimeException('Suppression du fichier impossible.');
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            if (is_link($child)) {
                @unlink($child);
                continue;
            }
            if (is_dir($child)) {
                $this->deletePath($child);
                continue;
            }
            if (!@unlink($child)) {
                throw new RuntimeException('Suppression impossible : ' . $entry);
            }
        }
        if (!@rmdir($path)) {
            throw new RuntimeException('Suppression du dossier impossible.');
        }
    }

    private function renameForUpdate(string $relative, string $suffix): void
    {
        $current = $this->root . '/' . $relative;
        $backupRelative = $relative . '.old-' . $suffix;
        $backup = $this->root . '/' . $backupRelative;
        if (!is_dir($current)) {
            if (is_dir($backup)) {
                return;
            }
            throw new UpdaterException('Dossier attendu introuvable : ' . $relative, 500);
        }
        if (is_link($current)) {
            throw new UpdaterException('Lien symbolique refusé : ' . $relative, 500);
        }
        if (is_dir($backup)) {
            return;
        }
        if (!@rename($current, $backup)) {
            throw new UpdaterException('Impossible de préparer le dossier ' . $relative . '.', 500);
        }
        $dirs = is_array($this->state['backup']['dirs'] ?? null) ? $this->state['backup']['dirs'] : [];
        $dirs[] = $backupRelative;
        $this->state['backup']['dirs'] = array_values(array_unique($dirs));
        $this->saveState();
    }

    private function copyPublic(string $source): void
    {
        if (!is_dir($source)) {
            return;
        }
        $destination = $this->root . '/public';
        $this->ensureDirectory($destination, 0755);

        $htaccess = $source . '/.htaccess';
        if (is_file($htaccess)) {
            $target = $destination . '/.htaccess';
            if (!is_file($target)) {
                $this->copyFile($htaccess, $target);
            } elseif (!$this->sameFile($htaccess, $target)) {
                $this->copyFile($htaccess, $destination . '/.htaccess.new');
                $this->warning(
                    'public/.htaccess existant conservé ; la nouvelle version est dans public/.htaccess.new, à fusionner.',
                );
            }
        }

        $skip = array_merge(self::GENERATED_PUBLIC, ['.htaccess', '.htpasswd', '.user.ini']);
        $this->copyTreeFiltered($source, $destination, static function (string $relative) use ($skip): bool {
            $top = explode('/', $relative)[0];
            return !in_array($top, $skip, true);
        });
    }

    private function copyConfig(string $source): void
    {
        if (!is_dir($source)) {
            return;
        }
        $destination = $this->root . '/config';
        $this->ensureDirectory($destination, 0700);
        $this->copyTreeFiltered($source, $destination, static function (string $relative): bool {
            if ($relative === 'Configuration.php') {
                return false;
            }
            if ($relative === 'users.json' || str_starts_with($relative, 'users.json.')) {
                return false;
            }
            if (str_starts_with($relative, 'credentials/')) {
                return false;
            }

            return true;
        });
    }

    private function copyRootFiles(string $source): void
    {
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            if (!is_file($from) || is_link($from)) {
                continue;
            }
            $this->copyFile($from, $this->root . '/' . $entry);
        }
    }

    /**
     * Les outils sont mis à jour sans toucher à conf.php ni aux archives
     * téléchargées localement par l'utilisateur.
     */
    private function copyTools(string $source): void
    {
        if (!is_dir($source)) {
            return;
        }
        $destination = $this->root . '/tools';
        $this->ensureDirectory($destination, 0755);
        $this->copyTreeFiltered($source, $destination, static function (string $relative): bool {
            if ($relative === 'download_backups/conf.php') {
                return false;
            }
            if (str_starts_with($relative, 'download_backups/backups/')) {
                return false;
            }
            $base = basename($relative);
            if ($base === '.sync.lock' || str_contains($base, '.part.')) {
                return false;
            }
            return true;
        });
    }

    /**
     * @param callable(string): bool $allowed
     */
    private function copyTreeFiltered(string $source, string $destination, callable $allowed, string $relative = ''): void
    {
        $this->ensureDirectory($destination, $relative === '' ? 0755 : 0755);
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $currentRelative = $relative === '' ? $entry : $relative . '/' . $entry;
            $from = $source . '/' . $entry;
            $to = $destination . '/' . $entry;
            if (is_link($from)) {
                throw new UpdaterException('Lien symbolique refusé dans l’archive : ' . $currentRelative, 500);
            }
            if (is_dir($from)) {
                $this->copyTreeFiltered($from, $to, $allowed, $currentRelative);
                continue;
            }
            if (!$allowed($currentRelative)) {
                continue;
            }
            $this->copyFile($from, $to);
        }
    }

    private function copyFile(string $source, string $destination): void
    {
        $directory = dirname($destination);
        $this->ensureDirectory($directory, 0755);
        $temporary = $destination . '.tmp.' . bin2hex(random_bytes(4));
        if (!@copy($source, $temporary)) {
            throw new UpdaterException('Impossible de copier ' . basename($destination) . '.', 500);
        }
        @chmod($temporary, 0644);
        if (!@rename($temporary, $destination)) {
            @unlink($temporary);
            throw new UpdaterException('Impossible de publier ' . basename($destination) . '.', 500);
        }
    }

    private function sameFile(string $left, string $right): bool
    {
        $leftHash = hash_file('sha256', $left);
        $rightHash = hash_file('sha256', $right);

        return is_string($leftHash) && is_string($rightHash) && hash_equals($leftHash, $rightHash);
    }

    private function moveDirectory(string $source, string $destination): void
    {
        if (@rename($source, $destination)) {
            return;
        }
        $this->copyTree($source, $destination);
        $this->removeTree($source);
    }

    private function copyTree(string $source, string $destination): void
    {
        $this->ensureDirectory($destination, 0755);
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $destination . '/' . $entry;
            if (is_link($from)) {
                throw new UpdaterException('Lien symbolique refusé dans l’archive : ' . $entry, 500);
            }
            if (is_dir($from)) {
                $this->copyTree($from, $to);
                continue;
            }
            $this->copyFile($from, $to);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (file_exists($path) || is_link($path)) {
                @unlink($path);
            }
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    private function ensureDirectory(string $path, int $mode): void
    {
        if (is_link($path)) {
            throw new UpdaterException('Le dossier cible est un lien symbolique.', 500);
        }
        if (!is_dir($path)) {
            if (!mkdir($path, $mode, true) && !is_dir($path)) {
                throw new UpdaterException('Impossible de créer un dossier de mise à jour.', 500);
            }
            @chmod($path, $mode);
        }
    }

    private function stagingBase(): string
    {
        $prefix = $this->state['extract']['prefix'] ?? null;
        if (!is_string($prefix) || preg_match('/\A[A-Za-z0-9._-]{1,100}\z/', $prefix) !== 1) {
            throw new UpdaterException('La décompression n’est pas terminée.', 409);
        }
        $base = $this->stateDir . '/release/' . $prefix;
        if (!is_dir($base)) {
            throw new UpdaterException('Les fichiers décompressés sont absents.', 409);
        }

        return $base;
    }

    private function writeMaintenance(string $version): void
    {
        $directory = $this->root . '/var';
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            $this->warning('Impossible de créer var/ pour le mode maintenance.');
            return;
        }
        $payload = json_encode([
            'started_at' => gmdate('c'),
            'version' => $version,
            'updater' => $this->id,
        ], JSON_UNESCAPED_SLASHES);
        if (!is_string($payload)
            || @file_put_contents($directory . '/maintenance', $payload . "\n", LOCK_EX) === false) {
            $this->warning('Impossible d’activer le mode maintenance.');
        }
    }

    private function removeMaintenance(): void
    {
        $file = $this->root . '/var/maintenance';
        if (is_file($file) || is_link($file)) {
            @unlink($file);
        }
    }

    private function invalidateOpcache(): void
    {
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        foreach ([
            'app/Support/Version.php',
            'public/index.php',
            'public/api.php',
            'vendor/autoload.php',
            'vendor/composer/autoload_classmap.php',
            'vendor/composer/autoload_static.php',
        ] as $relative) {
            $path = $this->root . '/' . $relative;
            if (is_file($path)) {
                @opcache_invalidate($path, true);
            }
        }
    }

    private function loadConfiguration(): void
    {
        $path = $this->root . '/config/Configuration.php';
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new UpdaterException('La configuration de l’application est introuvable.', 500);
        }
        $config = require $path;
        if (!is_array($config) || array_is_list($config)) {
            throw new UpdaterException('La configuration de l’application est invalide.', 500);
        }
        $this->config = $config;
        $dataDir = $config['app']['data_dir'] ?? ($this->root . '/var');
        if (!is_string($dataDir) || $dataDir === '' || $dataDir[0] !== '/') {
            throw new UpdaterException('app.data_dir est invalide.', 500);
        }
        $dataDir = rtrim($dataDir, '/');
        $public = realpath($this->root . '/public');
        $real = realpath($dataDir);
        if ($public === false || $real === false || str_starts_with($real . '/', $public . '/')) {
            throw new UpdaterException('Le dossier de données est invalide.', 500);
        }
        if (is_link($dataDir) || !is_dir($dataDir) || !is_writable($dataDir)) {
            throw new UpdaterException('Le dossier de données n’est pas accessible en écriture.', 500);
        }
        $this->dataDir = $dataDir;
    }

    /** @return array<string, mixed> */
    private function readState(): array
    {
        $path = $this->stateDir . '/state.json';
        if (is_link($path) || !is_file($path)) {
            throw new UpdaterException(
                'Préparez la mise à jour depuis le tableau de bord avant d’ouvrir cette page.',
                409,
            );
        }
        $raw = @file_get_contents($path);
        try {
            $data = json_decode((string) $raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new UpdaterException('L’état de la mise à jour est illisible.', 500);
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new UpdaterException('L’état de la mise à jour est invalide.', 500);
        }

        return $data;
    }

    private function saveState(): void
    {
        $this->state['updated_at'] = gmdate('c');
        try {
            $json = json_encode(
                $this->state,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw new UpdaterException('Impossible de sérialiser l’état de la mise à jour.', 500);
        }
        $temporary = $this->stateDir . '/state.json.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($temporary, $json . "\n", LOCK_EX) === false) {
            throw new UpdaterException('Impossible d’écrire l’état de la mise à jour.', 500);
        }
        @chmod($temporary, 0600);
        if (!@rename($temporary, $this->stateDir . '/state.json')) {
            @unlink($temporary);
            throw new UpdaterException('Impossible de publier l’état de la mise à jour.', 500);
        }
    }

    /** @return resource */
    private function acquireLock()
    {
        $handle = @fopen($this->stateDir . '/lock', 'c');
        if ($handle === false) {
            throw new UpdaterException('Impossible de verrouiller la mise à jour.', 500);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new UpdaterException('Une étape de mise à jour est déjà en cours.', 409);
        }

        return $handle;
    }

    /** @param resource $handle */
    private function releaseLock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    private function assertSameOrigin(): void
    {
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
        if (is_string($site) && !in_array($site, ['same-origin', 'none'], true)) {
            throw new UpdaterException('Origine de la requête refusée.', 403);
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (!is_string($origin) || $origin === '') {
            return;
        }
        $originHost = parse_url($origin, PHP_URL_HOST);
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $host = (string) preg_replace('/:\d+\z/', '', $host);
        if (!is_string($originHost) || strcasecmp($originHost, $host) !== 0) {
            throw new UpdaterException('Origine de la requête refusée.', 403);
        }
    }

    public static function dashboardUrl(?string $script = null): string
    {
        $script ??= (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $base = rtrim(dirname(dirname($script)), '/');
        // En mutualisé sans Alias, la réécriture interne vers public/ expose
        // /public dans SCRIPT_NAME : l'outil vit dans public/updater_<id>/ et
        // le tableau de bord se trouve un niveau au-dessus de public/.
        if (basename($base) === 'public') {
            $base = rtrim(dirname($base), '/');
        }

        return $base === '' ? '/' : $base . '/';
    }

    /** @return array{progress:?array{current:int,total:int}, paused:bool, done:bool, message:string} */
    private function stepResult(
        int $current,
        int $total,
        bool $paused,
        bool $done,
        string $message,
    ): array {
        return [
            'progress' => ['current' => $current, 'total' => $total],
            'paused' => $paused,
            'done' => $done,
            'message' => $message,
        ];
    }

    /**
     * @param null|array{current:int,total:int} $progress
     * @return array<string, mixed>
     */
    private function outcome(int $nextStep, ?array $progress, bool $done, bool $paused, string $message): array
    {
        return [
            'next_step' => $nextStep,
            'progress' => $progress,
            'done' => $done,
            'paused' => $paused,
            'message' => $message,
            'warnings' => is_array($this->state['warnings'] ?? null) ? $this->state['warnings'] : [],
        ];
    }

    private function warning(string $message): void
    {
        $warnings = is_array($this->state['warnings'] ?? null) ? $this->state['warnings'] : [];
        $warnings[] = $message;
        $this->state['warnings'] = array_slice($warnings, -50);
        $this->log('warning', $message);
    }

    private function log(string $level, string $message): void
    {
        $record = [
            'ts' => gmdate('c'),
            'level' => $level,
            'message' => $message,
            'id' => $this->id,
        ];
        $log = is_array($this->state['log'] ?? null) ? $this->state['log'] : [];
        $log[] = $record;
        $this->state['log'] = array_slice($log, -100);

        $directory = $this->dataDir . '/logs';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            return;
        }
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($line)) {
            @file_put_contents(
                $directory . '/updater-' . gmdate('Y-m-d') . '.jsonl',
                $line . "\n",
                FILE_APPEND | LOCK_EX,
            );
        }
    }
}
