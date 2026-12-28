<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\BackupDownloadService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\TempDir;

final class BackupDownloadServiceTest extends TestCase
{
    private TempDir $temp;
    private string $archiveDir;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->archiveDir = $this->temp->path('backups');
        mkdir($this->archiveDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    /**
     * @param list<array{id:string, hash:string, groups:list<string>, enabled:bool}> $tokens
     */
    private function service(array $tokens): BackupDownloadService
    {
        $values = ConfigurationFixture::values($this->temp->path());
        $values['app']['archive_dir'] = $this->archiveDir;
        $values['security']['backup_download_tokens'] = $tokens;

        return new BackupDownloadService(Configuration::fromArray($values, $this->temp->path()));
    }

    private function archive(string $name, ?string $group, string $content = 'zip-content'): string
    {
        $path = $this->archiveDir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $content);
        if ($group !== null) {
            file_put_contents($path . '.meta.json', json_encode([
                'format' => 'wm-backup-meta',
                'format_version' => 1,
                'archive' => $name,
                'sha256' => hash('sha256', $content),
                'size' => strlen($content),
                'group' => $group,
                'encrypted' => true,
                'created_at' => '2026-12-28T02:00:00Z',
            ], JSON_THROW_ON_ERROR));
        }
        return $path;
    }

    /** @return array{id:string, hash:string, groups:list<string>, enabled:bool} */
    private function token(string $id, string $raw, array $groups = ['*'], bool $enabled = true): array
    {
        return [
            'id' => $id,
            'hash' => hash('sha256', $raw),
            'groups' => $groups,
            'enabled' => $enabled,
        ];
    }

    public function testDisabledWithoutEnabledToken(): void
    {
        $service = $this->service([]);

        self::assertFalse($service->isEnabled());
        self::assertNull($service->authenticate('un-jeton'));
    }

    public function testAuthenticateReturnsOnlyEnabledTokenScope(): void
    {
        $raw = str_repeat('a', 64);
        $service = $this->service([
            $this->token('nas', $raw, ['site-a']),
            $this->token('disabled', $raw, ['*'], false),
        ]);

        self::assertTrue($service->isEnabled());
        self::assertSame(['id' => 'nas', 'groups' => ['site-a']], $service->authenticate($raw));
        self::assertNull($service->authenticate('mauvais-jeton'));
    }

    public function testListingIsScopedAndExposesMetadata(): void
    {
        $this->archive('site-a_2026-12-28__02-00-00.zip', 'site-a');
        $this->archive('site-b_2026-12-28__03-00-00.zip', 'site-b');
        $this->archive('orphan_2026-12-28__04-00-00.zip', null);
        $service = $this->service([
            $this->token('site-a', 'raw-a', ['site-a']),
            $this->token('all', 'raw-all', ['*']),
        ]);

        $scoped = $service->listArchives(['id' => 'site-a', 'groups' => ['site-a']]);
        self::assertSame(['site-a_2026-12-28__02-00-00.zip'], array_column($scoped, 'name'));
        self::assertSame('site-a', $scoped[0]['group']);
        self::assertSame(hash('sha256', 'zip-content'), $scoped[0]['sha256']);
        self::assertTrue($scoped[0]['encrypted']);
        self::assertTrue($scoped[0]['has_sidecar']);

        $all = $service->listArchives(['id' => 'all', 'groups' => ['*']]);
        self::assertSame([
            'site-b_2026-12-28__03-00-00.zip',
            'site-a_2026-12-28__02-00-00.zip',
            'orphan_2026-12-28__04-00-00.zip',
        ], array_column($all, 'name'));
        self::assertNull($all[2]['group']);
        self::assertFalse($all[2]['has_sidecar']);
    }

    public function testFindArchiveChecksNameScopeAndSymlinks(): void
    {
        $path = $this->archive('site-a_2026-12-28__02-00-00.zip', 'site-a');
        $this->archive('site-b_2026-12-28__03-00-00.zip', 'site-b');
        $this->archive('orphan_2026-12-28__04-00-00.zip', null);
        $service = $this->service([$this->token('site-a', 'raw-a', ['site-a'])]);
        $token = ['id' => 'site-a', 'groups' => ['site-a']];

        $found = $service->findArchive('site-a_2026-12-28__02-00-00.zip', $token);
        self::assertIsArray($found);
        self::assertSame($path, $found['path']);
        self::assertSame($path . '.meta.json', $found['sidecar_path']);
        self::assertTrue($found['has_sidecar']);

        self::assertNull($service->findArchive('site-b_2026-12-28__03-00-00.zip', $token));
        self::assertNull($service->findArchive('orphan_2026-12-28__04-00-00.zip', $token));
        self::assertNull($service->findArchive('../site-a_2026-12-28__02-00-00.zip', $token));
        self::assertNull($service->findArchive('site-a_2026-12-28__00-00-00.zip', $token));

        $link = $this->archiveDir . DIRECTORY_SEPARATOR . 'site-a_2026-12-28__05-00-00.zip';
        symlink($path, $link);
        self::assertNull($service->findArchive('site-a_2026-12-28__05-00-00.zip', $token));
    }
}
