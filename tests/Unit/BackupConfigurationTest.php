<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Config\Configuration;

final class BackupConfigurationTest extends TestCase
{
    /** @return array<string, mixed> */
    private function sample(): array
    {
        $path = dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        $values = require $path;
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);

        return $values;
    }

    /** @param array<string, mixed> $group */
    private function configuration(array $group): BackupConfiguration
    {
        $values = $this->sample();
        $values['backups']['groups'] = ['site_demo' => $group];

        return new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
    }

    public function testUnderscoresAreAllowedInGroupAndSourceIds(): void
    {
        $backups = $this->configuration([
            'label' => 'Site de démonstration',
            'enabled' => true,
            'sources' => [[
                'type' => 'dir',
                'id' => 'fichiers_site',
                'label' => 'Fichiers du site',
                'path' => '/srv/site-demo',
                'archive_path' => 'files/site_demo',
            ]],
        ]);

        self::assertSame(['site_demo'], array_keys($backups->groups()));
        self::assertSame('fichiers_site', $backups->sources($backups->group('site_demo'))[0]['id']);
    }

    public function testJobRetentionDefaultsAndInvalidValues(): void
    {
        $values = $this->sample();
        unset($values['backups']['job_retention']);
        $backups = new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
        self::assertSame(7, $backups->jobRetentionDays());
        self::assertSame(200, $backups->jobRetentionMaxJobs());
        self::assertSame(1048576, $backups->jobLogMaxBytes());

        $values = $this->sample();
        $values['backups']['job_retention'] = ['days' => 0, 'max_jobs' => 5, 'max_log_bytes' => 0];
        $backups = new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
        self::assertSame(0, $backups->jobRetentionDays());
        self::assertSame(5, $backups->jobRetentionMaxJobs());
        self::assertSame(0, $backups->jobLogMaxBytes());

        $values = $this->sample();
        $values['backups']['job_retention'] = ['days' => '7', 'max_jobs' => -1, 'max_log_bytes' => null];
        $backups = new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
        self::assertSame(7, $backups->jobRetentionDays());
        self::assertSame(200, $backups->jobRetentionMaxJobs());
        self::assertSame(1048576, $backups->jobLogMaxBytes());
    }

    public function testStepBudgetDefaultsAndClamps(): void
    {
        $backups = $this->configuration([
            'label' => 'Site',
            'enabled' => true,
            'sources' => [[
                'type' => 'dir',
                'id' => 'fichiers',
                'label' => 'Fichiers',
                'path' => '/srv/site',
                'archive_path' => 'files/site',
            ]],
        ]);
        self::assertSame(50, $backups->stepSeconds());
        self::assertSame(20, $backups->timeMarginSeconds());
        self::assertSame(20000, $backups->filesPerStep());
        self::assertSame(1073741824, $backups->bytesPerStep());
        self::assertFalse($backups->singleStep());
        self::assertSame([
            'strict' => true,
            'recent_files' => 'ignore',
            'on_missing' => 'fail',
        ], $backups->verification());

        $values = $this->sample();
        $values['backups']['step_seconds'] = 999;
        $values['backups']['time_margin_seconds'] = -5;
        $values['backups']['files_per_step'] = 1;
        $values['backups']['bytes_per_step'] = 1;
        $values['backups']['groups'] = [
            'site_demo' => [
                'label' => 'Site',
                'enabled' => true,
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => '/srv/site',
                    'archive_path' => 'files/site',
                ]],
            ],
        ];
        $clamped = new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
        self::assertSame(300, $clamped->stepSeconds());
        self::assertSame(0, $clamped->timeMarginSeconds());
        self::assertSame(10, $clamped->filesPerStep());
        self::assertSame(1048576, $clamped->bytesPerStep());

        // Les valeurs raisonnables ne doivent plus être écrasées.
        $values = $this->sample();
        $values['backups']['single_step'] = false;
        $values['backups']['step_seconds'] = 50;
        $values['backups']['files_per_step'] = 20000;
        $values['backups']['bytes_per_step'] = 1073741824;
        $values['backups']['groups'] = [
            'site_demo' => [
                'label' => 'Site',
                'enabled' => true,
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => '/srv/site',
                    'archive_path' => 'files/site',
                ]],
            ],
        ];
        $honored = new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2)));
        self::assertFalse($honored->singleStep());
        self::assertSame(50, $honored->stepSeconds());
        self::assertSame(20000, $honored->filesPerStep());
        self::assertSame(1073741824, $honored->bytesPerStep());
    }

    public function testVerificationOptionsAreReadAndFallBackSafely(): void
    {
        $values = $this->sample();
        $values['backups']['verification'] = [
            'strict' => false,
            'recent_files' => 'require',
            'on_missing' => 'warn',
        ];
        $values['backups']['groups'] = [
            'site_demo' => [
                'label' => 'Site',
                'enabled' => true,
                'sources' => [[
                    'type' => 'dir',
                    'id' => 'fichiers',
                    'label' => 'Fichiers',
                    'path' => '/srv/site',
                    'archive_path' => 'files/site',
                ]],
            ],
        ];
        $configured = (new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2))))->verification();
        self::assertSame(['strict' => false, 'recent_files' => 'require', 'on_missing' => 'warn'], $configured);

        $values['backups']['verification'] = [
            'strict' => 'oui',
            'recent_files' => 'inconnu',
            'on_missing' => 'inconnu',
        ];
        $fallback = (new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2))))->verification();
        self::assertSame(['strict' => true, 'recent_files' => 'ignore', 'on_missing' => 'fail'], $fallback);
    }

    /** @param list<array<string, mixed>> $sources */
    private function groupWithSources(array $sources): BackupConfiguration
    {
        return $this->configuration([
            'label' => 'Site',
            'enabled' => true,
            'sources' => $sources,
        ]);
    }

    /** @return array<string, mixed> */
    private function dirSource(string $id, string $archivePath, ?string $path = null): array
    {
        return [
            'type' => 'dir',
            'id' => $id,
            'label' => $id,
            'path' => $path ?? '/srv/' . $id,
            'archive_path' => $archivePath,
        ];
    }

    /** @return array<string, mixed> */
    private function databaseSource(string $id, string $archivePath, ?string $database = null): array
    {
        return [
            'type' => 'database',
            'id' => $id,
            'label' => $id,
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => $database ?? $id,
            'archive_path' => $archivePath,
        ];
    }

    public function testDuplicateArchivePathsAreRejected(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('fichiers', 'files/site'),
            $this->databaseSource('base', 'files/site'),
        ]);
        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/collision/i');
        $backups->group('site_demo');
    }

    public function testOverlappingArchivePathsAreRejected(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('fichiers', 'files'),
            $this->databaseSource('base', 'files/site'),
        ]);
        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/collision/i');
        $backups->group('site_demo');
    }

    public function testDistinctArchivePathsAreAllowed(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('fichiers', 'files/site'),
            $this->databaseSource('base', 'db/base'),
        ]);
        self::assertCount(2, $backups->sources($backups->group('site_demo')));
    }

    public function testArchivePathsThatShareASegmentPrefixAreAllowed(): void
    {
        // « files » et « files2 » ne sont pas un préfixe au sens des segments.
        $backups = $this->groupWithSources([
            $this->dirSource('fichiers', 'files'),
            $this->databaseSource('base', 'files2'),
        ]);
        self::assertCount(2, $backups->sources($backups->group('site_demo')));
    }

    public function testMultipleDirSourcesAreAllowed(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('un', 'files/un'),
            $this->dirSource('deux', 'files/deux'),
        ]);
        self::assertCount(2, $backups->sources($backups->group('site_demo')));
    }

    public function testMultipleDatabaseSourcesAreAllowed(): void
    {
        $backups = $this->groupWithSources([
            $this->databaseSource('base', 'db/base'),
            $this->databaseSource('base2', 'db/base2'),
        ]);
        self::assertCount(2, $backups->sources($backups->group('site_demo')));
    }

    public function testOverlappingDirTargetsAreRejected(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('un', 'files/un', '/srv/site'),
            $this->dirSource('deux', 'files/deux', '/srv/site/uploads'),
        ]);
        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/recouvrent/i');
        $backups->group('site_demo');
    }

    public function testDuplicateDirTargetsAreRejected(): void
    {
        $backups = $this->groupWithSources([
            $this->dirSource('un', 'files/un', '/srv/site'),
            $this->dirSource('deux', 'files/deux', '/srv/site'),
        ]);
        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/recouvrent/i');
        $backups->group('site_demo');
    }

    public function testDuplicateDatabaseTargetsAreRejected(): void
    {
        $backups = $this->groupWithSources([
            $this->databaseSource('base', 'db/base', 'shared'),
            $this->databaseSource('base2', 'db/base2', 'shared'),
        ]);
        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/même base/i');
        $backups->group('site_demo');
    }

    public function testRequireSafetyBackupDefaultsTrueAndHonorsOnlyFalse(): void
    {
        $base = [
            'label' => 'Site',
            'enabled' => true,
            'sources' => [$this->dirSource('fichiers', 'files/site')],
        ];
        self::assertTrue($this->configuration($base)->requireSafetyBackup('site_demo'));

        $disabled = $base + ['restore' => ['require_safety_backup' => false]];
        self::assertFalse($this->configuration($disabled)->requireSafetyBackup('site_demo'));

        $invalid = $base + ['restore' => ['require_safety_backup' => 'false']];
        self::assertTrue($this->configuration($invalid)->requireSafetyBackup('site_demo'));
    }

    public function testGroupIdCannotStartWithUnderscore(): void
    {
        $values = $this->sample();
        $values['backups']['groups'] = ['_site' => [
            'label' => 'Site',
            'enabled' => true,
            'sources' => [[
                'type' => 'dir',
                'id' => 'fichiers',
                'label' => 'Fichiers',
                'path' => '/srv/site',
                'archive_path' => 'files/site',
            ]],
        ]];

        $this->expectException(BackupException::class);
        (new BackupConfiguration(Configuration::fromArray($values, dirname(__DIR__, 2))))->groups();
    }

    public function testSourceIdMustBeUniqueWithinGroupEvenWithUnderscores(): void
    {
        $backups = $this->configuration([
            'label' => 'Site',
            'enabled' => true,
            'sources' => [
                [
                    'type' => 'dir',
                    'id' => 'fichiers_site',
                    'label' => 'Fichiers',
                    'path' => '/srv/site',
                    'archive_path' => 'files/site',
                ],
                [
                    'type' => 'dir',
                    'id' => 'fichiers_site',
                    'label' => 'Fichiers bis',
                    'path' => '/srv/site2',
                    'archive_path' => 'files/site2',
                ],
            ],
        ]);

        try {
            $backups->groups();
            self::fail('Identifiant de source dupliqué accepté.');
        } catch (BackupException) {
            self::assertTrue(true);
        }
    }
}
