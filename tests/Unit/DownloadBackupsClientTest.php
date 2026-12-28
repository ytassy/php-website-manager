<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use WebsiteManager\Tests\Support\TempDir;

final class DownloadBackupsClientTest extends TestCase
{
    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        require_once dirname(__DIR__, 2) . '/tools/download_backups/lib.php';
        require_once dirname(__DIR__, 2) . '/tools/download_backups/lib_store.php';
        require_once dirname(__DIR__, 2) . '/tools/download_backups/lib_notify.php';
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function makeArchive(string $directory, string $group, int $daysAgo, string $content): string
    {
        $name = $group . '_' . gmdate('Y-m-d', time() - $daysAgo * 86400) . '__02-00-00.zip';
        $path = $directory . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $content);
        file_put_contents($path . '.meta.json', json_encode([
            'format' => 'wm-backup-meta',
            'format_version' => 1,
            'archive' => $name,
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'group' => $group,
            'encrypted' => true,
            'created_at' => gmdate('c', time() - $daysAgo * 86400),
        ], JSON_THROW_ON_ERROR));
        return $name;
    }

    public function testArchiveNameParsing(): void
    {
        self::assertSame(
            ['group' => 'site-test', 'date' => '2026-12-28', 'time' => '02-00-00'],
            wm_archive_parts('site-test_2026-12-28__02-00-00.zip'),
        );
        self::assertSame(
            ['group' => 'site_test', 'date' => '2026-12-28', 'time' => '02-00-00'],
            wm_archive_parts('site_test_2026-12-28__02-00-00-abcd.zip'),
        );
        self::assertNull(wm_archive_parts('../site-test_2026-12-28__02-00-00.zip'));
        self::assertNull(wm_archive_parts('site-test_2026-12-28__02-00-00.tar'));
    }

    public function testLocalNamesAreGroupedByArchiveName(): void
    {
        $directory = $this->temp->path('local');
        mkdir($directory, 0700, true);
        $first = $this->makeArchive($directory, 'site-a', 1, 'a');
        $second = $this->makeArchive($directory, 'site-b', 2, 'b');
        file_put_contents($directory . '/autre.zip', 'ignoré');

        $names = wm_store_local_names($directory);

        self::assertSame([$first], $names['site-a']);
        self::assertSame([$second], $names['site-b']);
        self::assertArrayNotHasKey('autre', $names);
    }

    public function testPruneDeletesArchivesOutsideRetainedSet(): void
    {
        $directory = $this->temp->path('prune');
        mkdir($directory, 0700, true);
        $newest = $this->makeArchive($directory, 'site-test', 0, 'newest');
        $older = $this->makeArchive($directory, 'site-test', 1, 'older');
        $oldest = $this->makeArchive($directory, 'site-test', 20, 'oldest');
        $config = ['destination' => $directory, 'groups' => ['*'], 'min_age_days' => 0];
        $retained = ['site-test' => [$newest => true, $older => true]];

        $removed = wm_store_prune($config, false, $retained);

        self::assertSame([$oldest], $removed);
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $newest);
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $newest . '.meta.json');
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $older);
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . $oldest);
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . $oldest . '.meta.json');
    }

    public function testPruneHonoursMinimumAge(): void
    {
        $directory = $this->temp->path('prune-age');
        mkdir($directory, 0700, true);
        $newest = $this->makeArchive($directory, 'site-test', 0, 'newest');
        $older = $this->makeArchive($directory, 'site-test', 1, 'older');
        $oldest = $this->makeArchive($directory, 'site-test', 20, 'oldest');
        $retained = ['site-test' => [$newest => true, $older => true]];

        $config = ['destination' => $directory, 'groups' => ['*'], 'min_age_days' => 30];
        self::assertSame([], wm_store_prune($config, false, $retained));
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $oldest);

        $config['min_age_days'] = 7;
        self::assertSame([$oldest], wm_store_prune($config, false, $retained));
    }

    public function testPruneLeavesUnknownFilesAndIncompleteSidecars(): void
    {
        $directory = $this->temp->path('prune-unknown');
        mkdir($directory, 0700, true);
        file_put_contents($directory . '/inconnu.zip', 'x');
        $name = $this->makeArchive($directory, 'site-test', 20, 'old');
        unlink($directory . DIRECTORY_SEPARATOR . $name . '.meta.json');

        $removed = wm_store_prune(
            ['destination' => $directory, 'groups' => ['*'], 'min_age_days' => 0],
            false,
            [],
        );

        self::assertSame([], $removed);
        self::assertFileExists($directory . '/inconnu.zip');
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $name);
    }

    public function testNotificationConfigAndChannels(): void
    {
        $defaults = wm_conf_notifications(null);
        self::assertFalse(wm_notify_is_configured(['notifications' => $defaults]));
        self::assertSame([], wm_notify_send(['notifications' => $defaults], false, 'test'));

        $notifications = wm_conf_notifications([
            'telegram' => [
                'enabled' => true,
                'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz',
                'chat_id' => '-1001',
                'error_bot_token' => '987654:zyxwvutsrqponmlkjihgfedcba',
                'error_chat_id' => '-1002',
            ],
            'discord' => [
                'enabled' => true,
                'webhook_url' => 'https://discord.example/hook',
                'username' => 'NAS',
            ],
        ]);

        self::assertTrue(wm_notify_is_configured(['notifications' => $notifications]));
        self::assertSame(
            ['token' => '987654:zyxwvutsrqponmlkjihgfedcba', 'chat_id' => '-1002'],
            wm_notify_telegram_target($notifications['telegram'], true),
        );
        self::assertSame(
            ['token' => '123456:abcdefghijklmnopqrstuvwxyz', 'chat_id' => '-1001'],
            wm_notify_telegram_target($notifications['telegram'], false),
        );
        self::assertSame('NAS', $notifications['discord']['username']);
    }

    public function testNotificationConfigRejectsEnabledTelegramWithoutCredentials(): void
    {
        $this->expectException(RuntimeException::class);
        wm_conf_notifications(['telegram' => ['enabled' => true]]);
    }

    public function testEnabledChannelRequiresHttpsWebhook(): void
    {
        $this->expectException(RuntimeException::class);
        wm_conf_notifications([
            'discord' => ['enabled' => true, 'webhook_url' => 'http://example.test/hook'],
        ]);
    }

    public function testNotificationMessages(): void
    {
        $success = wm_notify_success_message('/data/backups', [
            'downloaded' => 2,
            'sidecars' => 3,
            'up_to_date' => 4,
            'skipped' => 5,
            'removed' => 6,
        ]);
        self::assertStringContainsString('Téléchargement des sauvegardes terminé — /data/backups', $success);
        self::assertStringContainsString('Archives téléchargées : 2', $success);
        self::assertStringContainsString('Métadonnées téléchargées : 3', $success);
        self::assertStringContainsString('Archives supprimées localement : 6', $success);

        $failure = wm_notify_failure_message('/data/backups', "Erreur\nsur deux lignes");
        self::assertStringContainsString('Téléchargement des sauvegardes en échec', $failure);
        self::assertStringContainsString('Erreur : Erreur sur deux lignes', $failure);
    }

    public function testCleanupRemovesOnlyOwnTemporaryFiles(): void
    {
        $directory = $this->temp->path('cleanup');
        mkdir($directory, 0700, true);
        $archiveTemp = 'site-test_2026-12-28__02-00-00.zip.part.1234.abcd1234';
        $sidecarTemp = 'site-test_2026-12-28__02-00-00.zip.meta.json.part.1234.deadbeef';
        $unrelated = 'site-test_2026-12-28__02-00-00.zip.part';
        foreach ([$archiveTemp, $sidecarTemp, $unrelated] as $name) {
            file_put_contents($directory . DIRECTORY_SEPARATOR . $name, 'x');
        }

        $removed = wm_store_cleanup_temporary($directory);
        sort($removed);
        $expected = [$archiveTemp, $sidecarTemp];
        sort($expected);

        self::assertSame($expected, $removed);
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . $archiveTemp);
        self::assertFileDoesNotExist($directory . DIRECTORY_SEPARATOR . $sidecarTemp);
        self::assertFileExists($directory . DIRECTORY_SEPARATOR . $unrelated);
        self::assertSame([], wm_store_cleanup_temporary($directory));
    }
}
