<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupArchiveBuilder;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\DirectoryModes;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupArchiveBuilderTest extends TestCase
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

    public function testManifestPathsAndDirectoryModesAreStored(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        mkdir($source . DIRECTORY_SEPARATOR . 'b', 0755, true);
        chmod($source . DIRECTORY_SEPARATOR . 'a', 0750);
        chmod($source . DIRECTORY_SEPARATOR . 'b', 0700);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');

        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('data');
        $values['app']['archive_dir'] = $this->temp->path('data/backups');
        $values['backups']['encryption'] = ['enabled' => false, 'keys' => []];
        $values['backups']['integrity_key'] = str_repeat('b', 64);
        $values['backups']['groups'] = ['demo' => [
            'label' => 'Démo',
            'enabled' => true,
            'sources' => [[
                'type' => 'dir',
                'id' => 'fichiers',
                'label' => 'Fichiers',
                'path' => $source,
                'archive_path' => 'files/src',
                'exclude' => [],
                'include' => [],
                'max_file_bytes' => null,
            ]],
            's3' => ['enabled' => false],
            'notifications' => ['telegram' => false, 'discord' => false, 'slack' => false],
        ]];

        $config = Configuration::fromArray($values, dirname(__DIR__, 2));
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job');
        $result = $builder->build();

        self::assertSame(1, $result['files']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($config->archiveDir() . DIRECTORY_SEPARATOR . $result['archive']));
        try {
            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
            self::assertIsArray($manifest);
            self::assertTrue($manifest['directory_modes'] ?? false);
            self::assertSame('files/src', $manifest['sources'][0]['archive_path'] ?? null);
            self::assertSame(0, $manifest['sources'][0]['skipped_symlinks'] ?? null);
            self::assertSame(0, $manifest['sources'][0]['skipped_unreadable'] ?? null);
            self::assertSame(
                ['a' => 0750, 'b' => 0700],
                DirectoryModes::collect($zip, 'files/src/'),
            );
        } finally {
            $zip->close();
        }
    }
}
