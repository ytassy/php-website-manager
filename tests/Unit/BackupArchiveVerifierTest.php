<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupArchiveVerifier;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Tests\Support\TempDir;

final class BackupArchiveVerifierTest extends TestCase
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

    /**
     * @param list<array{name:string,contents:string}> $files
     * @param array<string, mixed> $manifest
     */
    private function archive(array $files, array $manifest): string
    {
        $path = $this->temp->path('archive-' . bin2hex(random_bytes(4)) . '.zip');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($files as $file) {
            self::assertTrue($zip->addFromString($file['name'], $file['contents']));
        }
        self::assertTrue($zip->addFromString(
            'manifest.json',
            json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ));
        self::assertTrue($zip->close());

        return $path;
    }

    /** @return array<string, mixed> */
    private function manifest(int $files, int $bytes): array
    {
        return [
            'format' => 'wm-backup',
            'sources' => [[
                'type' => 'dir', 'id' => 'fichiers', 'label' => 'Fichiers', 'archive_path' => 'files/site',
                'file_count' => $files, 'total_bytes' => $bytes,
            ]],
            'totals' => ['files' => $files, 'bytes' => $bytes],
        ];
    }

    public function testQuickVerificationAcceptsConsistentArchive(): void
    {
        $manifest = $this->manifest(1, 5);
        $path = $this->archive([['name' => 'files/site/a.txt', 'contents' => 'hello']], $manifest);

        BackupArchiveVerifier::quickVerify($path, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        self::assertSame(['files/site/a.txt' => 5], BackupArchiveVerifier::fileEntries($this->open($path)));
    }

    public function testQuickVerificationRejectsFileCountMismatch(): void
    {
        $manifest = $this->manifest(2, 5);
        $path = $this->archive([['name' => 'files/site/a.txt', 'contents' => 'hello']], $manifest);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/Incohérence de la source/');
        BackupArchiveVerifier::quickVerify($path, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function testQuickVerificationRejectsOrphanEntry(): void
    {
        $manifest = $this->manifest(1, 5);
        $path = $this->archive([
            ['name' => 'files/site/a.txt', 'contents' => 'hello'],
            ['name' => 'ailleurs.txt', 'contents' => 'x'],
        ], $manifest);

        $this->expectException(BackupException::class);
        $this->expectExceptionMessageMatches('/hors source/');
        BackupArchiveVerifier::quickVerify($path, json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function testStrictVerificationPoliciesForRecentFiles(): void
    {
        $root = $this->temp->path('site');
        mkdir($root, 0700, true);
        file_put_contents($root . '/ancien.txt', 'a');
        file_put_contents($root . '/recent.txt', 'b');
        touch($root . '/ancien.txt', time() - 300);

        $sources = [[
            'type' => 'dir', 'id' => 'fichiers', 'label' => 'Fichiers',
            'path' => $root, 'archive_path' => 'files/site',
        ]];
        $reports = [['type' => 'dir', 'id' => 'fichiers', 'complete' => true]];
        $entries = ['files/site/ancien.txt' => 1];
        $startedAt = time() - 60;

        $ignored = BackupArchiveVerifier::strictMissing(
            $entries, $sources, $reports, [], $startedAt, BackupArchiveVerifier::RECENT_IGNORE,
        );
        self::assertSame(0, $ignored['count']);

        $required = BackupArchiveVerifier::strictMissing(
            $entries, $sources, $reports, [], $startedAt, BackupArchiveVerifier::RECENT_REQUIRE,
        );
        self::assertSame(1, $required['count']);
        self::assertSame(['files/site/recent.txt'], $required['samples']);
    }

    public function testStrictVerificationIgnoresIncompleteSources(): void
    {
        $root = $this->temp->path('site-incomplete');
        mkdir($root, 0700, true);
        file_put_contents($root . '/absent.txt', 'a');

        $sources = [[
            'type' => 'dir', 'id' => 'fichiers', 'label' => 'Fichiers',
            'path' => $root, 'archive_path' => 'files/site',
        ]];
        $reports = [['type' => 'dir', 'id' => 'fichiers', 'complete' => false]];

        $result = BackupArchiveVerifier::strictMissing(
            [], $sources, $reports, [], time(), BackupArchiveVerifier::RECENT_REQUIRE,
        );
        self::assertSame(0, $result['count']);
    }

    private function open(string $path): \ZipArchive
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        return $zip;
    }
}
