<?php

declare(strict_types=1);

namespace WebsiteManager\Config;

use WebsiteManager\Support\Version;

/**
 * Configuration applicative validée.
 *
 * Le fichier config/Configuration.php retourne un tableau. Cette classe le
 * valide une fois et expose des accesseurs typés. Les sections file_manager,
 * backups, s3, notifications et restore sont conservées telles quelles :
 * chaque service concerné les valide à l'usage.
 */
final class Configuration
{
    private const TOP_LEVEL_KEYS = [
        'schema', 'app', 'security', 'mail', 'file_manager', 'backups', 's3', 'notifications', 'restore', 'updates',
    ];

    private const APP_KEYS = [
        'name', 'url', 'base_path', 'timezone', 'dev', 'data_dir', 'archive_dir',
        'log_level', 'dev_vite_origin',
    ];

    private const SECURITY_KEYS = [
        'app_key', 'https', 'trusted_hosts', 'session', 'login', 'two_factor',
        'users_file', 'max_users', 'worker_tokens',
    ];

    private const MAIL_KEYS = ['transport', 'smtp', 'from'];

    private const UPDATES_KEYS = ['enabled', 'repository', 'check_ttl_minutes'];

    private const LOG_LEVELS = ['debug', 'info', 'warning', 'error'];

    /** @var array<string, mixed> */
    private array $values;

    private string $root;
    private string $basePath;

    /** @param array<string, mixed> $values */
    private function __construct(array $values, string $root, string $basePath)
    {
        $this->values = $values;
        $this->root = $root;
        $this->basePath = $basePath;
    }

    public static function fromFile(string $path): self
    {
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            throw new ConfigurationException('Le fichier de configuration est introuvable ou illisible.');
        }

        /** @var mixed $values */
        $values = require $path;
        if (!is_array($values) || array_is_list($values)) {
            throw new ConfigurationException('Configuration.php doit retourner un tableau associatif.');
        }

        return self::fromArray($values, dirname($path, 2));
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values, string $root): self
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR);
        if ($root === '' || !is_dir($root)) {
            throw new ConfigurationException('La racine du projet est invalide.');
        }

        self::assertKnownKeys($values, self::TOP_LEVEL_KEYS, 'racine');
        if (($values['schema'] ?? null) !== 1) {
            throw new ConfigurationException('schema doit valoir 1.');
        }

        $app = self::section($values, 'app', self::APP_KEYS);
        $security = self::section($values, 'security', self::SECURITY_KEYS);
        $mail = self::section($values, 'mail', self::MAIL_KEYS);

        $updates = self::map($values, 'updates');
        self::assertKnownKeys($updates, self::UPDATES_KEYS, 'updates');
        $updatesEnabled = self::bool($updates, 'enabled', true);
        $updatesRepository = self::githubRepository(
            $updates['repository'] ?? 'https://github.com/ytassy/php-website-manager',
        );
        $updatesTtl = self::int($updates, 'check_ttl_minutes', 360, 5, 10080);

        $name = self::string($app, 'name', 'PHP Website Manager', 1, 120);
        $url = self::urlValue($app, 'url');
        $basePath = self::normalizeBasePath($app['base_path'] ?? '');
        $timezone = self::string($app, 'timezone', 'Europe/Paris', 1, 64);
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            throw new ConfigurationException('app.timezone est invalide.');
        }

        $dev = self::bool($app, 'dev', false);
        $dataDir = self::absolutePath($app['data_dir'] ?? $root . '/var', 'app.data_dir');
        $archiveDir = self::absolutePath($app['archive_dir'] ?? $dataDir . '/backups', 'app.archive_dir');
        $publicDir = $root . '/public';
        if (str_starts_with($dataDir, $publicDir . DIRECTORY_SEPARATOR)
            || str_starts_with($archiveDir, $publicDir . DIRECTORY_SEPARATOR)) {
            throw new ConfigurationException('Les données et les archives ne doivent pas être dans public/.');
        }
        $logLevel = self::string($app, 'log_level', 'error', 1, 16);
        if (!in_array($logLevel, self::LOG_LEVELS, true)) {
            throw new ConfigurationException('app.log_level est invalide.');
        }
        $viteOrigin = self::urlValue(['dev_vite_origin' => $app['dev_vite_origin'] ?? 'http://localhost:3000'], 'dev_vite_origin');

        $https = self::bool($security, 'https', true);
        if ($https && str_starts_with($url, 'http://') && !$dev) {
            throw new ConfigurationException('Une URL HTTPS est requise en production.');
        }

        $appKey = self::string($security, 'app_key', '', 32, 512);
        if (preg_match('/\A[0-9a-f]{64}\z/i', $appKey) !== 1 && strlen($appKey) < 32) {
            throw new ConfigurationException('security.app_key doit contenir au moins 32 caractères.');
        }

        $trustedHosts = $security['trusted_hosts'] ?? [];
        if (!is_array($trustedHosts) || !array_is_list($trustedHosts)) {
            throw new ConfigurationException('security.trusted_hosts doit être une liste.');
        }
        foreach ($trustedHosts as $host) {
            if (!is_string($host) || $host === '' || strlen($host) > 253) {
                throw new ConfigurationException('security.trusted_hosts contient un hôte invalide.');
            }
        }

        $session = self::map($security, 'session');
        self::assertKnownKeys($session, ['name', 'idle_minutes', 'absolute_hours'], 'security.session');
        $sessionName = self::string($session, 'name', 'wm_session', 1, 64);
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $sessionName) !== 1) {
            throw new ConfigurationException('security.session.name est invalide.');
        }
        $idleMinutes = self::int($session, 'idle_minutes', 120, 1, 10080);
        $absoluteHours = self::int($session, 'absolute_hours', 12, 1, 168);

        $login = self::map($security, 'login');
        self::assertKnownKeys($login, ['max_attempts', 'window_minutes'], 'security.login');
        $loginAttempts = self::int($login, 'max_attempts', 5, 1, 100);
        $loginWindow = self::int($login, 'window_minutes', 15, 1, 1440);

        $twoFactor = self::map($security, 'two_factor');
        self::assertKnownKeys($twoFactor, ['code_ttl_minutes', 'max_attempts', 'resend_seconds'], 'security.two_factor');
        $codeTtl = self::int($twoFactor, 'code_ttl_minutes', 10, 1, 60);
        $codeAttempts = self::int($twoFactor, 'max_attempts', 5, 1, 20);
        $resendSeconds = self::int($twoFactor, 'resend_seconds', 60, 10, 300);

        $usersFile = self::absolutePath($security['users_file'] ?? $root . '/config/users.json', 'security.users_file');
        if (str_starts_with($usersFile, $publicDir . DIRECTORY_SEPARATOR)) {
            throw new ConfigurationException('security.users_file ne doit pas être dans public/.');
        }
        $maxUsers = self::int($security, 'max_users', 20, 1, 1000);

        $transport = self::string($mail, 'transport', 'mail', 1, 16);
        if (!in_array($transport, ['smtp', 'mail'], true)) {
            throw new ConfigurationException('mail.transport doit valoir smtp ou mail.');
        }
        $from = self::map($mail, 'from');
        self::assertKnownKeys($from, ['address', 'name'], 'mail.from');
        $fromAddress = self::string($from, 'address', '', 3, 254);
        if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            throw new ConfigurationException('mail.from.address est invalide.');
        }
        $fromName = self::string($from, 'name', $name, 1, 120);

        $smtp = self::map($mail, 'smtp');
        self::assertKnownKeys($smtp, ['host', 'port', 'encryption', 'username', 'password', 'timeout'], 'mail.smtp');
        if ($transport === 'smtp') {
            self::string($smtp, 'host', '', 1, 253);
            self::int($smtp, 'port', 587, 1, 65535);
            $encryption = self::string($smtp, 'encryption', 'tls', 1, 8);
            if (!in_array($encryption, ['ssl', 'tls', 'none'], true)) {
                throw new ConfigurationException('mail.smtp.encryption est invalide.');
            }
            self::int($smtp, 'timeout', 10, 1, 120);
        }

        $normalized = $values;
        $normalized['app']['name'] = $name;
        $normalized['app']['url'] = $url;
        $normalized['app']['base_path'] = $basePath;
        $normalized['app']['timezone'] = $timezone;
        $normalized['app']['dev'] = $dev;
        $normalized['app']['data_dir'] = $dataDir;
        $normalized['app']['archive_dir'] = $archiveDir;
        $normalized['app']['log_level'] = $logLevel;
        $normalized['app']['dev_vite_origin'] = $viteOrigin;
        $normalized['security']['https'] = $https;
        $normalized['security']['trusted_hosts'] = $trustedHosts;
        $normalized['security']['app_key'] = $appKey;
        $normalized['security']['session'] = [
            'name' => $sessionName,
            'idle_minutes' => $idleMinutes,
            'absolute_hours' => $absoluteHours,
        ];
        $normalized['security']['login'] = [
            'max_attempts' => $loginAttempts,
            'window_minutes' => $loginWindow,
        ];
        $normalized['security']['two_factor'] = [
            'code_ttl_minutes' => $codeTtl,
            'max_attempts' => $codeAttempts,
            'resend_seconds' => $resendSeconds,
        ];
        $normalized['security']['users_file'] = $usersFile;
        $normalized['security']['max_users'] = $maxUsers;
        $normalized['mail']['transport'] = $transport;
        $normalized['mail']['from'] = ['address' => $fromAddress, 'name' => $fromName];
        $normalized['mail']['smtp'] = $smtp;
        $normalized['updates'] = [
            'enabled' => $updatesEnabled,
            'repository' => $updatesRepository,
            'check_ttl_minutes' => $updatesTtl,
        ];

        return new self($normalized, $root, $basePath);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function appName(): string
    {
        return (string) $this->values['app']['name'];
    }

    public function appUrl(): string
    {
        return (string) $this->values['app']['url'];
    }

    /**
     * Base publique de l'application, sans slash final.
     * Exemple : https://exemple.fr/manager
     */
    public function publicBaseUrl(): string
    {
        return rtrim($this->appUrl(), '/') . $this->basePath;
    }

    public function basePath(): string
    {
        return $this->basePath;
    }

    /** Base pour Vue Router : toujours terminée par un slash. */
    public function routerBase(): string
    {
        return $this->basePath === '' ? '/' : $this->basePath . '/';
    }

    /** URL absolue d'une ressource de l'application. */
    public function url(string $path = ''): string
    {
        $path = ltrim($path, '/');
        return $path === '' ? $this->publicBaseUrl() : $this->publicBaseUrl() . '/' . $path;
    }

    /** URL publique d'un fichier de public/, préfixée par base_path. */
    public function publicFile(string $path): string
    {
        return $this->url(ltrim($path, '/'));
    }

    public function timezone(): string
    {
        return (string) $this->values['app']['timezone'];
    }

    public function isDev(): bool
    {
        return (bool) $this->values['app']['dev'];
    }

    public function dataDir(): string
    {
        return (string) $this->values['app']['data_dir'];
    }

    public function archiveDir(): string
    {
        return (string) $this->values['app']['archive_dir'];
    }

    public function logLevel(): string
    {
        return (string) $this->values['app']['log_level'];
    }

    public function devViteOrigin(): string
    {
        return rtrim((string) $this->values['app']['dev_vite_origin'], '/');
    }

    public function https(): bool
    {
        return (bool) $this->values['security']['https'];
    }

    /** @return list<string> */
    public function trustedHosts(): array
    {
        return $this->values['security']['trusted_hosts'];
    }

    public function appKey(): string
    {
        return (string) $this->values['security']['app_key'];
    }

    public function sessionName(): string
    {
        return (string) $this->values['security']['session']['name'];
    }

    public function sessionIdleMinutes(): int
    {
        return (int) $this->values['security']['session']['idle_minutes'];
    }

    public function sessionAbsoluteHours(): int
    {
        return (int) $this->values['security']['session']['absolute_hours'];
    }

    public function loginMaxAttempts(): int
    {
        return (int) $this->values['security']['login']['max_attempts'];
    }

    public function loginWindowMinutes(): int
    {
        return (int) $this->values['security']['login']['window_minutes'];
    }

    public function twoFactorTtlMinutes(): int
    {
        return (int) $this->values['security']['two_factor']['code_ttl_minutes'];
    }

    public function twoFactorMaxAttempts(): int
    {
        return (int) $this->values['security']['two_factor']['max_attempts'];
    }

    public function twoFactorResendSeconds(): int
    {
        return (int) $this->values['security']['two_factor']['resend_seconds'];
    }

    public function usersFile(): string
    {
        return (string) $this->values['security']['users_file'];
    }

    public function maxUsers(): int
    {
        return (int) $this->values['security']['max_users'];
    }

    /** @return array<string, mixed> */
    public function mail(): array
    {
        return $this->values['mail'];
    }

    /** @return array{enabled:bool, repository:string, check_ttl_minutes:int} */
    public function updates(): array
    {
        return $this->values['updates'];
    }

    public function version(): string
    {
        return Version::CURRENT;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $allowed
     * @return array<string, mixed>
     */
    private static function section(array $values, string $key, array $allowed): array
    {
        if (!isset($values[$key]) || !is_array($values[$key])) {
            throw new ConfigurationException('La section ' . $key . ' est absente ou invalide.');
        }
        self::assertKnownKeys($values[$key], $allowed, $key);
        return $values[$key];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function map(array $values, string $key): array
    {
        $value = $values[$key] ?? [];
        if (!is_array($value) || (array_is_list($value) && $value !== [])) {
            throw new ConfigurationException('La clé ' . $key . ' doit être un tableau associatif.');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $allowed
     */
    private static function assertKnownKeys(array $values, array $allowed, string $section): void
    {
        foreach (array_keys($values) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new ConfigurationException('Clé inconnue dans ' . $section . ' : ' . (string) $key);
            }
        }
    }

    /** @param array<string, mixed> $values */
    private static function string(array $values, string $key, string $default, int $min, int $max): string
    {
        $value = $values[$key] ?? $default;
        if (!is_string($value) || strlen($value) < $min || strlen($value) > $max) {
            throw new ConfigurationException('La valeur ' . $key . ' est invalide.');
        }
        return $value;
    }

    /** @param array<string, mixed> $values */
    private static function bool(array $values, string $key, bool $default): bool
    {
        $value = $values[$key] ?? $default;
        if (!is_bool($value)) {
            throw new ConfigurationException('La valeur ' . $key . ' doit être un booléen.');
        }
        return $value;
    }

    /** @param array<string, mixed> $values */
    private static function int(array $values, string $key, int $default, int $min, int $max): int
    {
        $value = $values[$key] ?? $default;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new ConfigurationException('La valeur ' . $key . ' est invalide.');
        }
        return $value;
    }

    /** @param array<string, mixed> $values */
    private static function urlValue(array $values, string $key): string
    {
        $value = self::string($values, $key, '', 1, 2048);
        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && trim($parts['path'], '/') !== '')) {
            throw new ConfigurationException('L\'URL ' . $key . ' est invalide.');
        }
        return rtrim($value, '/');
    }

    /**
     * URL du dépôt GitHub officiel, normalisée en https://github.com/owner/repo.
     * Seul github.com est accepté : l'API et le fichier version.json sont
     * construits à partir de cette valeur.
     */
    private static function githubRepository(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ConfigurationException('updates.repository doit être une URL GitHub.');
        }
        $value = (string) preg_replace('/\.git$/i', '', rtrim(trim($value), '/'));
        if (preg_match(
            '#\Ahttps://github\.com/([A-Za-z0-9_.-]{1,100})/([A-Za-z0-9_.-]{1,100})\z#i',
            $value,
            $matches,
        ) !== 1) {
            throw new ConfigurationException(
                'updates.repository doit être une URL https://github.com/owner/repo.',
            );
        }

        return 'https://github.com/' . $matches[1] . '/' . $matches[2];
    }

    private static function normalizeBasePath(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }
        if ($value[0] !== '/' || str_contains($value, '\\') || str_contains($value, '..')
            || str_contains($value, '//') || str_contains($value, '?') || str_contains($value, '#') || str_contains($value, "\0")) {
            throw new ConfigurationException('app.base_path doit commencer par / et ne pas contenir de segment interdit.');
        }
        if ($value === '/') {
            return '';
        }
        return rtrim($value, '/');
    }

    private static function absolutePath(mixed $value, string $key): string
    {
        if (!is_string($value) || $value === '' || $value[0] !== DIRECTORY_SEPARATOR || str_contains($value, "\0")) {
            throw new ConfigurationException('Le chemin ' . $key . ' doit être absolu.');
        }
        return rtrim($value, DIRECTORY_SEPARATOR);
    }
}
