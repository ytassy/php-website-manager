<?php

declare(strict_types=1);

namespace WebsiteManager\Updates;

use JsonException;
use RuntimeException;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Version;

/**
 * Prépare et nettoie l'utilitaire de mise à jour.
 *
 * Le service ne télécharge rien et ne remplace aucun fichier : il vérifie la
 * release, copie le dossier updater/ dans public/updater_<id>/ et écrit un
 * état privé dans var/updates/<id>/. L'utilitaire autonome fait le reste.
 */
final class UpdateService
{
    private const ID_PATTERN = '\A[a-f0-9]{16}\z';
    private const ACTIVE_SECONDS = 7200;
    private const BUSY_SECONDS = 3600;

    public function __construct(
        private readonly Configuration $config,
        private readonly Logger $logger,
        private readonly ?UpdateChecker $checker = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function status(bool $force = false): array
    {
        $status = ($this->checker ?? $this->checker())->check($force);
        $updates = $this->config->updates();
        $preflight = $this->preflight();

        $status['enabled'] = $updates['enabled'];
        $status['can_prepare'] = $updates['enabled']
            && ($status['available'] ?? false) === true
            && $preflight['ok'];
        $status['blocked_reasons'] = $preflight['errors'];
        $status['leftovers'] = $this->leftovers();

        return $status;
    }

    /**
     * Prépare une mise à jour et retourne le lien de l'utilitaire.
     *
     * @return array<string, mixed>
     */
    public function prepare(bool $force = false): array
    {
        $preflight = $this->preflight();
        if (!$preflight['ok']) {
            throw new HttpException(409, 'UPDATE_BLOCKED', implode(' ', $preflight['errors']));
        }

        $checker = $this->checker ?? $this->checker();
        $status = $checker->check($force);
        $target = $status['latest'] ?? null;
        if (($status['available'] ?? false) !== true || !is_string($target)) {
            throw new HttpException(400, 'UPDATE_UNAVAILABLE', 'Aucune mise à jour disponible.');
        }
        $tag = is_string($status['tag'] ?? null) ? $status['tag'] : 'v' . $target;

        try {
            $release = $checker->release($target, $tag);
        } catch (RuntimeException $error) {
            throw new HttpException(502, 'UPDATE_RELEASE_FAILED', $error->getMessage());
        }
        if (version_compare($release['version'], Version::CURRENT, '<=')) {
            throw new HttpException(400, 'UPDATE_UNAVAILABLE', 'Cette version est déjà installée.');
        }

        $id = $this->createId();
        $stateDir = $this->stateDir($id);
        $folder = $this->folder($id);
        if (is_dir($stateDir) || is_dir($folder)) {
            throw new HttpException(409, 'UPDATE_CONFLICT', 'Un dossier de mise à jour existe déjà.');
        }

        try {
            $this->ensureDirectory($stateDir, 0700);
            $this->copyTree($this->config->root() . '/updater', $folder, 0755);
            $now = gmdate('c');
            JsonFile::write($stateDir . '/state.json', [
                'id' => $id,
                'status' => 'prepared',
                'step' => 1,
                'created_at' => $now,
                'updated_at' => $now,
                'current' => Version::CURRENT,
                'repository' => $this->config->updates()['repository'],
                'release' => $release,
                'warnings' => [],
                'log' => [],
            ], 0600);
        } catch (\Throwable $error) {
            $this->removeTree($folder);
            $this->removeTree($stateDir);
            $this->logger->error('Préparation de mise à jour échouée.', [
                'error' => $error->getMessage(),
            ]);
            throw new HttpException(500, 'UPDATE_PREPARE_FAILED', 'La mise à jour n’a pas pu être préparée.');
        }

        return [
            'id' => $id,
            'url' => $this->urlFor($id),
            'version' => $release['version'],
            'sha256' => $release['asset']['sha256'],
            'html_url' => $release['html_url'],
            'size' => $release['asset']['size'],
        ];
    }

    /**
     * @return array{ok:bool, errors:list<string>}
     */
    public function preflight(): array
    {
        $errors = [];
        $updates = $this->config->updates();
        $root = $this->config->root();

        if (!$updates['enabled']) {
            $errors[] = 'Les mises à jour intégrées sont désactivées dans la configuration.';
        }
        if (file_exists($root . '/.git')) {
            $errors[] = 'Mise à jour indisponible depuis un checkout de développement.';
        }
        if (!is_file($root . '/updater/index.php')) {
            $errors[] = 'Le dossier updater/ est absent : une mise à jour manuelle est requise.';
        }

        $directories = [
            'la racine' => [$root, false],
            'public/' => [$root . '/public', true],
            'config/' => [$root . '/config', true],
            'app/' => [$root . '/app', true],
            'vendor/' => [$root . '/vendor', true],
            'updater/' => [$root . '/updater', true],
            'var/' => [$this->config->dataDir(), true],
        ];
        foreach ($directories as $label => [$path, $rejectLink]) {
            if (!is_dir($path) || ($rejectLink && is_link($path))) {
                $errors[] = 'Chemin introuvable ou invalide : ' . $label;
                continue;
            }
            if (!is_writable($path)) {
                $errors[] = 'Le serveur PHP ne peut pas écrire dans ' . $label . '.';
            }
        }

        if (!class_exists(\ZipArchive::class)) {
            $errors[] = 'L’extension ZIP de PHP est absente.';
        }
        if (!function_exists('curl_init')) {
            $errors[] = 'L’extension cURL de PHP est absente.';
        }
        if (function_exists('disk_free_space')) {
            $free = @disk_free_space($root);
            if (is_float($free) && $free < 100 * 1024 * 1024) {
                $errors[] = 'Espace disque insuffisant (100 Mo requis).';
            }
        }
        if ($this->activePrepared() !== null) {
            $errors[] = 'Une mise à jour est déjà préparée ; ouvrez-la ou nettoyez-la.';
        }

        return ['ok' => $errors === [], 'errors' => $errors];
    }

    /** @return list<array<string, mixed>> */
    public function leftovers(): array
    {
        $public = $this->config->root() . '/public';
        $items = [];
        foreach (glob($public . '/updater_*', GLOB_ONLYDIR) ?: [] as $folder) {
            $id = substr(basename($folder), strlen('updater_'));
            if (preg_match('/' . self::ID_PATTERN . '/', $id) !== 1 || is_link($folder)) {
                continue;
            }
            $state = $this->readState($id);
            $status = $state !== null && is_string($state['status'] ?? null) ? $state['status'] : 'orphan';
            $updatedAt = $state !== null && is_string($state['updated_at'] ?? null) ? $state['updated_at'] : null;
            $release = $state !== null && is_array($state['release'] ?? null) ? $state['release'] : [];
            $asset = is_array($release['asset'] ?? null) ? $release['asset'] : [];
            $items[] = [
                'id' => $id,
                'url' => $this->urlFor($id),
                'status' => $status,
                'active' => in_array($status, ['prepared', 'running', 'paused'], true)
                    && $this->isRecent($updatedAt, self::ACTIVE_SECONDS),
                'version' => is_string($release['version'] ?? null) ? $release['version'] : null,
                'html_url' => is_string($release['html_url'] ?? null) ? $release['html_url'] : null,
                'sha256' => is_string($asset['sha256'] ?? null) ? $asset['sha256'] : null,
                'created_at' => $state !== null && is_string($state['created_at'] ?? null) ? $state['created_at'] : null,
                'updated_at' => $updatedAt,
            ];
        }

        usort(
            $items,
            static fn (array $left, array $right): int => strcmp(
                (string) ($right['created_at'] ?? ''),
                (string) ($left['created_at'] ?? ''),
            ),
        );

        return $items;
    }

    /** @return array<string, mixed> */
    public function cleanup(string $id, bool $force = false): array
    {
        if (preg_match('/' . self::ID_PATTERN . '/', $id) !== 1) {
            throw new HttpException(400, 'VALIDATION', 'Identifiant de mise à jour invalide.');
        }

        $folder = $this->folder($id);
        $stateDir = $this->stateDir($id);
        if (!is_dir($folder) && !is_dir($stateDir)) {
            throw new HttpException(404, 'UPDATE_NOT_FOUND', 'Aucun dossier de mise à jour à supprimer.');
        }
        if (is_link($folder) || is_link($stateDir)) {
            throw new HttpException(409, 'UPDATE_CONFLICT', 'Le dossier de mise à jour est un lien symbolique.');
        }

        $state = $this->readState($id);
        $status = $state !== null && is_string($state['status'] ?? null) ? $state['status'] : '';
        $updatedAt = $state !== null && is_string($state['updated_at'] ?? null) ? $state['updated_at'] : null;
        if (!$force
            && in_array($status, ['prepared', 'running', 'paused'], true)
            && $this->isRecent($updatedAt, self::BUSY_SECONDS)) {
            throw new HttpException(
                409,
                'UPDATE_BUSY',
                'Cette mise à jour est encore active. Ouvrez-la ou attendez son expiration.',
            );
        }

        $this->removeTree($folder);
        $this->removeTree($stateDir);
        if (is_dir($folder) || is_dir($stateDir) || is_link($folder) || is_link($stateDir)) {
            throw new HttpException(
                500,
                'UPDATE_CLEANUP_FAILED',
                'Le dossier de mise à jour n’a pas pu être supprimé entièrement.',
            );
        }

        return ['id' => $id, 'deleted' => true];
    }

    /** @return array<string, mixed>|null */
    private function activePrepared(): ?array
    {
        foreach ($this->leftovers() as $item) {
            if (($item['active'] ?? false) === true) {
                return $item;
            }
        }

        return null;
    }

    private function createId(): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = bin2hex(random_bytes(8));
            if (!is_dir($this->stateDir($id)) && !is_dir($this->folder($id))) {
                return $id;
            }
        }

        throw new HttpException(500, 'UPDATE_PREPARE_FAILED', 'Impossible de générer un identifiant de mise à jour.');
    }

    private function checker(): UpdateChecker
    {
        return new UpdateChecker($this->config, $this->logger);
    }

    private function stateDir(string $id): string
    {
        return $this->config->dataDir() . '/updates/' . $id;
    }

    private function folder(string $id): string
    {
        return $this->config->root() . '/public/updater_' . $id;
    }

    private function urlFor(string $id): string
    {
        return $this->config->basePath() . '/updater_' . $id . '/index.php';
    }

    /** @return array<string, mixed>|null */
    private function readState(string $id): ?array
    {
        $path = $this->stateDir($id) . '/state.json';
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        try {
            return JsonFile::read($path, 1048576);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function isRecent(?string $value, int $seconds): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return false;
        }

        return $timestamp + $seconds > time();
    }

    private function ensureDirectory(string $path, int $mode): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Le dossier cible est un lien symbolique.');
        }
        if (!is_dir($path) && !mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException('Impossible de créer le dossier de mise à jour.');
        }
        @chmod($path, $mode);
    }

    private function copyTree(string $source, string $destination, int $directoryMode): void
    {
        if (!is_dir($source) || is_link($source)) {
            throw new RuntimeException('Le dossier updater/ est introuvable ou invalide.');
        }
        $this->ensureDirectory($destination, $directoryMode);
        foreach (scandir($source) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $from = $source . '/' . $entry;
            $to = $destination . '/' . $entry;
            if (is_link($from)) {
                throw new RuntimeException('Lien symbolique refusé dans updater/.');
            }
            if (is_dir($from)) {
                $this->copyTree($from, $to, 0755);
                continue;
            }
            if (!@copy($from, $to)) {
                throw new RuntimeException('Impossible de copier l’utilitaire de mise à jour.');
            }
            @chmod($to, 0644);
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
}
