<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\FileManager\PathResolver;
use WebsiteManager\FileManager\Root;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Tests\Support\TempDir;

final class PathResolverTest extends TestCase
{
    private TempDir $temp;
    private Root $root;
    private PathResolver $resolver;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        mkdir($this->temp->path('dossier'));
        file_put_contents($this->temp->path('dossier/fichier.txt'), 'ok');
        symlink($this->temp->path('dossier'), $this->temp->path('lien'));
        $this->root = new Root('demo', 'Démo', $this->temp->path(), false);
        $this->resolver = new PathResolver();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testResolveExistingFile(): void
    {
        self::assertSame(
            $this->temp->path('dossier/fichier.txt'),
            $this->resolver->resolve($this->root, 'dossier/fichier.txt'),
        );
    }

    public function testTraversalIsRejected(): void
    {
        $this->expectException(HttpException::class);
        $this->resolver->resolve($this->root, '../etc/passwd');
    }

    public function testSymlinkIsRejected(): void
    {
        $this->expectException(HttpException::class);
        $this->resolver->resolve($this->root, 'lien');
    }

    public function testMissingPathIsRejected(): void
    {
        $this->expectException(HttpException::class);
        $this->resolver->resolve($this->root, 'absent.txt');
    }
}
