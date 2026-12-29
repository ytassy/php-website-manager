<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupArchiveBuilder;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\RestoreArchive;
use WebsiteManager\Backup\RestoreFiles;
use WebsiteManager\Backup\RestoreService;
use WebsiteManager\Backup\RestoreSessionStore;
use WebsiteManager\Backup\RestoreTargets;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class RestoreServiceTest extends TestCase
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

    public function testFilesAndDirectoryModesAreRestored(): void
    {
        [$target, $session] = $this->restore(true);

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertNull($session['error']);
        self::assertSame('hello', file_get_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0640, $this->mode($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0750, $this->mode($target . DIRECTORY_SEPARATOR . 'a'));
        self::assertSame(0700, $this->mode($target . DIRECTORY_SEPARATOR . 'b'));
        self::assertSame(0755, $this->mode($target), 'La racine cible n’est pas modifiée.');
    }

    public function testDirectoryModesCanBeDisabled(): void
    {
        [$target, $session] = $this->restore(false, 'overwrite', true, static function (string $target): void {
            chmod($target . DIRECTORY_SEPARATOR . 'a', 0755);
            chmod($target . DIRECTORY_SEPARATOR . 'b', 0755);
        });

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertNull($session['error']);
        self::assertSame('hello', file_get_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0640, $this->mode($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0755, $this->mode($target . DIRECTORY_SEPARATOR . 'a'));
        self::assertSame(0755, $this->mode($target . DIRECTORY_SEPARATOR . 'b'));
    }

    public function testEncryptedArchiveRestoresFiles(): void
    {
        [$target, $session] = $this->restore(true, 'overwrite', true, null, true);

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertNull($session['error']);
        self::assertSame('hello', file_get_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertTrue((bool) ($session['archive']['encrypted'] ?? false));
    }

    public function testChunkedEncryptedArchiveRestoresFiles(): void
    {
        $source = $this->temp->path('src-chunked');
        self::assertTrue(mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true));
        $content = random_bytes(2 * 1024 * 1024 + 123);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'big.bin', $content);

        $config = $this->configuration(
            $source,
            $source,
            true,
            null,
            true,
            null,
            ['bytes_per_step' => 1024 * 1024],
        );
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job-chunked');

        $state = null;
        $guard = 0;
        do {
            $step = $builder->step($state, microtime(true) + 30);
            $state = $step['state'];
        } while (!$step['done'] && ++$guard < 200);
        self::assertTrue($step['done']);
        self::assertLessThan(200, $guard);
        self::assertTrue((bool) ($step['result']['encrypted'] ?? false));
        $archiveName = (string) $step['result']['archive'];

        // Le contenu n'est plus sur le disque : seule l'archive chiffrée le
        // contient. La restauration doit déchiffrer l'enveloppe puis rétablir
        // le fichier.
        unlink($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'big.bin');

        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archiveName,
            'scope' => ['files' => ['source_id' => 'fichiers', 'mode' => 'overwrite']],
            'confirm_target' => true,
            'skip_safety' => true,
        ], 'test-user');
        self::assertSame('decrypt', $session['tasks'][0]['kind'] ?? null);
        self::assertSame('pending', $session['tasks'][0]['status'] ?? null);
        $guard = 0;
        while (in_array($session['phase'], ['prepared', 'decrypt', 'files', 'database'], true) && $guard++ < 20) {
            $session = $restore->step($session['id']);
        }
        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertTrue((bool) ($session['archive']['encrypted'] ?? false));
        self::assertSame('done', $session['tasks'][0]['status'] ?? null);
        self::assertSame(
            $content,
            file_get_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'big.bin'),
        );
    }

    public function testMirrorRemovesEntriesAbsentFromArchive(): void
    {
        [$target, $session] = $this->restore(true, 'mirror', true, static function (string $target): void {
            file_put_contents($target . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
            mkdir($target . DIRECTORY_SEPARATOR . 'old' . DIRECTORY_SEPARATOR . 'sub', 0755, true);
            file_put_contents($target . DIRECTORY_SEPARATOR . 'old' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
            file_put_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
            rmdir($target . DIRECTORY_SEPARATOR . 'b');
            file_put_contents($target . DIRECTORY_SEPARATOR . 'b', 'conflit de type');
        });

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertNull($session['error']);
        self::assertSame('hello', file_get_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertFileDoesNotExist($target . DIRECTORY_SEPARATOR . 'stale.txt');
        self::assertDirectoryDoesNotExist($target . DIRECTORY_SEPARATOR . 'old');
        self::assertFileDoesNotExist($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'stale.txt');
        self::assertDirectoryExists($target . DIRECTORY_SEPARATOR . 'b');
        self::assertGreaterThan(0, $session['removed']);
    }

    public function testMirrorRequiresConfirmation(): void
    {
        $this->expectException(\WebsiteManager\Backup\BackupException::class);
        $this->restore(true, 'mirror', false);
    }

    public function testMirrorNeverDeletesArchiveDirectory(): void
    {
        $target = $this->temp->path('target');
        mkdir($target . DIRECTORY_SEPARATOR . 'archives' . DIRECTORY_SEPARATOR . 'sub', 0755, true);
        mkdir($target . DIRECTORY_SEPARATOR . 'stale', 0755, true);
        file_put_contents($target . DIRECTORY_SEPARATOR . 'keep.txt', 'keep');
        file_put_contents($target . DIRECTORY_SEPARATOR . 'stale' . DIRECTORY_SEPARATOR . 'file.txt', 'stale');
        file_put_contents($target . DIRECTORY_SEPARATOR . 'archives' . DIRECTORY_SEPARATOR . 'old.zip', 'zip');
        file_put_contents($target . DIRECTORY_SEPARATOR . 'archives' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'old2.zip', 'zip');

        $config = $this->configuration($target, $target, true, $target . DIRECTORY_SEPARATOR . 'archives');
        $backups = new BackupConfiguration($config);
        $sessions = new RestoreSessionStore($config);
        $targets = new RestoreTargets($config, $backups);
        $archive = new RestoreArchive($config, $backups, $targets);
        $files = new RestoreFiles($config, $archive, $targets);
        $prune = new \ReflectionMethod($files, 'pruneMirror');
        $removed = $prune->invoke($files, $target, ['keep.txt' => 'file']);

        self::assertGreaterThan(0, $removed);
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'keep.txt');
        self::assertDirectoryDoesNotExist($target . DIRECTORY_SEPARATOR . 'stale');
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'archives' . DIRECTORY_SEPARATOR . 'old.zip');
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'archives' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'old2.zip');

        $remove = new \ReflectionMethod($files, 'removePath');
        try {
            $remove->invoke($files, $target . DIRECTORY_SEPARATOR . 'archives');
            self::fail('Dossier des archives supprimé.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertStringContainsString('archives', $error->getMessage());
        }
    }

    public function testMirrorNeverDeletesOutsideTargetOrFollowsSymlinks(): void
    {
        $outside = $this->temp->path('outside');
        mkdir($outside, 0755, true);
        file_put_contents($outside . DIRECTORY_SEPARATOR . 'victim.txt', 'victim');

        [$target, $session] = $this->restore(true, 'mirror', true, static function (string $target) use ($outside): void {
            symlink($outside, $target . DIRECTORY_SEPARATOR . 'escape');
        });

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertFileExists($outside . DIRECTORY_SEPARATOR . 'victim.txt');
        self::assertFalse(is_link($target . DIRECTORY_SEPARATOR . 'escape'));
        self::assertFileExists($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt');
    }

    public function testMirrorRefusesSymlinkTarget(): void
    {
        [$config, $backups, $archive, $source] = $this->fileArchive();
        $outside = $this->temp->path('outside');
        mkdir($outside, 0755, true);
        rename($source, $this->temp->path('src-real'));
        symlink($outside, $source);
        $restore = new RestoreService($config, $backups);

        $this->expectException(\WebsiteManager\Backup\BackupException::class);
        $this->expectExceptionMessage('lien symbolique');
        $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'mirror']]]],
            'confirm_target' => true,
            'confirm_mirror' => true,
            'skip_safety' => true,
        ], 'test-user');
    }

    public function testMirrorRefusesPathTraversalEntryBeforePruning(): void
    {
        [$config, $backups, $archive, $source] = $this->fileArchive();
        file_put_contents($source . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
        $outside = $this->temp->path('outside');
        mkdir($outside, 0755, true);
        file_put_contents($outside . DIRECTORY_SEPARATOR . 'victim.txt', 'victim');
        $archivePath = $config->archiveDir() . DIRECTORY_SEPARATOR . $archive;
        $this->addArchiveEntry($archivePath, str_repeat('b', 64), 'files/src/../outside.txt', 'evil');
        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'mirror']]]],
            'confirm_target' => true,
            'confirm_mirror' => true,
            'skip_safety' => true,
        ], 'test-user');
        $session = $restore->step($session['id']);

        self::assertSame('failed', $session['phase']);
        self::assertStringContainsString('Chemin d’archive interdit', (string) $session['error']);
        self::assertFileExists($source . DIRECTORY_SEPARATOR . 'stale.txt');
        self::assertFileExists($outside . DIRECTORY_SEPARATOR . 'victim.txt');
    }

    public function testMirrorRefusesTargetChangedAfterSessionStart(): void
    {
        [$config, $backups, $archive, $sourceA] = $this->fileArchive();
        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'mirror']]]],
            'confirm_target' => true,
            'confirm_mirror' => true,
            'skip_safety' => true,
        ], 'test-user');
        $sourceB = $this->temp->path('src-b');
        mkdir($sourceB, 0755, true);
        file_put_contents($sourceB . DIRECTORY_SEPARATOR . 'b.txt', 'B');
        $config2 = $this->configuration($sourceB, $sourceB, true);
        $restore2 = new RestoreService($config2, new BackupConfiguration($config2));
        $result = $restore2->step($session['id']);

        self::assertSame('failed', $result['phase']);
        self::assertStringContainsString('ne correspond plus', (string) $result['error']);
        self::assertFileExists($sourceA . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt');
    }

    public function testMirrorRefusesIncompleteSource(): void
    {
        [$config, $backups, $archive] = $this->fileArchive();
        $archivePath = $config->archiveDir() . DIRECTORY_SEPARATOR . $archive;
        $this->rewriteManifest($archivePath, str_repeat('b', 64), static function (array &$manifest): void {
            foreach ($manifest['sources'] as &$source) {
                if (is_array($source) && ($source['type'] ?? '') === 'dir') $source['complete'] = false;
            }
            unset($source);
        });
        $restore = new RestoreService($config, $backups);

        $this->expectException(\WebsiteManager\Backup\BackupException::class);
        $this->expectExceptionMessage('archive ou source incomplète');
        $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'mirror']]]],
            'confirm_target' => true,
            'confirm_mirror' => true,
            'skip_safety' => true,
        ], 'test-user');
    }

    public function testRestoreRefusesWhenSavedPathDiffersFromConfiguration(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        $config = $this->configuration($source, $source, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];

        $moved = $this->temp->path('moved');
        mkdir($moved, 0755, true);
        $config2 = $this->configuration($moved, $moved, true);
        $restore = new RestoreService($config2, new BackupConfiguration($config2));
        try {
            $restore->start([
                'group' => 'demo',
                'archive' => $archive,
                'scope' => ['files' => ['source_id' => 'fichiers', 'mode' => 'overwrite']],
                'confirm_target' => true,
                'skip_safety' => true,
            ], 'test-user');
            self::fail('Restauration acceptée malgré un dossier sauvegardé différent.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertStringContainsString('diffère du dossier configuré', $error->getMessage());
        }
        self::assertDirectoryExists($moved, 'Le dossier configuré n’a pas été touché.');
    }

    public function testRestoreRequiresTargetConfirmation(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        $config = $this->configuration($source, $source, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];
        $restore = new RestoreService($config, $backups);
        try {
            $restore->start([
                'group' => 'demo',
                'archive' => $archive,
                'scope' => ['files' => ['source_id' => 'fichiers', 'mode' => 'overwrite']],
                'skip_safety' => true,
            ], 'test-user');
            self::fail('Restauration acceptée sans confirmation de la cible.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertSame('CONFIRM_TARGET_REQUIRED', $error->getMessage());
        }
    }

    public function testMirrorRefusesArchiveWithoutArchivePath(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');

        $config = $this->configuration($source, $source, true);
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job');
        $archive = $builder->build()['archive'];
        $archivePath = $config->archiveDir() . DIRECTORY_SEPARATOR . $archive;
        $this->rewriteManifest($archivePath, str_repeat('b', 64));
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');

        $restore = new RestoreService($config, $backups);
        try {
            $restore->start([
                'group' => 'demo',
                'archive' => $archive,
                'scope' => ['files' => ['source_id' => 'fichiers', 'mode' => 'mirror']],
                'confirm_target' => true,
                'confirm_mirror' => true,
                'skip_safety' => true,
            ], 'test-user');
            self::fail('Mode miroir accepté sans archive_path.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertStringContainsString('archive_path', $error->getMessage());
        }
        self::assertFileExists($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'stale.txt');
    }

    public function testRestoreRefusesArchiveWithoutSavedPath(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        $config = $this->configuration($source, $source, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];
        $this->rewriteManifest($config->archiveDir() . DIRECTORY_SEPARATOR . $archive, str_repeat('b', 64), static function (array &$manifest): void {
            foreach ($manifest['sources'] as &$item) {
                if (is_array($item) && ($item['type'] ?? '') === 'dir') $item['path'] = '';
            }
            unset($item);
        });

        $restore = new RestoreService($config, $backups);
        try {
            $restore->start([
                'group' => 'demo',
                'archive' => $archive,
                'scope' => ['files' => ['source_id' => 'fichiers', 'mode' => 'overwrite']],
                'confirm_target' => true,
                'skip_safety' => true,
            ], 'test-user');
            self::fail('Archive sans chemin sauvegardé acceptée.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertStringContainsString('absent du manifeste', $error->getMessage());
        }
    }

    public function testMultipleDirectorySourcesAreRestoredInOneSession(): void
    {
        $sourceA = $this->temp->path('src-a');
        $sourceB = $this->temp->path('src-b');
        mkdir($sourceA, 0755, true);
        mkdir($sourceB, 0755, true);
        file_put_contents($sourceA . DIRECTORY_SEPARATOR . 'a.txt', 'A');
        file_put_contents($sourceB . DIRECTORY_SEPARATOR . 'b.txt', 'B');

        $config = $this->configurationWithSources([
            [
                'type' => 'dir',
                'id' => 'a',
                'label' => 'A',
                'path' => $sourceA,
                'archive_path' => 'files/a',
                'exclude' => [],
                'include' => [],
                'max_file_bytes' => null,
            ],
            [
                'type' => 'dir',
                'id' => 'b',
                'label' => 'B',
                'path' => $sourceB,
                'archive_path' => 'files/b',
                'exclude' => [],
                'include' => [],
                'max_file_bytes' => null,
            ],
        ], $sourceA, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];

        unlink($sourceA . DIRECTORY_SEPARATOR . 'a.txt');
        unlink($sourceB . DIRECTORY_SEPARATOR . 'b.txt');

        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [
                ['source_id' => 'a', 'mode' => 'overwrite'],
                ['source_id' => 'b', 'mode' => 'overwrite'],
            ]]],
            'confirm_target' => true,
            'skip_safety' => true,
        ], 'test-user');
        $guard = 0;
        while (in_array($session['phase'], ['prepared', 'decrypt', 'files', 'database'], true) && $guard++ < 20) {
            $session = $restore->step($session['id']);
        }

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertSame('A', file_get_contents($sourceA . DIRECTORY_SEPARATOR . 'a.txt'));
        self::assertSame('B', file_get_contents($sourceB . DIRECTORY_SEPARATOR . 'b.txt'));
        self::assertSame(100, $session['progress']['percent']);
        self::assertSame(2, $session['progress']['tasks_total']);
        self::assertSame(2, $session['progress']['tasks_done']);
        self::assertCount(2, $session['tasks']);
        self::assertSame(['done', 'done'], array_column($session['tasks'], 'status'));
    }

    public function testSafetyBackupIsRequiredByDefaultAndAlternateBypassesIt(): void
    {
        [$config, $backups, $archive] = $this->fileArchive();
        $restore = new RestoreService($config, $backups);
        $scope = ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'overwrite']]]];
        $options = [
            'group' => 'demo',
            'archive' => $archive,
            'scope' => $scope,
            'confirm_target' => true,
        ];

        try {
            $restore->start($options, 'test-user');
            self::fail('Restauration acceptée sans sauvegarde de sécurité.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertSame('SAFETY_BACKUP_REQUIRED', $error->getMessage());
        }

        $alternate = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'alternate']]]],
        ], 'test-user');
        self::assertSame('prepared', $alternate['phase']);
        $restore->cancel($alternate['id']);

        file_put_contents($config->archiveDir() . DIRECTORY_SEPARATOR . 'demo_safety.zip', 'safety');
        $session = $restore->start($options, 'test-user');
        self::assertSame('prepared', $session['phase']);
        $restore->cancel($session['id']);
    }

    public function testSafetyBackupCanBeDisabledInConfiguration(): void
    {
        [$config, $backups, $archive] = $this->fileArchive(false);
        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'overwrite']]]],
            'confirm_target' => true,
        ], 'test-user');

        self::assertSame('prepared', $session['phase']);
        $restore->cancel($session['id']);
    }

    public function testFileModeDefaultsToMirrorAndRequiresMirrorConfirmation(): void
    {
        [$config, $backups, $archive] = $this->fileArchive();
        $restore = new RestoreService($config, $backups);
        $scope = ['files' => ['sources' => [['source_id' => 'fichiers']]]];

        try {
            $restore->start([
                'group' => 'demo',
                'archive' => $archive,
                'scope' => $scope,
                'confirm_target' => true,
                'skip_safety' => true,
            ], 'test-user');
            self::fail('Mode miroir par défaut accepté sans confirmation de suppression.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertSame('MIRROR_CONFIRMATION_REQUIRED', $error->getMessage());
        }

        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => $scope,
            'confirm_target' => true,
            'confirm_mirror' => true,
            'skip_safety' => true,
        ], 'test-user');
        self::assertSame('prepared', $session['phase']);
        $restore->cancel($session['id']);
    }

    public function testMixedAlternateAndOverwriteStillRequiresSafetyBackup(): void
    {
        $sourceA = $this->temp->path('src-a');
        $sourceB = $this->temp->path('src-b');
        mkdir($sourceA, 0755, true);
        mkdir($sourceB, 0755, true);
        file_put_contents($sourceA . DIRECTORY_SEPARATOR . 'a.txt', 'A');
        file_put_contents($sourceB . DIRECTORY_SEPARATOR . 'b.txt', 'B');
        $config = $this->configurationWithSources([
            [
                'type' => 'dir', 'id' => 'a', 'label' => 'A',
                'path' => $sourceA, 'archive_path' => 'files/a',
                'exclude' => [], 'include' => [], 'max_file_bytes' => null,
            ],
            [
                'type' => 'dir', 'id' => 'b', 'label' => 'B',
                'path' => $sourceB, 'archive_path' => 'files/b',
                'exclude' => [], 'include' => [], 'max_file_bytes' => null,
            ],
        ], $sourceA, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];
        $restore = new RestoreService($config, $backups);

        $this->expectException(\WebsiteManager\Backup\BackupException::class);
        $this->expectExceptionMessage('SAFETY_BACKUP_REQUIRED');
        $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [
                ['source_id' => 'a', 'mode' => 'alternate'],
                ['source_id' => 'b', 'mode' => 'overwrite'],
            ]]],
            'confirm_target' => true,
        ], 'test-user');
    }

    public function testActiveSessionOnSameTargetIsRejectedUntilCancelled(): void
    {
        [$config, $backups, $archive] = $this->fileArchive();
        $restore = new RestoreService($config, $backups);
        $options = [
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'fichiers', 'mode' => 'overwrite']]]],
            'confirm_target' => true,
            'skip_safety' => true,
        ];

        $first = $restore->start($options, 'test-user');
        try {
            $restore->start($options, 'test-user');
            self::fail('Deuxième restauration acceptée sur la même cible.');
        } catch (\WebsiteManager\Backup\BackupException $error) {
            self::assertStringContainsString('déjà en cours', $error->getMessage());
        }

        $restore->cancel($first['id']);
        $second = $restore->start($options, 'test-user');
        self::assertSame('prepared', $second['phase']);
        $restore->cancel($second['id']);
    }

    public function testConcurrentRestoresOnDifferentTargetsAreAllowed(): void
    {
        $sourceA = $this->temp->path('src-a');
        $sourceB = $this->temp->path('src-b');
        mkdir($sourceA, 0755, true);
        mkdir($sourceB, 0755, true);
        file_put_contents($sourceA . DIRECTORY_SEPARATOR . 'a.txt', 'A');
        file_put_contents($sourceB . DIRECTORY_SEPARATOR . 'b.txt', 'B');
        $config = $this->configurationWithSources([
            [
                'type' => 'dir', 'id' => 'a', 'label' => 'A',
                'path' => $sourceA, 'archive_path' => 'files/a',
                'exclude' => [], 'include' => [], 'max_file_bytes' => null,
            ],
            [
                'type' => 'dir', 'id' => 'b', 'label' => 'B',
                'path' => $sourceB, 'archive_path' => 'files/b',
                'exclude' => [], 'include' => [], 'max_file_bytes' => null,
            ],
        ], $sourceA, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];
        $restore = new RestoreService($config, $backups);

        $first = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'a', 'mode' => 'overwrite']]]],
            'confirm_target' => true,
            'skip_safety' => true,
        ], 'test-user');
        $second = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => ['sources' => [['source_id' => 'b', 'mode' => 'overwrite']]]],
            'confirm_target' => true,
            'skip_safety' => true,
        ], 'test-user');

        self::assertSame('prepared', $first['phase']);
        self::assertSame('prepared', $second['phase']);
        $restore->cancel($first['id']);
        $restore->cancel($second['id']);
    }

    public function testListSkipsMalformedSessions(): void
    {
        $config = $this->configuration($this->temp->path('src'), $this->temp->path('target'), true);
        $restore = new RestoreService($config, new BackupConfiguration($config));
        $dir = $config->dataDir() . DIRECTORY_SEPARATOR . 'restores';
        $base = [
            'id' => 'valid-session',
            'phase' => 'prepared',
            'created_at' => '2026-12-29T00:00:00Z',
            'archive' => ['name' => 'demo_2026-12-29__00-00-00.zip', 'manifest' => ['sources' => []]],
            'scope' => [],
            'tasks' => [],
        ];
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'valid.json', json_encode($base + ['progress' => []]));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'broken.json', json_encode(array_merge(
            $base,
            ['id' => 'broken-session', 'progress' => 'oops'],
        )));
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'invalid.json', 'not json');

        $sessions = $restore->list();
        self::assertSame(['valid-session'], array_column($sessions, 'id'));
    }

    public function testInspectReportsPathMismatch(): void
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        $config = $this->configuration($source, $source, true);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];

        $moved = $this->temp->path('moved');
        mkdir($moved, 0755, true);
        $config2 = $this->configuration($moved, $moved, true);
        $restore = new RestoreService($config2, new BackupConfiguration($config2));
        $inspection = $restore->inspect($archive);
        $sourceInfo = $inspection['sources'][0];

        self::assertTrue($sourceInfo['configured']);
        self::assertTrue($sourceInfo['path_mismatch']);
        self::assertStringContainsString('diffère', (string) $sourceInfo['blocked_reason']);
    }

    private function rewriteManifest(string $archivePath, string $integrityKey, ?\Closure $mutate = null): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archivePath));
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        self::assertIsArray($manifest);
        if ($mutate !== null) {
            $mutate($manifest);
        } else {
            foreach ($manifest['sources'] as &$source) {
                if (is_array($source) && ($source['type'] ?? '') === 'dir') $source['archive_path'] = '';
            }
            unset($source);
        }
        self::assertTrue($zip->deleteName('manifest.json'));
        self::assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
        $zip->close();

        $this->refreshArchiveSidecar($archivePath, $integrityKey);
    }

    private function addArchiveEntry(string $archivePath, string $integrityKey, string $name, string $contents): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($archivePath));
        self::assertTrue($zip->addFromString($name, $contents));
        $zip->close();

        $this->refreshArchiveSidecar($archivePath, $integrityKey);
    }

    private function refreshArchiveSidecar(string $archivePath, string $integrityKey): void
    {
        clearstatcache();
        $sidecarPath = $archivePath . '.meta.json';
        $sidecar = json_decode((string) file_get_contents($sidecarPath), true);
        self::assertIsArray($sidecar);
        $sidecar['sha256'] = hash_file('sha256', $archivePath);
        $sidecar['size'] = filesize($archivePath);
        unset($sidecar['hmac']);
        $sidecar['hmac'] = hash_hmac('sha256', json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $integrityKey);
        file_put_contents($sidecarPath, json_encode($sidecar, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @return array{0:string,1:array<string,mixed>} */
    private function restore(
        bool $directoryModes,
        string $mode = 'overwrite',
        bool $confirmMirror = true,
        ?\Closure $prepareTarget = null,
        bool $encrypted = false,
    ): array {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        mkdir($source . DIRECTORY_SEPARATOR . 'b', 0755, true);
        chmod($source . DIRECTORY_SEPARATOR . 'a', 0750);
        chmod($source . DIRECTORY_SEPARATOR . 'b', 0700);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        chmod($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 0640);

        $config = $this->configuration($source, $source, $directoryModes, null, $encrypted);
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job');
        $archive = $builder->build()['archive'];

        // La cible d'une restauration est le dossier source sauvegardé : on le
        // prépare après la sauvegarde pour vérifier que l'archive le rétablit.
        if ($mode === 'overwrite') {
            unlink($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt');
            file_put_contents($source . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
        }
        if ($prepareTarget !== null) $prepareTarget($source);

        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => [
                'source_id' => 'fichiers',
                'mode' => $mode,
            ]],
            'confirm_target' => true,
            'confirm_mirror' => $confirmMirror,
            'skip_safety' => true,
        ], 'test-user');
        $guard = 0;
        while (in_array($session['phase'], ['prepared', 'decrypt', 'files', 'database'], true) && $guard++ < 20) {
            $session = $restore->step($session['id']);
        }

        return [$source, $session];
    }

    /** @return array{0:Configuration,1:BackupConfiguration,2:string,3:string} */
    private function fileArchive(?bool $requireSafetyBackup = null): array
    {
        $source = $this->temp->path('src');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        $config = $this->configuration($source, $source, true, null, false, $requireSafetyBackup);
        $backups = new BackupConfiguration($config);
        $archive = (new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job'))->build()['archive'];

        return [$config, $backups, $archive, $source];
    }

    private function configuration(
        string $source,
        string $target,
        bool $directoryModes,
        ?string $archiveDir = null,
        bool $encrypted = false,
        ?bool $requireSafetyBackup = null,
        array $backupOverrides = [],
    ): Configuration
    {
        return $this->configurationWithSources([[
            'type' => 'dir',
            'id' => 'fichiers',
            'label' => 'Fichiers',
            'path' => $source,
            'archive_path' => 'files/src',
            'exclude' => [],
            'include' => [],
            'max_file_bytes' => null,
        ]], $target, $directoryModes, $archiveDir, $encrypted, $requireSafetyBackup, $backupOverrides);
    }

    /**
     * @param list<array<string, mixed>> $sources
     */
    private function configurationWithSources(
        array $sources,
        string $target,
        bool $directoryModes,
        ?string $archiveDir = null,
        bool $encrypted = false,
        ?bool $requireSafetyBackup = null,
        array $backupOverrides = [],
    ): Configuration
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('data');
        $values['app']['archive_dir'] = $archiveDir ?? $this->temp->path('data/backups');
        $values['backups']['encryption'] = $encrypted
            ? ['enabled' => true, 'keys' => ['demo-2026' => ['password' => str_repeat('p', 32), 'created_at' => '2026-12-13']]]
            : ['enabled' => false, 'keys' => []];
        $values['backups']['integrity_key'] = str_repeat('b', 64);
        $group = [
            'label' => 'Démo',
            'enabled' => true,
            'sources' => $sources,
            's3' => ['enabled' => false],
            'notifications' => ['telegram' => false, 'discord' => false, 'slack' => false],
        ];
        if ($encrypted) {
            $group['encryption_key'] = 'demo-2026';
        }
        if ($requireSafetyBackup !== null) {
            $group['restore'] = ['require_safety_backup' => $requireSafetyBackup];
        }
        $values['backups']['groups'] = ['demo' => $group];
        if ($backupOverrides !== []) {
            $values['backups'] = array_replace($values['backups'], $backupOverrides);
        }
        $values['file_manager']['roots'] = [[
            'id' => 'target',
            'label' => 'Cible',
            'path' => $target,
            'read_only' => false,
        ]];
        $values['restore']['directory_modes'] = $directoryModes;

        return Configuration::fromArray($values, dirname(__DIR__, 2));
    }

    private function mode(string $path): int
    {
        clearstatcache(true, $path);
        $mode = fileperms($path);
        self::assertIsInt($mode);

        return $mode & 0777;
    }
}
