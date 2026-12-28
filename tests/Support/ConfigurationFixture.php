<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Support;

use WebsiteManager\Config\Configuration;

/** Configuration minimale valide pour les tests. */
final class ConfigurationFixture
{
    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public static function values(string $root, array $overrides = []): array
    {
        $values = [
            'schema' => 1,
            'app' => [
                'name' => 'Test Manager',
                'url' => 'https://manager.example.fr',
                'base_path' => '',
                'timezone' => 'Europe/Paris',
                'dev' => false,
                'data_dir' => $root . '/var',
                'archive_dir' => $root . '/var/backups',
                'log_level' => 'error',
                'dev_vite_origin' => 'http://localhost:9001',
            ],
            'security' => [
                'app_key' => str_repeat('a', 64),
                'https' => true,
                'trusted_hosts' => ['manager.example.fr'],
                'session' => ['name' => 'wm_session', 'idle_minutes' => 120, 'absolute_hours' => 12],
                'login' => ['max_attempts' => 5, 'window_minutes' => 15],
                'two_factor' => ['code_ttl_minutes' => 10, 'max_attempts' => 5, 'resend_seconds' => 60],
                'users_file' => $root . '/config/users.json',
                'max_users' => 20,
                'worker_tokens' => [],
                'backup_download_tokens' => [],
            ],
            'mail' => [
                'transport' => 'mail',
                'smtp' => [],
                'from' => ['address' => 'no-reply@example.fr', 'name' => 'Test Manager'],
            ],
            'updates' => [
                'enabled' => true,
                'repository' => 'https://github.com/ytassy/php-website-manager',
                'check_ttl_minutes' => 360,
            ],
        ];
        foreach ($overrides as $key => $value) {
            if (is_array($value) && isset($values[$key]) && is_array($values[$key])) {
                $values[$key] = array_replace_recursive($values[$key], $value);
            } else {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /** @param array<string, mixed> $overrides */
    public static function make(string $root, array $overrides = []): Configuration
    {
        return Configuration::fromArray(self::values($root, $overrides), $root);
    }
}
