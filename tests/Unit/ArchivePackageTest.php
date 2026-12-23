<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\ArchivePackage;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Tests\Support\TempDir;

final class ArchivePackageTest extends TestCase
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

    private function innerZip(): string
    {
        $path = $this->temp->path('inner.zip');
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        self::assertTrue($zip->addFromString('a/file.txt', 'hello'));
        self::assertTrue($zip->close());
        return $path;
    }

    public function testWrappedArchiveIsAStandardEncryptedZipEntry(): void
    {
        $inner = $this->innerZip();
        $outer = $this->temp->path('outer.zip');
        ArchivePackage::wrap($inner, $outer, 'mot-de-passe-de-test');
        ArchivePackage::verify($outer, 'mot-de-passe-de-test');

        // L'enveloppe est un ZIP standard à une seule entrée, lisible comme
        // n'importe quel ZIP AES (7-Zip, etc.) avec le mot de passe.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($outer));
        self::assertSame(1, $zip->numFiles);
        self::assertSame(ArchivePackage::PAYLOAD_ENTRY, $zip->getNameIndex(0));
        self::assertTrue($zip->setPassword('mot-de-passe-de-test'));
        $payload = $zip->getFromName(ArchivePackage::PAYLOAD_ENTRY);
        self::assertIsString($payload);
        self::assertStringStartsWith("PK\x03\x04", $payload);
        $zip->close();

        $extracted = $this->temp->path('extracted.zip');
        ArchivePackage::extractPayload($outer, $extracted, 'mot-de-passe-de-test');
        $innerZip = new \ZipArchive();
        self::assertTrue($innerZip->open($extracted));
        self::assertSame('hello', $innerZip->getFromName('a/file.txt'));
        $innerZip->close();
    }

    public function testWrongPasswordIsRejected(): void
    {
        $inner = $this->innerZip();
        $outer = $this->temp->path('outer.zip');
        ArchivePackage::wrap($inner, $outer, 'mot-de-passe-de-test');

        $this->expectException(BackupException::class);
        ArchivePackage::extractPayload($outer, $this->temp->path('bad.zip'), 'mauvais-mot-de-passe');
    }
}
