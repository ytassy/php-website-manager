<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\ArchivePackage;
use WebsiteManager\Backup\BackupArchiveBuilder;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class BackupArchiveProgressTest extends TestCase
{
    private const PASSWORD = 'mot-de-passe-de-test-123456';

    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    /** @param list<string> $exclude */
    private function builder(string $site, array $exclude = []): BackupArchiveBuilder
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
        $values['backups']['single_step'] = false;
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
                    'exclude' => $exclude,
                ]],
            ],
        ];
        $config = Configuration::fromArray($values, $this->temp->path());
        $backups = new BackupConfiguration($config);

        return new BackupArchiveBuilder($config, $backups, 'site-test', $backups->group('site-test'), 'job-progress');
    }

    private function encryptedBuilder(string $site): BackupArchiveBuilder
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('var-enc');
        $values['app']['archive_dir'] = $this->temp->path('archives-enc');
        $values['security']['users_file'] = $this->temp->path('users-enc.json');
        $values['backups']['tmp_min_free_bytes'] = 0;
        $values['backups']['files_per_step'] = 10;
        $values['backups']['bytes_per_step'] = 1024 * 1024;
        $values['backups']['single_step'] = false;
        $values['backups']['encryption'] = [
            'enabled' => true,
            'keys' => ['test-key' => ['password' => self::PASSWORD, 'created_at' => '2026-12-29']],
        ];
        $values['backups']['groups'] = [
            'site-test' => [
                'label' => 'Site test',
                'enabled' => true,
                'encryption_key' => 'test-key',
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
        $backups = new BackupConfiguration($config);

        return new BackupArchiveBuilder($config, $backups, 'site-test', $backups->group('site-test'), 'job-progress-enc');
    }

    public function testEncryptedFinalizationPhasesAreChunkedAndProgressMonotone(): void
    {
        $site = $this->temp->path('site-encrypted');
        self::assertTrue(mkdir($site, 0700, true));
        $content = random_bytes(2 * 1024 * 1024 + 123);
        file_put_contents($site . '/big.bin', $content);

        $builder = $this->encryptedBuilder($site);
        $state = null;
        $steps = [];
        $guard = 0;
        do {
            $step = $builder->step($state, microtime(true) + 30);
            $state = $step['state'];
            $steps[] = ['phase' => $step['phase'], 'percent' => $step['progress']['percent'], 'done' => $step['done']];
            ++$guard;
        } while (!$step['done'] && $guard < 200);

        self::assertTrue($step['done']);
        self::assertLessThan(200, $guard);
        $phases = array_column($steps, 'phase');
        foreach (['verify', 'seal', 'encrypt', 'hash', 'publish', 'done'] as $phase) {
            self::assertContains($phase, $phases, 'Phase manquante : ' . $phase);
        }
        $percents = array_column($steps, 'percent');
        for ($index = 1; $index < count($percents); ++$index) {
            self::assertGreaterThanOrEqual($percents[$index - 1], $percents[$index], 'La progression doit rester croissante.');
        }
        $encryptPercents = [];
        foreach ($steps as $item) {
            if ($item['phase'] === 'encrypt') {
                $encryptPercents[] = $item['percent'];
            }
        }
        self::assertGreaterThanOrEqual(2, count(array_unique($encryptPercents)), 'Le chiffrement doit progresser sur plusieurs étapes.');
        self::assertTrue($step['result']['encrypted']);

        $extracted = $this->temp->path('decrypted-inner.zip');
        ArchivePackage::extractPayload((string) $step['result']['path'], $extracted, self::PASSWORD);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($extracted));
        try {
            self::assertSame($content, $zip->getFromName('files/site/big.bin'));
        } finally {
            $zip->close();
        }
    }

    public function testPlanThenCollectProgressAndResume(): void
    {
        $site = $this->temp->path('site');
        self::assertTrue(mkdir($site, 0700, true));
        for ($index = 0; $index < 15; ++$index) {
            file_put_contents($site . '/f' . $index . '.txt', 'contenu ' . $index);
        }
        file_put_contents($site . '/ignoré.log', 'exclu');

        $builder = $this->builder($site, ['*.log']);

        // Échéance déjà dépassée : l'analyse s'arrête immédiatement, sans
        // consommer d'entrée, et le curseur est conservé.
        $step = $builder->step(null, microtime(true) - 1);
        self::assertFalse($step['done']);
        self::assertSame('plan', $step['phase']);
        self::assertSame(0, $step['progress']['percent']);
        self::assertIsArray($step['state']['plan_cursor'] ?? null);

        // Échéance large : l'analyse se termine et la collecte démarre dans
        // la même étape, bornée par files_per_step (minimum 10).
        $step = $builder->step($step['state'], microtime(true) + 30);
        self::assertFalse($step['done']);
        self::assertSame('collect', $step['phase']);
        self::assertSame(15, $step['progress']['items_total'], 'Le fichier exclu ne doit pas être compté.');
        self::assertSame(10, $step['progress']['items_done']);
        self::assertGreaterThan(0, $step['progress']['bytes_total']);
        self::assertGreaterThan(10, $step['progress']['percent']);
        self::assertLessThan(90, $step['progress']['percent']);

        $walk = $step['state']['current']['walk'] ?? null;
        self::assertIsArray($walk);
        self::assertArrayNotHasKey('names', $walk['stack'][0] ?? [], 'Le curseur ne persiste pas les noms de fichiers.');

        $percents = [$step['progress']['percent']];
        $state = $step['state'];
        $guard = 0;
        while (!$step['done'] && ++$guard < 10) {
            $step = $builder->step($state, microtime(true) + 30);
            $state = $step['state'];
            $percents[] = $step['progress']['percent'];
        }

        self::assertTrue($step['done']);
        self::assertSame(15, $step['result']['files']);
        self::assertSame(15, $step['progress']['items_done']);
        for ($position = 1; $position < count($percents); ++$position) {
            self::assertGreaterThanOrEqual($percents[$position - 1], $percents[$position], 'La progression doit rester croissante.');
        }
    }

    public function testSingleCallBuildCompletes(): void
    {
        $site = $this->temp->path('site-cli');
        self::assertTrue(mkdir($site, 0700, true));
        for ($index = 0; $index < 4; ++$index) {
            file_put_contents($site . '/f' . $index . '.txt', 'contenu ' . $index);
        }

        $result = $this->builder($site)->build();
        self::assertSame(4, $result['files']);
    }
}
