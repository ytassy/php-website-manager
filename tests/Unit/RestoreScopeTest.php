<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\RestoreArchive;
use WebsiteManager\Backup\RestoreScope;
use WebsiteManager\Backup\RestoreSessionStore;
use WebsiteManager\Backup\RestoreTargets;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\TempDir;

final class RestoreScopeTest extends TestCase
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

    public function testLegacyFileScopeIsNormalized(): void
    {
        [$scope, $archive] = $this->fixture();
        $result = $scope->prepareFiles(
            ['source_id' => 'a', 'mode' => 'overwrite'],
            $archive,
            'demo',
            true,
            false,
        );

        self::assertSame([
            ['source_id' => 'a', 'mode' => 'overwrite', 'target_path' => '/srv/a'],
        ], $result['sources']);
    }

    public function testNewFileScopeKeepsPerSourceModes(): void
    {
        [$scope, $archive] = $this->fixture();
        $result = $scope->prepareFiles(
            ['sources' => [
                ['source_id' => 'a', 'mode' => 'alternate'],
                ['source_id' => 'b', 'mode' => 'overwrite'],
            ]],
            $archive,
            'demo',
            true,
            false,
        );

        self::assertSame([
            ['source_id' => 'a', 'mode' => 'alternate'],
            ['source_id' => 'b', 'mode' => 'overwrite', 'target_path' => '/srv/b'],
        ], $result['sources']);
    }

    public function testFileModeDefaultsToMirror(): void
    {
        [$scope, $archive] = $this->fixture();
        $legacy = $scope->prepareFiles(['source_id' => 'a'], $archive, 'demo', true, true);
        $new = $scope->prepareFiles(
            ['sources' => [['source_id' => 'a']]],
            $archive,
            'demo',
            true,
            true,
        );

        self::assertSame('mirror', $legacy['sources'][0]['mode']);
        self::assertSame('mirror', $new['sources'][0]['mode']);
    }

    public function testDuplicateFileSourcesAreRejected(): void
    {
        [$scope, $archive] = $this->fixture();
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('plusieurs fois');
        $scope->prepareFiles(
            ['sources' => [
                ['source_id' => 'a', 'mode' => 'overwrite'],
                ['source_id' => 'a', 'mode' => 'alternate'],
            ]],
            $archive,
            'demo',
            true,
            false,
        );
    }

    public function testLegacyDatabaseScopeIsNormalized(): void
    {
        [$scope, $archive] = $this->fixture();
        $result = $scope->prepareDatabase(['source_id' => 'base'], $archive, 'demo', true);

        self::assertSame([['source_id' => 'base', 'mode' => 'mirror']], $result['sources']);
    }

    public function testNewDatabaseScopeIsNormalized(): void
    {
        [$scope, $archive] = $this->fixture();
        $result = $scope->prepareDatabase(
            ['sources' => [['source_id' => 'base'], ['source_id' => 'base2']]],
            $archive,
            'demo',
            true,
        );

        self::assertSame([
            ['source_id' => 'base', 'mode' => 'mirror'],
            ['source_id' => 'base2', 'mode' => 'mirror'],
        ], $result['sources']);
    }

    public function testDatabaseModeDefaultsToMirrorAndRequiresConfirmation(): void
    {
        [$scope, $archive] = $this->fixture();

        try {
            $scope->prepareDatabase(['source_id' => 'base'], $archive, 'demo');
            self::fail('Mode miroir par défaut accepté sans confirmation de vidage.');
        } catch (BackupException $error) {
            self::assertSame('DATABASE_MIRROR_CONFIRMATION_REQUIRED', $error->getMessage());
        }

        $result = $scope->prepareDatabase(
            ['sources' => [
                ['source_id' => 'base'],
                ['source_id' => 'base2', 'mode' => 'overwrite'],
            ]],
            $archive,
            'demo',
            true,
        );

        self::assertSame([
            ['source_id' => 'base', 'mode' => 'mirror'],
            ['source_id' => 'base2', 'mode' => 'overwrite'],
        ], $result['sources']);
    }

    public function testDatabaseOverwriteModeDoesNotRequireMirrorConfirmation(): void
    {
        [$scope, $archive] = $this->fixture();
        $result = $scope->prepareDatabase(
            ['sources' => [['source_id' => 'base', 'mode' => 'overwrite']]],
            $archive,
            'demo',
        );

        self::assertSame([['source_id' => 'base', 'mode' => 'overwrite']], $result['sources']);
    }

    public function testDatabaseMirrorRefusesIncompleteArchive(): void
    {
        [$scope, $archive] = $this->fixture();
        $archive['manifest']['complete'] = false;

        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('archive ou source incomplète');
        $scope->prepareDatabase(['source_id' => 'base'], $archive, 'demo', true);
    }

    public function testDuplicateDatabaseSourcesAreRejected(): void
    {
        [$scope, $archive] = $this->fixture();
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('plusieurs fois');
        $scope->prepareDatabase(
            ['sources' => [['source_id' => 'base'], ['source_id' => 'base']]],
            $archive,
            'demo',
            true,
        );
    }

    public function testSourceTypeMismatchIsRejected(): void
    {
        [$scope, $archive] = $this->fixture();
        $this->expectException(BackupException::class);
        $this->expectExceptionMessage('Source fichiers absente de l’archive.');
        $scope->prepareFiles(
            ['sources' => [['source_id' => 'base', 'mode' => 'overwrite']]],
            $archive,
            'demo',
            true,
            false,
        );
    }

    /** @return array{0:RestoreScope,1:array<string,mixed>} */
    private function fixture(): array
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
        $values['security']['app_key'] = str_repeat('a', 64);
        $values['app']['data_dir'] = $this->temp->path('data');
        $values['app']['archive_dir'] = $this->temp->path('data/backups');
        $values['backups']['groups'] = ['demo' => [
            'label' => 'Démo',
            'enabled' => true,
            'sources' => [
                [
                    'type' => 'dir', 'id' => 'a', 'label' => 'A',
                    'path' => '/srv/a', 'archive_path' => 'files/a',
                ],
                [
                    'type' => 'dir', 'id' => 'b', 'label' => 'B',
                    'path' => '/srv/b', 'archive_path' => 'files/b',
                ],
                [
                    'type' => 'database', 'id' => 'base', 'label' => 'Base',
                    'host' => '127.0.0.1', 'port' => 3306, 'database' => 'base',
                    'archive_path' => 'db/base',
                ],
                [
                    'type' => 'database', 'id' => 'base2', 'label' => 'Base 2',
                    'host' => '127.0.0.1', 'port' => 3306, 'database' => 'base2',
                    'archive_path' => 'db/base2',
                ],
            ],
        ]];
        $config = Configuration::fromArray($values, dirname(__DIR__, 2));
        $backups = new BackupConfiguration($config);
        $sessions = new RestoreSessionStore($config);
        $targets = new RestoreTargets($config, $backups);
        $archive = new RestoreArchive($config, $backups, $targets);
        $manifest = ['manifest' => [
            'complete' => true,
            'sources' => [
                ['id' => 'a', 'type' => 'dir', 'label' => 'A', 'path' => '/srv/a', 'archive_path' => 'files/a'],
                ['id' => 'b', 'type' => 'dir', 'label' => 'B', 'path' => '/srv/b', 'archive_path' => 'files/b'],
                ['id' => 'base', 'type' => 'database', 'label' => 'Base', 'archive_path' => 'db/base'],
                ['id' => 'base2', 'type' => 'database', 'label' => 'Base 2', 'archive_path' => 'db/base2'],
            ],
        ]];
        return [new RestoreScope($archive, $targets), $manifest];
    }
}
