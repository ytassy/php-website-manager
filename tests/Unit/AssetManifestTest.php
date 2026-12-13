<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Support\AssetManifest;
use WebsiteManager\Tests\Support\TempDir;

final class AssetManifestTest extends TestCase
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

    public function testEntryAndUrls(): void
    {
        $path = $this->temp->path('manifest.json');
        file_put_contents($path, json_encode([
            'src/main.js' => [
                'file' => 'js/main.js',
                'isEntry' => true,
                'css' => ['css/main.css'],
            ],
            'vendor.js' => ['file' => 'js/vendor.js'],
        ], JSON_THROW_ON_ERROR));

        $manifest = new AssetManifest($path, '/manager');
        $entry = $manifest->entry();

        self::assertSame(['/manager/assets/css/main.css'], $entry['css']);
        self::assertSame(['/manager/assets/js/main.js'], $entry['js']);
        self::assertSame('/manager/favicon.ico', $manifest->publicUrl('favicon.ico'));
    }
}
