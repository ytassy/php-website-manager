<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\S3Storage;

final class S3StorageTest extends TestCase
{
    private const PROBE_SCHEME = 'wms3awstest';

    private string|false $configFile;
    private string|false $credentialsFile;
    private string|false $home;

    protected function setUp(): void
    {
        $this->configFile = getenv('AWS_CONFIG_FILE');
        $this->credentialsFile = getenv('AWS_SHARED_CREDENTIALS_FILE');
        $this->home = getenv('HOME');

        if (in_array(self::PROBE_SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::PROBE_SCHEME);
        }
        self::assertTrue(stream_wrapper_register(self::PROBE_SCHEME, AwsSharedConfigProbe::class));
        AwsSharedConfigProbe::$touched = false;

        putenv('AWS_CONFIG_FILE=' . self::PROBE_SCHEME . '://config');
        putenv('AWS_SHARED_CREDENTIALS_FILE=' . self::PROBE_SCHEME . '://credentials');
        putenv('HOME=' . self::PROBE_SCHEME . '://home');
    }

    protected function tearDown(): void
    {
        stream_wrapper_unregister(self::PROBE_SCHEME);
        $this->restoreEnv('AWS_CONFIG_FILE', $this->configFile);
        $this->restoreEnv('AWS_SHARED_CREDENTIALS_FILE', $this->credentialsFile);
        $this->restoreEnv('HOME', $this->home);
    }

    public function testClientDoesNotReadSharedAwsConfigFiles(): void
    {
        new S3Storage([
            'bucket' => 'backups',
            'endpoint' => 'https://s3.example.test',
            'region' => 'eu-west-1',
            'access_key' => 'AKIATEST',
            'secret_key' => 'secret',
        ]);

        self::assertFalse(AwsSharedConfigProbe::$touched);
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);

            return;
        }
        putenv($name . '=' . $value);
    }
}

/** Détecte toute tentative de lecture des fichiers de configuration AWS. */
final class AwsSharedConfigProbe
{
    public static bool $touched = false;

    /** @var resource|null */
    public $context;

    /** @return array<int|string, int> */
    public function url_stat(string $path, int $flags): array
    {
        self::$touched = true;

        return [
            'dev' => 0, 'ino' => 0, 'mode' => 0100644, 'nlink' => 1,
            'uid' => 0, 'gid' => 0, 'rdev' => 0, 'size' => 0,
            'atime' => 0, 'mtime' => 0, 'ctime' => 0, 'blksize' => 0, 'blocks' => 0,
        ];
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$touched = true;

        return true;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0100644, 'size' => 0];
    }
}
