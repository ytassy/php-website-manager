<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupException;
use WebsiteManager\Backup\ZipAesWriter;
use WebsiteManager\Tests\Support\TempDir;

final class ZipAesWriterTest extends TestCase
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
        self::assertTrue($zip->addFromString('a.txt', str_repeat('bonjour ', 500)));
        self::assertTrue($zip->addFromString('b.bin', random_bytes(200000)));
        self::assertTrue($zip->close());
        return $path;
    }

    public function testChunkedWritingIsResumableAndReadableByLibzip(): void
    {
        $inner = $this->innerZip();
        $outer = $this->temp->path('outer.zip');
        $state = ZipAesWriter::initialState($inner, 'mot-de-passe-de-test');

        $guard = 0;
        do {
            $writer = new ZipAesWriter($inner, $outer, 'mot-de-passe-de-test', $state);
            $writer->advance(7000, null);
            $state = $writer->state();
            ++$guard;
        } while (!$writer->done() && $guard < 500);

        self::assertTrue($writer->done(), 'Le chiffrement doit pouvoir être repris entre chaque étape.');
        self::assertLessThan(500, $guard);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($outer));
        try {
            self::assertSame(1, $zip->numFiles);
            self::assertTrue($zip->setPassword('mot-de-passe-de-test'));
            $payload = $zip->getFromName('archive.zip');
            self::assertIsString($payload);
            self::assertSame(file_get_contents($inner), $payload);
        } finally {
            $zip->close();
        }
    }

    public function testChangedInnerArchiveIsRejectedOnResume(): void
    {
        $inner = $this->innerZip();
        $state = ZipAesWriter::initialState($inner, 'mot-de-passe-de-test');
        file_put_contents($inner, 'modifié', FILE_APPEND);

        $this->expectException(BackupException::class);
        new ZipAesWriter($inner, $this->temp->path('outer.zip'), 'mot-de-passe-de-test', $state);
    }

    public function testWritingCanBeResumedAfterAnEmptyStep(): void
    {
        $inner = $this->innerZip();
        $outer = $this->temp->path('outer-empty-step.zip');
        $state = ZipAesWriter::initialState($inner, 'mot-de-passe-de-test');

        $writer = new ZipAesWriter($inner, $outer, 'mot-de-passe-de-test', $state);
        self::assertFalse($writer->advance(0, microtime(true) - 1));
        $state = $writer->state();

        $writer = new ZipAesWriter($inner, $outer, 'mot-de-passe-de-test', $state);
        self::assertTrue($writer->advance(PHP_INT_MAX, null));
    }
}
