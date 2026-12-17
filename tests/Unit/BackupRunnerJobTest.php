<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\BackupRunner;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupRunnerJobTest extends TestCase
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

    private function runner(string $site): BackupRunner
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('var');
        $values['app']['archive_dir'] = $this->temp->path('archives');
        $values['security']['users_file'] = $this->temp->path('users.json');
        $values['backups']['encryption']['enabled'] = false;
        $values['backups']['tmp_min_free_bytes'] = 0;
        $values['backups']['files_per_step'] = 3;
        $values['backups']['groups'] = [
            'site-test' => [
                'label' => 'Site test',
                'enabled' => true,
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => $site,
                    'archive_path' => 'files/site',
                ]],
            ],
        ];
        $config = Configuration::fromArray($values, $this->temp->path());

        return new BackupRunner($config, new BackupConfiguration($config));
    }

    public function testCliRunBuildsAndPublishesTheArchive(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        for ($index = 0; $index < 7; ++$index) {
            file_put_contents($site . '/f' . $index . '.txt', 'contenu ' . $index);
        }

        $job = $this->runner($site)->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $job['status']);
        self::assertIsArray($job['archive']);
        self::assertFileExists($this->temp->path('archives/' . (string) $job['archive']['archive']));
        self::assertSame(7, $job['archive']['files']);
        self::assertNull($job['build'] ?? null);
    }

    public function testCompletedJobStillRequiresAuthorization(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        file_put_contents($site . '/f.txt', 'contenu');
        $runner = $this->runner($site);
        $job = $runner->runGroup('site-test', 'cli');
        self::assertSame('succeeded', $job['status']);

        $this->expectException(BackupException::class);
        $runner->runJob((string) $job['id']);
    }
}
