<?php

declare(strict_types=1);

namespace WebsiteManager\Updates;

use JsonException;
use RuntimeException;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\JsonFile;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Version;

/**
 * Contrôle les releases GitHub.
 *
 * Le contrôle périodique lit version.json sur raw.githubusercontent.com :
 * cet hôte n'est pas soumis au quota de 60 requêtes/heure de l'API REST.
 * L'API n'est sollicitée qu'à la préparation d'une mise à jour, ou en repli
 * si version.json est inaccessible. Si l'API est elle-même limitée, l'URL
 * déterministe de l'archive et de son fichier .sha256 sert de secours.
 *
 * @phpstan-type Release array{
 *     version:string,
 *     tag:string,
 *     html_url:string,
 *     published_at:?string,
 *     source:string,
 *     asset:array{name:string, url:string, size:int, sha256:string}
 * }
 * @phpstan-type Cache array{
 *     repository:string,
 *     current:string,
 *     checked_at:int,
 *     latest:array{version:string, tag:string, source:string},
 *     release:?Release,
 *     release_checked_at:?int,
 *     error:?string
 * }
 */
final class UpdateChecker
{
    private const API_VERSION = '2022-11-28';

    /** Durée pendant laquelle la release résolue par l'API est réutilisée. */
    private const RELEASE_CACHE_SECONDS = 600;

    /** @var null|callable(string, list<string>): array{status:int, body:string, headers:array<string,string>, error:string} */
    private $fetcher;

    /**
     * @param null|callable(string, list<string>): array{status:int, body:string, headers:array<string,string>, error:string} $fetcher
     */
    public function __construct(
        private readonly Configuration $config,
        private readonly Logger $logger,
        ?callable $fetcher = null,
    ) {
        $this->fetcher = $fetcher;
    }

    /** @return array<string, mixed> */
    public function status(bool $force = false): array
    {
        return $this->check($force);
    }

    /** @return array<string, mixed> */
    public function check(bool $force = false): array
    {
        $updates = $this->config->updates();
        $repository = $updates['repository'];
        $cachePath = $this->cachePath();
        $cached = $this->readCache($cachePath, $repository);
        $now = time();

        if (!$force && $cached !== null && $cached['checked_at'] + $updates['check_ttl_minutes'] * 60 > $now) {
            return $this->statusFromCache($cached, false);
        }

        $response = $this->fetch($this->versionUrl($repository), ['Accept: application/json']);
        if ($response['status'] === 200) {
            try {
                $latest = $this->parseVersionFile($response['body']);
            } catch (RuntimeException $error) {
                return $this->failure(
                    $cached,
                    $now,
                    $cachePath,
                    $repository,
                    'version.json invalide : ' . $error->getMessage(),
                );
            }
            $cache = [
                'repository' => $repository,
                'current' => Version::CURRENT,
                'checked_at' => $now,
                'latest' => $latest,
                'release' => null,
                'release_checked_at' => null,
                'error' => null,
            ];
            if ($cached !== null
                && $cached['release'] !== null
                && $cached['release']['version'] === $latest['version']) {
                $cache['release'] = $cached['release'];
                $cache['release_checked_at'] = $cached['release_checked_at'];
            }
            $this->writeCache($cachePath, $cache);

            return $this->statusFromCache($cache, false);
        }

        return $this->failure(
            $cached,
            $now,
            $cachePath,
            $repository,
            $this->errorMessage($response, 'version.json'),
        );
    }

    /** @return array{version:string, tag:string, source:string} */
    private function parseVersionFile(string $body): array
    {
        try {
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('JSON illisible.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Objet JSON attendu.');
        }
        $rawVersion = $data['version'] ?? null;
        if (!is_string($rawVersion)) {
            throw new RuntimeException('Champ version absent.');
        }
        $version = self::normalizeVersion($rawVersion);
        if ($version === null) {
            throw new RuntimeException('Version invalide.');
        }
        $tag = $data['tag'] ?? ('v' . $version);
        if (!is_string($tag) || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $tag) !== 1) {
            throw new RuntimeException('Champ tag invalide.');
        }

        return ['version' => $version, 'tag' => $tag, 'source' => 'version.json'];
    }

    /**
     * Résout l'archive à installer : API GitHub puis URL déterministe.
     *
     * @return Release
     */
    public function release(string $targetVersion, string $targetTag = ''): array
    {
        $repository = $this->config->updates()['repository'];
        $cachePath = $this->cachePath();
        $cached = $this->readCache($cachePath, $repository);
        $now = time();

        if ($cached !== null
            && $cached['release'] !== null
            && $cached['release_checked_at'] !== null
            && $cached['release_checked_at'] + self::RELEASE_CACHE_SECONDS > $now
            && version_compare($cached['release']['version'], $targetVersion, '>=')) {
            return $cached['release'];
        }

        $api = $this->fetchApiRelease();
        if ($api['release'] !== null) {
            $release = $api['release'];
            if (version_compare($release['version'], Version::CURRENT, '<=')) {
                throw new RuntimeException('Aucune version plus récente n’est publiée sur GitHub.');
            }
            if (version_compare($release['version'], $targetVersion, '<')) {
                throw new RuntimeException(
                    'La release ' . $targetVersion . ' n’est pas encore publiée sur GitHub. Réessayez dans quelques minutes.',
                );
            }
            $this->cacheRelease($cachePath, $repository, $release, $now);
            return $release;
        }

        $tag = $targetTag !== '' ? $targetTag : 'v' . $targetVersion;
        $release = $this->deterministicRelease($targetVersion, $tag, $repository);
        $this->cacheRelease($cachePath, $repository, $release, $now);
        $this->logger->info('API GitHub indisponible ; archive résolue par URL déterministe.', [
            'version' => $targetVersion,
            'api_error' => $api['error'],
        ]);

        return $release;
    }

    public static function normalizeVersion(string $value): ?string
    {
        if (preg_match('/\A[vV]?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?)\z/', trim($value), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * @param Cache|null $cached
     * @return array<string, mixed>
     */
    private function failure(
        ?array $cached,
        int $now,
        string $cachePath,
        string $repository,
        string $message,
    ): array {
        if ($cached !== null) {
            $cached['checked_at'] = $now;
            $cached['error'] = $message;
            $this->writeCache($cachePath, $cached);
            $this->logger->warning('Contrôle de mise à jour en échec ; cache conservé.', ['error' => $message]);

            return $this->statusFromCache($cached, true);
        }

        // version.json inaccessible et aucun cache : un seul appel API de repli.
        $api = $this->fetchApiRelease();
        if ($api['release'] !== null) {
            $release = $api['release'];
            $cache = [
                'repository' => $repository,
                'current' => Version::CURRENT,
                'checked_at' => $now,
                'latest' => [
                    'version' => $release['version'],
                    'tag' => $release['tag'],
                    'source' => 'github-api',
                ],
                'release' => $release,
                'release_checked_at' => $now,
                'error' => $message,
            ];
            $this->writeCache($cachePath, $cache);

            return $this->statusFromCache($cache, false);
        }

        $this->logger->warning('Contrôle de mise à jour impossible.', [
            'error' => $message,
            'api_error' => $api['error'],
        ]);

        return $this->emptyStatus($message . ($api['error'] !== null ? ' ' . $api['error'] : ''));
    }

    /**
     * @return array{release:?Release, error:?string}
     */
    private function fetchApiRelease(): array
    {
        $repository = $this->config->updates()['repository'];
        $response = $this->fetch($this->apiUrl($repository), [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: ' . self::API_VERSION,
        ]);

        if ($response['status'] === 200) {
            try {
                return ['release' => $this->parseRelease($response['body']), 'error' => null];
            } catch (RuntimeException $error) {
                return ['release' => null, 'error' => 'Réponse GitHub invalide : ' . $error->getMessage()];
            }
        }

        return ['release' => null, 'error' => $this->errorMessage($response, 'API GitHub')];
    }

    /** @return Release */
    private function parseRelease(string $body): array
    {
        try {
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('JSON illisible.');
        }
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Objet JSON attendu.');
        }
        if (($data['draft'] ?? false) === true || ($data['prerelease'] ?? false) === true) {
            throw new RuntimeException('Release provisoire ou préversion refusée.');
        }

        $tag = $data['tag_name'] ?? null;
        if (!is_string($tag) || preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $tag) !== 1) {
            throw new RuntimeException('Tag de release invalide.');
        }
        $version = self::normalizeVersion($tag);
        if ($version === null) {
            throw new RuntimeException('Version de release invalide.');
        }

        $repository = $this->config->updates()['repository'];
        $htmlUrl = $data['html_url'] ?? null;
        if (!is_string($htmlUrl) || !str_starts_with($htmlUrl, 'https://github.com/')) {
            $htmlUrl = $this->htmlUrl($repository, $tag);
        }
        $published = $data['published_at'] ?? null;
        $assets = $data['assets'] ?? null;
        if (!is_array($assets) || !array_is_list($assets)) {
            throw new RuntimeException('Liste d’assets invalide.');
        }

        return [
            'version' => $version,
            'tag' => $tag,
            'html_url' => $htmlUrl,
            'published_at' => is_string($published) ? $published : null,
            'source' => 'github-api',
            'asset' => $this->selectAsset($assets, $version),
        ];
    }

    /**
     * @param list<mixed> $assets
     * @return array{name:string, url:string, size:int, sha256:string}
     */
    private function selectAsset(array $assets, string $version): array
    {
        $preferred = 'php-website-manager-' . $version . '.zip';
        $selected = null;
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = $asset['name'] ?? null;
            $url = $asset['browser_download_url'] ?? null;
            if (!is_string($name) || !is_string($url) || !str_starts_with($url, 'https://github.com/')) {
                continue;
            }
            if ($name === $preferred) {
                $selected = $asset;
                break;
            }
            if (str_ends_with($name, '.zip') && $selected === null) {
                $selected = $asset;
            }
        }
        if ($selected === null) {
            throw new RuntimeException('La release ne contient pas d’archive ZIP.');
        }

        $name = (string) $selected['name'];
        $url = (string) $selected['browser_download_url'];
        $size = $selected['size'] ?? 0;
        $digest = $selected['digest'] ?? null;
        $sha = null;
        if (is_string($digest) && str_starts_with($digest, 'sha256:')) {
            $candidate = substr($digest, 7);
            if (preg_match('/\A[a-f0-9]{64}\z/i', $candidate) === 1) {
                $sha = strtolower($candidate);
            }
        }
        if ($sha === null) {
            $sha = $this->fetchShaAsset($url . '.sha256');
        }

        return [
            'name' => $name,
            'url' => $url,
            'size' => is_int($size) && $size >= 0 ? $size : 0,
            'sha256' => $sha,
        ];
    }

    /** @return Release */
    private function deterministicRelease(string $version, string $tag, string $repository): array
    {
        $ownerRepo = $this->ownerRepo($repository);
        $name = 'php-website-manager-' . $version . '.zip';
        $url = 'https://github.com/' . $ownerRepo . '/releases/download/'
            . rawurlencode($tag) . '/' . rawurlencode($name);

        return [
            'version' => $version,
            'tag' => $tag,
            'html_url' => $this->htmlUrl($repository, $tag),
            'published_at' => null,
            'source' => 'asset',
            'asset' => [
                'name' => $name,
                'url' => $url,
                'size' => 0,
                'sha256' => $this->fetchShaAsset($url . '.sha256'),
            ],
        ];
    }

    private function fetchShaAsset(string $url): string
    {
        $response = $this->fetch($url, ['Accept: application/octet-stream']);
        if ($response['status'] !== 200) {
            throw new RuntimeException(
                'Impossible de récupérer le SHA-256 de la release (HTTP ' . $response['status'] . ').',
            );
        }
        if (preg_match('/\b([a-f0-9]{64})\b/i', $response['body'], $matches) !== 1) {
            throw new RuntimeException('Le fichier .sha256 de la release est invalide.');
        }

        return strtolower($matches[1]);
    }

    /**
     * @param Release $release
     */
    private function cacheRelease(string $cachePath, string $repository, array $release, int $now): void
    {
        $cache = $this->readCache($cachePath, $repository);
        if ($cache === null) {
            $cache = [
                'repository' => $repository,
                'current' => Version::CURRENT,
                'checked_at' => $now,
                'latest' => [
                    'version' => $release['version'],
                    'tag' => $release['tag'],
                    'source' => $release['source'],
                ],
                'release' => null,
                'release_checked_at' => null,
                'error' => null,
            ];
        }
        if (version_compare($release['version'], $cache['latest']['version'], '>')) {
            $cache['latest'] = [
                'version' => $release['version'],
                'tag' => $release['tag'],
                'source' => $release['source'],
            ];
        }
        $cache['release'] = $release;
        $cache['release_checked_at'] = $now;
        $this->writeCache($cachePath, $cache);
    }

    /**
     * @param Cache $cache
     * @return array<string, mixed>
     */
    private function statusFromCache(array $cache, bool $stale): array
    {
        $repository = $this->config->updates()['repository'];
        $latest = $cache['latest']['version'];
        $tag = $cache['latest']['tag'];
        $release = $cache['release'] !== null && $cache['release']['version'] === $latest
            ? $cache['release']
            : null;

        return [
            'current' => Version::CURRENT,
            'latest' => $latest,
            'tag' => $tag,
            'available' => version_compare($latest, Version::CURRENT, '>'),
            'html_url' => $release['html_url'] ?? $this->htmlUrl($repository, $tag),
            'published_at' => $release['published_at'] ?? null,
            'checked_at' => gmdate('c', $cache['checked_at']),
            'repository' => $this->repositoryLabel($repository),
            'repository_url' => $repository,
            'source' => $cache['latest']['source'],
            'sha256' => $release['asset']['sha256'] ?? null,
            'asset_name' => $release['asset']['name'] ?? null,
            'asset_size' => $release['asset']['size'] ?? null,
            'stale' => $stale,
            'error' => $cache['error'],
        ];
    }

    /** @return array<string, mixed> */
    private function emptyStatus(string $error): array
    {
        $repository = $this->config->updates()['repository'];

        return [
            'current' => Version::CURRENT,
            'latest' => null,
            'tag' => null,
            'available' => false,
            'html_url' => null,
            'published_at' => null,
            'checked_at' => gmdate('c'),
            'repository' => $this->repositoryLabel($repository),
            'repository_url' => $repository,
            'source' => null,
            'sha256' => null,
            'asset_name' => null,
            'asset_size' => null,
            'stale' => false,
            'error' => $error,
        ];
    }

    /** @return Cache|null */
    private function readCache(string $path, string $repository): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        try {
            $data = JsonFile::read($path, 1048576);
        } catch (RuntimeException) {
            return null;
        }
        if (($data['repository'] ?? null) !== $repository
            || ($data['current'] ?? null) !== Version::CURRENT) {
            return null;
        }

        $checkedAt = $data['checked_at'] ?? null;
        $latest = $data['latest'] ?? null;
        if (!is_int($checkedAt) || !is_array($latest)) {
            return null;
        }
        $latestVersion = $latest['version'] ?? null;
        $latestTag = $latest['tag'] ?? null;
        $latestSource = $latest['source'] ?? null;
        if (!is_string($latestVersion) || !is_string($latestTag) || !is_string($latestSource)) {
            return null;
        }

        $release = $data['release'] ?? null;
        if ($release !== null && !$this->isRelease($release)) {
            return null;
        }
        $releaseCheckedAt = $data['release_checked_at'] ?? null;
        if ($releaseCheckedAt !== null && !is_int($releaseCheckedAt)) {
            return null;
        }
        $error = $data['error'] ?? null;

        return [
            'repository' => $repository,
            'current' => Version::CURRENT,
            'checked_at' => $checkedAt,
            'latest' => [
                'version' => $latestVersion,
                'tag' => $latestTag,
                'source' => $latestSource,
            ],
            'release' => $release,
            'release_checked_at' => $releaseCheckedAt,
            'error' => is_string($error) ? $error : null,
        ];
    }

    private function isRelease(mixed $release): bool
    {
        if (!is_array($release) || array_is_list($release)) {
            return false;
        }
        foreach (['version', 'tag', 'html_url', 'source'] as $key) {
            if (!is_string($release[$key] ?? null)) {
                return false;
            }
        }
        $asset = $release['asset'] ?? null;
        if (!is_array($asset) || array_is_list($asset)) {
            return false;
        }
        foreach (['name', 'url', 'sha256'] as $key) {
            if (!is_string($asset[$key] ?? null)) {
                return false;
            }
        }

        return is_int($asset['size'] ?? null)
            && self::normalizeVersion($release['version']) === $release['version'];
    }

    /**
     * @param Cache $cache
     */
    private function writeCache(string $path, array $cache): void
    {
        try {
            JsonFile::write($path, $cache, 0600);
        } catch (RuntimeException $error) {
            $this->logger->warning('Impossible d’écrire le cache du contrôle de mise à jour.', [
                'error' => $error->getMessage(),
            ]);
        }
    }

    /**
     * @param list<string> $headers
     * @return array{status:int, body:string, headers:array<string,string>, error:string}
     */
    private function fetch(string $url, array $headers): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url, $headers);
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'Extension cURL indisponible.'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'headers' => [], 'error' => 'Initialisation cURL impossible.'];
        }

        $responseHeaders = [];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'php-website-manager/' . Version::CURRENT,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $trimmed = trim($line);
                if ($trimmed !== '' && str_contains($trimmed, ':')) {
                    [$name, $value] = explode(':', $trimmed, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }
                return $length;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS_STR') && defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $options[CURLOPT_PROTOCOLS_STR] = 'https';
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        unset($ch);

        if (!is_string($body)) {
            return [
                'status' => 0,
                'body' => '',
                'headers' => $responseHeaders,
                'error' => $error !== '' ? $error : 'Requête HTTPS échouée.',
            ];
        }
        if (strlen($body) > 2 * 1024 * 1024) {
            return [
                'status' => 0,
                'body' => '',
                'headers' => $responseHeaders,
                'error' => 'Réponse trop volumineuse.',
            ];
        }

        return ['status' => $status, 'body' => $body, 'headers' => $responseHeaders, 'error' => $error];
    }

    /** @param array{status:int, body:string, headers:array<string,string>, error:string} $response */
    private function errorMessage(array $response, string $what): string
    {
        if ($response['status'] === 0) {
            return $what . ' est injoignable'
                . ($response['error'] !== '' ? ' (' . $response['error'] . ')' : '') . '.';
        }
        if ($response['status'] === 403 || $response['status'] === 429) {
            $reset = $response['headers']['x-ratelimit-reset'] ?? null;
            if ($reset !== null && ctype_digit($reset)) {
                return 'Quota GitHub atteint ; réessayez après ' . gmdate('H:i', (int) $reset) . ' UTC.';
            }
            return 'Quota GitHub atteint ou accès refusé.';
        }
        if ($response['status'] === 404) {
            return $what . ' est introuvable (HTTP 404). Vérifiez updates.repository.';
        }

        $detail = '';
        $body = trim($response['body']);
        if ($body !== '') {
            try {
                $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
                if (is_array($data) && is_string($data['message'] ?? null)) {
                    $detail = ' ' . mb_substr($data['message'], 0, 200);
                }
            } catch (JsonException) {
                // Le corps n'est pas du JSON : le code HTTP suffit.
            }
        }

        return $what . ' a répondu HTTP ' . $response['status'] . '.' . $detail;
    }

    private function versionUrl(string $repository): string
    {
        return 'https://raw.githubusercontent.com/' . $this->ownerRepo($repository) . '/HEAD/version.json';
    }

    private function apiUrl(string $repository): string
    {
        return 'https://api.github.com/repos/' . $this->ownerRepo($repository) . '/releases/latest';
    }

    private function ownerRepo(string $repository): string
    {
        $path = parse_url($repository, PHP_URL_PATH);
        if (!is_string($path)) {
            throw new RuntimeException('Dépôt GitHub invalide.');
        }
        $segments = array_values(array_filter(
            explode('/', $path),
            static fn (string $segment): bool => $segment !== '',
        ));
        if (count($segments) !== 2) {
            throw new RuntimeException('Dépôt GitHub invalide.');
        }

        return $segments[0] . '/' . $segments[1];
    }

    private function repositoryLabel(string $repository): string
    {
        return 'github.com/' . $this->ownerRepo($repository);
    }

    private function htmlUrl(string $repository, string $tag): string
    {
        return 'https://github.com/' . $this->ownerRepo($repository) . '/releases/tag/'
            . rawurlencode($tag);
    }

    private function cachePath(): string
    {
        return $this->config->dataDir() . '/cache/update-check.json';
    }
}
