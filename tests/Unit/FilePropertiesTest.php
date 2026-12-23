<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Config\Configuration;
use WebsiteManager\FileManager\FileManagerService;
use WebsiteManager\Tests\Support\TempDir;

final class FilePropertiesTest extends TestCase
{
    private TempDir $temp;
    private FileManagerService $files;
    private string $root;

    protected function setUp(): void
    {
        $this->temp = new TempDir('wm-props-');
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
                'excluded_names' => ['.git', 'node_modules'],
                'roots' => [['id' => 'demo', 'label' => 'Démo', 'path' => $this->root]],
            ],
        ], dirname(__DIR__, 2));
        $this->files = new FileManagerService($config);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testFileProperties(): void
    {
        $path = $this->root . '/exemple.txt';
        file_put_contents($path, 'hello');
        chmod($path, 0640);

        $properties = $this->files->properties('demo', 'exemple.txt');

        self::assertSame('file', $properties['type']);
        self::assertSame('exemple.txt', $properties['name']);
        self::assertSame(5, $properties['size']);
        self::assertSame('txt', $properties['extension']);
        self::assertSame('text/plain', $properties['mime']);
        self::assertSame(0640, $properties['mode']);
        self::assertSame('rw-r-----', $properties['mode_text']);
        self::assertFalse($properties['read_only']);
        self::assertArrayNotHasKey('files_count', $properties);
    }

    public function testDirectoryPropertiesCountContentRecursively(): void
    {
        mkdir($this->root . '/dossier/sous', 0755, true);
        mkdir($this->root . '/dossier/vide', 0755, true);
        mkdir($this->root . '/dossier/.git', 0755, true);
        file_put_contents($this->root . '/dossier/a.txt', 'abc');
        file_put_contents($this->root . '/dossier/sous/b.txt', '12345');
        file_put_contents($this->root . '/dossier/.git/ignore.txt', 'ignore');
        symlink($this->root . '/dossier/a.txt', $this->root . '/dossier/lien.txt');

        $properties = $this->files->properties('demo', 'dossier');

        self::assertSame('dir', $properties['type']);
        self::assertNull($properties['size']);
        self::assertSame(2, $properties['files_count']);
        self::assertSame(2, $properties['directories_count']);
        self::assertSame(8, $properties['total_bytes']);
        self::assertNull($properties['mime']);
    }
}
