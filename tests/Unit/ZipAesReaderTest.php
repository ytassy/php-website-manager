<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\ArchivePackage;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\ZipAesReader;
use WebsiteManager\Tests\Support\TempDir;

final class ZipAesReaderTest extends TestCase
{
    private const PASSWORD = 'mot-de-passe-de-test-123456';

    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function innerZip(): string
    {
        $path = $this->temp->path('inner.zip');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        self::assertTrue($zip->addFromString(
            'manifest.json',
            '{"format":"wm-backup","sources":[]}',
        ));
        self::assertTrue($zip->addFromString('files/site/a.txt', str_repeat('bonjour ', 500)));
        self::assertTrue($zip->addFromString('files/site/b.bin', random_bytes(200000)));
        self::assertTrue($zip->close());
        return $path;
    }

    private function wrapped(string $inner): string
    {
        $outer = $this->temp->path('outer-' . bin2hex(random_bytes(4)) . '.zip');
        ArchivePackage::wrap($inner, $outer, self::PASSWORD);
        return $outer;
    }

    public function testReadsRangesAndInnerManifestWithoutExtractingEverything(): void
    {
        $inner = $this->innerZip();
        $outer = $this->wrapped($inner);

        $reader = new ZipAesReader($outer, self::PASSWORD);
        self::assertSame(filesize($inner), $reader->plainSize());
        self::assertSame(file_get_contents($inner), $reader->readRange(0, $reader->plainSize()));
        self::assertSame(
            '{"format":"wm-backup","sources":[]}',
            $reader->readInnerEntry('manifest.json'),
        );

        $manifest = ArchivePackage::readManifest($outer, self::PASSWORD);
        self::assertSame('{"format":"wm-backup","sources":[]}', $manifest['manifest']);
        self::assertSame(filesize($inner), $manifest['inner_size']);
    }

    public function testExtractionIsResumableAndVerifiesCrcAndHmac(): void
    {
        $inner = $this->innerZip();
        $outer = $this->wrapped($inner);
        $output = $this->temp->path('extracted.zip');
        $state = (new ZipAesReader($outer, self::PASSWORD))->initialState();

        $guard = 0;
        do {
            $reader = new ZipAesReader($outer, self::PASSWORD);
            $done = $reader->extractStep($output, $state, 7000, null);
            ++$guard;
        } while (!$done && $guard < 500);

        self::assertTrue($done);
        self::assertLessThan(500, $guard);
        self::assertSame(file_get_contents($inner), file_get_contents($output));
        self::assertTrue((bool) ($state['done'] ?? false));
        self::assertArrayNotHasKey('crc', $state);
        self::assertArrayNotHasKey('hmac', $state);
    }

    public function testLegacyLibzipEnvelopeIsStillReadable(): void
    {
        $inner = $this->innerZip();
        $outer = $this->temp->path('legacy.zip');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($outer, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        self::assertTrue($zip->addFile($inner, 'archive.zip'));
        self::assertTrue($zip->setCompressionName('archive.zip', \ZipArchive::CM_STORE));
        self::assertTrue($zip->setEncryptionName('archive.zip', \ZipArchive::EM_AES_256, self::PASSWORD));
        self::assertTrue($zip->close());

        $reader = new ZipAesReader($outer, self::PASSWORD);
        self::assertSame(
            '{"format":"wm-backup","sources":[]}',
            $reader->readInnerEntry('manifest.json'),
        );
        $output = $this->temp->path('legacy-extracted.zip');
        $state = [];
        self::assertTrue($reader->extractStep($output, $state, PHP_INT_MAX, null));
        self::assertSame(file_get_contents($inner), file_get_contents($output));
    }

    public function testWrongPasswordIsRejected(): void
    {
        $outer = $this->wrapped($this->innerZip());
        $this->expectException(BackupException::class);
        new ZipAesReader($outer, 'mauvais-mot-de-passe');
    }

    public function testTamperedCiphertextIsRejectedDuringExtraction(): void
    {
        $inner = $this->innerZip();
        $outer = $this->wrapped($inner);
        $tampered = $this->temp->path('tampered.zip');
        $bytes = file_get_contents($outer);
        self::assertIsString($bytes);
        $position = min(1000, strlen($bytes) - 1);
        $bytes[$position] = chr(ord($bytes[$position]) ^ 0xFF);
        file_put_contents($tampered, $bytes);

        $reader = new ZipAesReader($tampered, self::PASSWORD);
        $output = $this->temp->path('tampered-extracted.zip');
        $state = [];
        $this->expectException(BackupException::class);
        try {
            $reader->extractStep($output, $state, PHP_INT_MAX, null);
        } finally {
            self::assertFileDoesNotExist($output);
        }
    }
}
