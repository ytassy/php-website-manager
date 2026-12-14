<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\DirectoryModes;
use WebsiteManager\Tests\Support\TempDir;

final class DirectoryModesTest extends TestCase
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

    public function testStoreCollectAndApplyModes(): void
    {
        $zip = $this->archive([
            'files/a/' => 0750,
            'files/a/b/' => 0500,
            'files/c/' => 0700,
            'other/ignore/' => 0777,
        ]);

        self::assertSame(
            ['a' => 0750, 'a/b' => 0500, 'c' => 0700],
            DirectoryModes::collect($zip, 'files/'),
        );

        $base = $this->temp->path('target');
        foreach (['', 'a', 'a/b', 'c'] as $directory) {
            $path = $directory === '' ? $base : $base . DIRECTORY_SEPARATOR . $directory;
            mkdir($path, 0755, true);
            chmod($path, 0755);
        }
        chmod($base, 0700);

        DirectoryModes::apply($base, DirectoryModes::collect($zip, 'files/'));

        self::assertSame(0750, $this->mode($base . '/a'));
        self::assertSame(0500, $this->mode($base . '/a/b'));
        self::assertSame(0700, $this->mode($base . '/c'));
        // La racine cible ne correspond à aucune entrée : elle reste intacte.
        self::assertSame(0700, $this->mode($base));

        $zip->close();
    }

    public function testZeroModeIsTreatedAsUnknown(): void
    {
        $zip = $this->archive(['files/zero/' => 0]);

        self::assertSame([], DirectoryModes::collect($zip, 'files/'));

        $base = $this->temp->path('target-zero');
        mkdir($base . DIRECTORY_SEPARATOR . 'zero', 0755, true);
        chmod($base . DIRECTORY_SEPARATOR . 'zero', 0755);

        DirectoryModes::apply($base, DirectoryModes::collect($zip, 'files/'));
        self::assertSame(0755, $this->mode($base . '/zero'));

        $zip->close();
    }

    public function testMissingTargetDirectoryIsRejected(): void
    {
        $zip = $this->archive(['files/absent/' => 0750]);
        $base = $this->temp->path('target-missing');
        mkdir($base, 0755, true);

        $this->expectException(\WebsiteManager\Backup\BackupException::class);
        DirectoryModes::apply($base, DirectoryModes::collect($zip, 'files/'));
    }

    /**
     * @param array<string, int> $entries
     */
    private function archive(array $entries): \ZipArchive
    {
        $path = $this->temp->path('modes-' . bin2hex(random_bytes(4)) . '.zip');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $mode) {
            $entry = rtrim($name, '/');
            self::assertTrue($zip->addEmptyDir($entry));
            DirectoryModes::store($zip, $entry . '/', $mode);
        }
        self::assertTrue($zip->close());
        self::assertTrue($zip->open($path));

        return $zip;
    }

    private function mode(string $path): int
    {
        clearstatcache(true, $path);
        $mode = fileperms($path);
        self::assertIsInt($mode);

        return $mode & 0777;
    }
}
