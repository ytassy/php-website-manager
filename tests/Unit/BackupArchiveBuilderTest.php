<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupArchiveBuilder;
use WebsiteManager\Backup\BackupConfiguration;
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

    /** @return array<string, mixed> */
    private function values(string $site, bool $encrypted = false): array
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['app']['data_dir'] = $this->temp->path('var');
        $values['app']['archive_dir'] = $this->temp->path('archives');
        $values['security']['users_file'] = $this->temp->path('users.json');
        $values['backups']['encryption']['enabled'] = $encrypted;
        $values['backups']['files_per_step'] = 2;
        $values['backups']['bytes_per_step'] = 1048576;
        $values['backups']['groups'] = [
            'site-test' => [
                'label' => 'Site test',
                'enabled' => true,
                'encryption_key' => 'site-principal-2026',
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => $site,
                    'archive_path' => 'files/site',
                ]],
            ],
        ];

        return $values;
    }

    private function makeSite(int $files): string
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        self::assertTrue(mkdir($site . '/sub', 0700, true));
        for ($index = 0; $index < $files; ++$index) {
            $path = $index % 2 === 0 ? $site . '/f' . $index . '.txt' : $site . '/sub/f' . $index . '.txt';
            file_put_contents($path, str_repeat('x', 50 + $index));
        }
        return $site;
    }

    public function testChunkedBuildResumesAndDoesNotDuplicateEntries(): void
    {
        $site = $this->makeSite(9);
        $config = Configuration::fromArray($this->values($site), $this->temp->path());
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'site-test', $backups->group('site-test'), str_repeat('a', 36));

        $state = null;
        $steps = 0;
        $heartbeats = 0;
        do {
            $step = $builder->step(
                $state,
                microtime(true) + 0.001,
                null,
                static function () use (&$heartbeats): void { ++$heartbeats; },
            );
            $state = $step['state'];
            ++$steps;
        } while (!$step['done'] && $steps < 100);

        self::assertTrue($step['done']);
        self::assertGreaterThan(1, $steps);
        self::assertGreaterThan(0, $heartbeats);
        self::assertIsArray($step['result']);

        $archive = (string) $step['result']['archive'];
        $path = $config->archiveDir() . DIRECTORY_SEPARATOR . $archive;
        self::assertFileExists($path);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertNotFalse($zip->locateName('files/site/f0.txt'));
        self::assertNotFalse($zip->locateName('files/site/sub/f1.txt'));
        $manifest = $zip->getFromName('manifest.json');
        self::assertIsString($manifest);
        $data = json_decode($manifest, true);
        self::assertIsArray($data);
        self::assertSame(9, $data['totals']['files']);
        self::assertSame(9, $data['sources'][0]['file_count']);
        $zip->close();
    }

    public function testChunkedEncryptedBuildCanBeReadBack(): void
    {
        if (!defined('ZipArchive::EM_AES_256')) self::markTestSkipped('ZIP AES-256 indisponible.');
        $site = $this->makeSite(6);
        $config = Configuration::fromArray($this->values($site, true), $this->temp->path());
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'site-test', $backups->group('site-test'), str_repeat('c', 36));

        $state = null;
        $steps = 0;
        do {
            $step = $builder->step($state, microtime(true) + 0.001);
            $state = $step['state'];
            ++$steps;
        } while (!$step['done'] && $steps < 100);

        self::assertTrue($step['done']);
        $path = $config->archiveDir() . DIRECTORY_SEPARATOR . (string) $step['result']['archive'];
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertTrue($zip->setPassword('remplacer-par-un-mot-de-passe-de-32-caracteres-minimum'));
        $manifest = $zip->getFromName('manifest.json');
        self::assertIsString($manifest);
        $data = json_decode($manifest, true);
        self::assertIsArray($data);
        self::assertSame(6, $data['totals']['files']);
        $zip->close();
    }

    public function testFullBuildKeepsTheSameResult(): void
    {
        $site = $this->makeSite(5);
        $config = Configuration::fromArray($this->values($site), $this->temp->path());
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'site-test', $backups->group('site-test'), str_repeat('b', 36));

        $result = $builder->build();
        self::assertSame(5, $result['files']);
        self::assertFileExists((string) $result['path']);
    }
}
