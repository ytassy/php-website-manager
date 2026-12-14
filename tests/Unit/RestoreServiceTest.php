<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupArchiveBuilder;
use WebsiteManager\Backup\BackupConfiguration;
use WebsiteManager\Backup\RestoreService;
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
        [$target, $session] = $this->restore(false);

        self::assertSame('done', $session['phase'], (string) ($session['error'] ?? ''));
        self::assertNull($session['error']);
        self::assertSame('hello', file_get_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0640, $this->mode($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt'));
        self::assertSame(0755, $this->mode($target . DIRECTORY_SEPARATOR . 'a'));
        self::assertSame(0755, $this->mode($target . DIRECTORY_SEPARATOR . 'b'));
    }

    public function testMirrorRemovesEntriesAbsentFromArchive(): void
    {
        [$target, $session] = $this->restore(true, 'mirror', true, static function (string $target): void {
            file_put_contents($target . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
            mkdir($target . DIRECTORY_SEPARATOR . 'old' . DIRECTORY_SEPARATOR . 'sub', 0755, true);
            file_put_contents($target . DIRECTORY_SEPARATOR . 'old' . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
            mkdir($target . DIRECTORY_SEPARATOR . 'a', 0755, true);
            file_put_contents($target . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'stale.txt', 'stale');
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

    /** @return array{0:string,1:array<string,mixed>} */
    private function restore(
        bool $directoryModes,
        string $mode = 'overwrite',
        bool $confirmMirror = true,
        ?\Closure $prepareTarget = null,
    ): array {
        $source = $this->temp->path('src');
        $target = $this->temp->path('target');
        mkdir($source . DIRECTORY_SEPARATOR . 'a', 0755, true);
        mkdir($source . DIRECTORY_SEPARATOR . 'b', 0755, true);
        mkdir($target, 0755, true);
        chmod($source . DIRECTORY_SEPARATOR . 'a', 0750);
        chmod($source . DIRECTORY_SEPARATOR . 'b', 0700);
        chmod($target, 0755);
        file_put_contents($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 'hello');
        chmod($source . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'file.txt', 0640);
        if ($prepareTarget !== null) $prepareTarget($target);

        $config = $this->configuration($source, $target, $directoryModes);
        $backups = new BackupConfiguration($config);
        $builder = new BackupArchiveBuilder($config, $backups, 'demo', $backups->group('demo'), 'test-job');
        $archive = $builder->build()['archive'];

        $restore = new RestoreService($config, $backups);
        $session = $restore->start([
            'group' => 'demo',
            'archive' => $archive,
            'scope' => ['files' => [
                'source_id' => 'fichiers',
                'target_root' => 'target',
                'mode' => $mode,
            ]],
            'confirm_mirror' => $confirmMirror,
            'skip_safety' => true,
        ], 'test-user');
        $guard = 0;
        while (in_array($session['phase'], ['prepared', 'files', 'database'], true) && $guard++ < 20) {
            $session = $restore->step($session['id']);
        }

        return [$target, $session];
    }

    private function configuration(string $source, string $target, bool $directoryModes): Configuration
    {
        $values = require dirname(__DIR__, 2) . '/config/Configuration.sample.php';
        self::assertIsArray($values);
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
