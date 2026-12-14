<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Config\Configuration;
use WebsiteManager\FileManager\FileManagerService;
use WebsiteManager\Tests\Support\TempDir;

final class FileManagerPasteTest extends TestCase
{
    private TempDir $temp;
    private FileManagerService $files;
    private string $root;

    protected function setUp(): void
    {
        $this->temp = new TempDir('wm-paste-');
        $this->root = $this->temp->path('root');
        mkdir($this->root, 0700, true);
        $config = Configuration::fromArray([
            'schema' => 1,
            'app' => [
                'url' => 'https://localhost',
                'data_dir' => $this->temp->path('data'),
                'archive_dir' => $this->temp->path('archives'),
            ],
            'security' => ['app_key' => str_repeat('a', 64)],
            'mail' => [
                'transport' => 'mail',
                'from' => ['address' => 'test@example.test', 'name' => 'Test'],
            ],
            'file_manager' => [
                'roots' => [['id' => 'demo', 'label' => 'Démo', 'path' => $this->root]],
            ],
        ], dirname(__DIR__, 2));
        $this->files = new FileManagerService($config);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testCopyOverwritesOnlyCollidingFile(): void
    {
        $this->put('source.txt', 'nouveau');
        $this->put('destination/source.txt', 'ancien');
        $this->put('destination/keep.txt', 'garder');

        $result = $this->files->copy('demo', ['source.txt'], 'destination', true);

        self::assertSame(1, $result['succeeded']);
        self::assertSame(0, $result['failed']);
        self::assertSame('nouveau', $this->read('destination/source.txt'));
        self::assertSame('garder', $this->read('destination/keep.txt'));
    }

    public function testCopyIgnoreLeavesExistingFileUntouched(): void
    {
        $this->put('source-ignore.txt', 'nouveau');
        $this->put('destination/source-ignore.txt', 'ancien');

        $result = $this->files->copy('demo', ['source-ignore.txt'], 'destination', false, true);

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['skipped']);
        self::assertSame(0, $result['failed']);
        self::assertSame('ancien', $this->read('destination/source-ignore.txt'));
    }

    public function testCopyOverwriteMergesNestedDirectoriesAndKeepsExtras(): void
    {
        $this->put('src-dir/root-new.txt', 'root-new');
        $this->put('src-dir/sub/new.txt', 'new');
        $this->put('src-dir/sub/deep/new-deep.txt', 'new-deep');
        $this->put('src-dir/sub/collision.txt', 'new-collision');

        $this->put('destination/src-dir/root-keep.txt', 'keep-root');
        $this->put('destination/src-dir/sub/keep.txt', 'keep-sub');
        $this->put('destination/src-dir/sub/collision.txt', 'old-collision');
        $this->put('destination/src-dir/sub/deep/keep-deep.txt', 'keep-deep');

        $result = $this->files->copy('demo', ['src-dir'], 'destination', true);

        self::assertSame(1, $result['succeeded']);
        self::assertSame(0, $result['failed']);
        self::assertSame('root-new', $this->read('destination/src-dir/root-new.txt'));
        self::assertSame('new', $this->read('destination/src-dir/sub/new.txt'));
        self::assertSame('new-deep', $this->read('destination/src-dir/sub/deep/new-deep.txt'));
        self::assertSame('new-collision', $this->read('destination/src-dir/sub/collision.txt'));
        self::assertSame('keep-root', $this->read('destination/src-dir/root-keep.txt'));
        self::assertSame('keep-sub', $this->read('destination/src-dir/sub/keep.txt'));
        self::assertSame('keep-deep', $this->read('destination/src-dir/sub/deep/keep-deep.txt'));
    }

    public function testMoveOverwriteMergesNestedDirectoriesAndRemovesSource(): void
    {
        $this->put('move-src/sub/new.txt', 'new');
        $this->put('move-destination/move-src/sub/keep.txt', 'keep');

        $result = $this->files->move('demo', ['move-src'], 'move-destination', true);

        self::assertSame(1, $result['succeeded']);
        self::assertFalse(file_exists($this->root . '/move-src'));
        self::assertSame('new', $this->read('move-destination/move-src/sub/new.txt'));
        self::assertSame('keep', $this->read('move-destination/move-src/sub/keep.txt'));
    }

    public function testTypeMismatchIsRefusedWithoutDeletingTarget(): void
    {
        $this->put('type-src/a.txt', 'source');
        $this->put('type-destination/type-src', 'target-file');

        $result = $this->files->copy('demo', ['type-src'], 'type-destination', true);

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['failed']);
        self::assertSame('target-file', $this->read('type-destination/type-src'));
        self::assertFileDoesNotExist($this->root . '/type-destination/type-src/a.txt');
    }

    public function testMoveIgnoreKeepsSourceAndTarget(): void
    {
        $this->put('move-ignore-src/file.txt', 'new');
        $this->put('move-destination/move-ignore-src/file.txt', 'old');

        $result = $this->files->move('demo', ['move-ignore-src'], 'move-destination', false, true);

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['skipped']);
        self::assertFileExists($this->root . '/move-ignore-src/file.txt');
        self::assertSame('old', $this->read('move-destination/move-ignore-src/file.txt'));
    }

    public function testMoveTypeMismatchIsRefusedWithoutDeletingAnything(): void
    {
        $this->put('type-move-src/a.txt', 'source');
        $this->put('type-move-destination/type-move-src', 'target-file');

        $result = $this->files->move('demo', ['type-move-src'], 'type-move-destination', true);

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['failed']);
        self::assertFileExists($this->root . '/type-move-src/a.txt');
        self::assertSame('target-file', $this->read('type-move-destination/type-move-src'));
    }

    public function testCopyIgnoreSkipsWholeNestedDirectory(): void
    {
        $this->put('ignore-dir/sub/new.txt', 'new');
        $this->put('ignore-destination/ignore-dir/sub/old.txt', 'old');

        $result = $this->files->copy('demo', ['ignore-dir'], 'ignore-destination', false, true);

        self::assertSame(1, $result['skipped']);
        self::assertFileDoesNotExist($this->root . '/ignore-destination/ignore-dir/sub/new.txt');
        self::assertSame('old', $this->read('ignore-destination/ignore-dir/sub/old.txt'));
    }

    public function testSymlinkSourceIsRefused(): void
    {
        $this->put('real/file.txt', 'ok');
        $this->put('destination/.keep', '');
        symlink($this->root . '/real', $this->root . '/link-dir');

        $result = $this->files->copy('demo', ['link-dir'], 'destination', true);

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['failed']);
        self::assertDirectoryDoesNotExist($this->root . '/destination/link-dir');
    }

    public function testExistingTargetWithoutOverwriteIsReportedAsFailure(): void
    {
        $this->put('conflict.txt', 'new');
        $this->put('destination/conflict.txt', 'old');

        $result = $this->files->copy('demo', ['conflict.txt'], 'destination');

        self::assertSame(0, $result['succeeded']);
        self::assertSame(1, $result['failed']);
        self::assertSame('old', $this->read('destination/conflict.txt'));
    }

    private function put(string $relative, string $contents): void
    {
        $path = $this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            self::fail('Impossible de créer le dossier de test.');
        }
        file_put_contents($path, $contents);
    }

    private function read(string $relative): string
    {
        $contents = file_get_contents($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
        self::assertIsString($contents);
        return $contents;
    }
}
