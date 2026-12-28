<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Config\ConfigurationException;
use WebsiteManager\Tests\Support\TempDir;

final class ConfigurationTest extends TestCase
{
    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    /** @param array<string, mixed> $overrides */
    private function values(array $overrides = []): array
    {
        $root = $this->temp->path();
        $values = [
            'schema' => 1,
            'app' => [
                'name' => 'Test Manager',
                'url' => 'https://manager.example.fr',
                'base_path' => '/manager/',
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
            ],
            'mail' => [
                'transport' => 'mail',
                'smtp' => [],
                'from' => ['address' => 'no-reply@example.fr', 'name' => 'Test Manager'],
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

    public function testBasePathAndUrls(): void
    {
        $config = Configuration::fromArray($this->values(), $this->temp->path());

        self::assertSame('/manager', $config->basePath());
        self::assertSame('/manager/', $config->routerBase());
        self::assertSame('https://manager.example.fr/manager', $config->publicBaseUrl());
        self::assertSame('https://manager.example.fr/manager/api.php', $config->url('api.php'));
        self::assertSame('https://manager.example.fr/manager/favicon-32.png', $config->publicFile('favicon-32.png'));
    }

    public function testRootBasePath(): void
    {
        $values = $this->values();
        $values['app']['base_path'] = '';
        $config = Configuration::fromArray($values, $this->temp->path());

        self::assertSame('', $config->basePath());
        self::assertSame('/', $config->routerBase());
        self::assertSame('https://manager.example.fr/api.php', $config->url('api.php'));
    }

    public function testBasePathMustStartWithSlash(): void
    {
        $values = $this->values();
        $values['app']['base_path'] = 'manager';
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testUrlMustNotContainPath(): void
    {
        $values = $this->values();
        $values['app']['url'] = 'https://manager.example.fr/manager';
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testProductionRequiresHttps(): void
    {
        $values = $this->values();
        $values['app']['url'] = 'http://manager.example.fr';
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testPlaceholderAppKeyIsRejected(): void
    {
        $values = $this->values();
        $values['security']['app_key'] = 'remplacer-par-une-cle-aleatoire-de-64-caracteres';
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testUsersFileMustNotBePublic(): void
    {
        $values = $this->values();
        $values['security']['users_file'] = $this->temp->path('/public/users.json');
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testUnknownKeyIsRejected(): void
    {
        $values = $this->values();
        $values['app']['unknown'] = true;
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testUpdatesDefaults(): void
    {
        $config = Configuration::fromArray($this->values(), $this->temp->path());

        self::assertSame([
            'enabled' => true,
            'repository' => 'https://github.com/ytassy/php-website-manager',
            'check_ttl_minutes' => 360,
        ], $config->updates());
    }

    public function testUpdatesRepositoryIsNormalized(): void
    {
        $values = $this->values([
            'updates' => [
                'enabled' => false,
                'repository' => 'https://github.com/example/fork.git/',
                'check_ttl_minutes' => 60,
            ],
        ]);
        $config = Configuration::fromArray($values, $this->temp->path());

        self::assertSame('https://github.com/example/fork', $config->updates()['repository']);
        self::assertFalse($config->updates()['enabled']);
        self::assertSame(60, $config->updates()['check_ttl_minutes']);
    }

    public function testUpdatesRepositoryMustBeGitHub(): void
    {
        $values = $this->values([
            'updates' => ['repository' => 'https://gitlab.com/example/fork'],
        ]);
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testUpdatesTtlMustBeInRange(): void
    {
        $values = $this->values([
            'updates' => ['check_ttl_minutes' => 1],
        ]);
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testBackupDownloadTokensDefaultToEmpty(): void
    {
        $config = Configuration::fromArray($this->values(), $this->temp->path());

        self::assertSame([], $config->backupDownloadTokens());
    }

    public function testBackupDownloadTokensAreNormalized(): void
    {
        $values = $this->values();
        $values['security']['backup_download_tokens'] = [
            ['id' => 'nas', 'hash' => strtoupper(str_repeat('a', 64))],
            ['id' => 'site-a', 'hash' => str_repeat('b', 64), 'groups' => ['site-a'], 'enabled' => false],
        ];
        $config = Configuration::fromArray($values, $this->temp->path());

        self::assertSame([
            ['id' => 'nas', 'hash' => str_repeat('a', 64), 'groups' => ['*'], 'enabled' => true],
            ['id' => 'site-a', 'hash' => str_repeat('b', 64), 'groups' => ['site-a'], 'enabled' => false],
        ], $config->backupDownloadTokens());
    }

    public function testBackupDownloadTokenHashMustBeSha256(): void
    {
        $values = $this->values();
        $values['security']['backup_download_tokens'] = [
            ['id' => 'nas', 'hash' => 'pas-un-hash'],
        ];
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }

    public function testBackupDownloadTokenStarMustBeAlone(): void
    {
        $values = $this->values();
        $values['security']['backup_download_tokens'] = [
            ['id' => 'nas', 'hash' => str_repeat('a', 64), 'groups' => ['*', 'site-a']],
        ];
        $this->expectException(ConfigurationException::class);
        Configuration::fromArray($values, $this->temp->path());
    }
}
