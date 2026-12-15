<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Http\HttpException;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Version;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\TempDir;
use WebsiteManager\Updates\UpdateChecker;
use WebsiteManager\Updates\UpdateService;

final class UpdateServiceTest extends TestCase
{
    private const ID = '0123456789abcdef';

    private TempDir $temp;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        mkdir($this->temp->path('public'), 0755, true);
        mkdir($this->temp->path('var'), 0700, true);
        mkdir($this->temp->path('config'), 0700, true);
        mkdir($this->temp->path('app'), 0755, true);
        mkdir($this->temp->path('vendor'), 0755, true);
        mkdir($this->temp->path('updater'), 0755, true);
        file_put_contents($this->temp->path('updater/index.php'), '<?php');
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    private function service(): UpdateService
    {
        return new UpdateService(
            ConfigurationFixture::make($this->temp->path()),
            new Logger($this->temp->path('var/logs'), 'error', 'test'),
        );
    }

    /** @param array<string, mixed> $overrides */
    private function createPrepared(array $overrides = []): void
    {
        $folder = $this->temp->path('public/updater_' . self::ID);
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/index.php', '<?php');
        mkdir($this->temp->path('var/updates/' . self::ID), 0700, true);

        $state = [
            'id' => self::ID,
            'status' => 'prepared',
            'step' => 1,
            'created_at' => gmdate('c'),
            'updated_at' => gmdate('c'),
            'current' => Version::CURRENT,
            'repository' => 'https://github.com/ytassy/php-website-manager',
            'release' => [
                'version' => '0.9.8',
                'tag' => 'v0.9.8',
                'html_url' => 'https://github.com/ytassy/php-website-manager/releases/tag/v0.9.8',
                'published_at' => null,
                'source' => 'github-api',
                'asset' => [
                    'name' => 'php-website-manager-0.9.8.zip',
                    'url' => 'https://github.com/ytassy/php-website-manager/releases/download/v0.9.8/php-website-manager-0.9.8.zip',
                    'size' => 123,
                    'sha256' => str_repeat('a', 64),
                ],
            ],
            'warnings' => [],
            'log' => [],
        ];
        $state = array_replace_recursive($state, $overrides);
        file_put_contents(
            $this->temp->path('var/updates/' . self::ID . '/state.json'),
            json_encode($state, JSON_THROW_ON_ERROR),
        );
    }

    public function testLeftoversExposePreparedUpdate(): void
    {
        $this->createPrepared();

        $leftovers = $this->service()->leftovers();

        self::assertCount(1, $leftovers);
        self::assertSame(self::ID, $leftovers[0]['id']);
        self::assertSame('prepared', $leftovers[0]['status']);
        self::assertTrue($leftovers[0]['active']);
        self::assertSame('0.9.8', $leftovers[0]['version']);
        self::assertSame(str_repeat('a', 64), $leftovers[0]['sha256']);
        self::assertSame('/updater_' . self::ID . '/index.php', $leftovers[0]['url']);
    }

    public function testOrphanFolderIsDetected(): void
    {
        mkdir($this->temp->path('public/updater_' . self::ID), 0755, true);

        $leftovers = $this->service()->leftovers();

        self::assertCount(1, $leftovers);
        self::assertSame('orphan', $leftovers[0]['status']);
        self::assertFalse($leftovers[0]['active']);
    }

    public function testActiveUpdateCannotBeCleanedWithoutForce(): void
    {
        $this->createPrepared();
        $service = $this->service();

        try {
            $service->cleanup(self::ID);
            self::fail('Le nettoyage d’une mise à jour active aurait dû échouer.');
        } catch (HttpException $error) {
            self::assertSame(409, $error->status);
        }
        self::assertDirectoryExists($this->temp->path('public/updater_' . self::ID));
    }

    public function testCleanupWithForceRemovesFolderAndState(): void
    {
        $this->createPrepared();
        $service = $this->service();

        $result = $service->cleanup(self::ID, true);

        self::assertTrue($result['deleted']);
        self::assertDirectoryDoesNotExist($this->temp->path('public/updater_' . self::ID));
        self::assertDirectoryDoesNotExist($this->temp->path('var/updates/' . self::ID));
    }

    public function testCleanupRejectsInvalidIdentifier(): void
    {
        try {
            $this->service()->cleanup('../../etc');
            self::fail('Un identifiant invalide aurait dû être refusé.');
        } catch (HttpException $error) {
            self::assertSame(400, $error->status);
        }
    }

    public function testCleanupRejectsUnknownUpdate(): void
    {
        try {
            $this->service()->cleanup(self::ID);
            self::fail('Une mise à jour inconnue aurait dû être refusée.');
        } catch (HttpException $error) {
            self::assertSame(404, $error->status);
        }
    }

    private static function nextVersion(): string
    {
        $parts = explode('.', Version::CURRENT);
        $major = $parts[0] ?? '0';
        $minor = $parts[1] ?? '0';
        $patch = (int) ($parts[2] ?? 0);

        return $major . '.' . $minor . '.' . ($patch + 1);
    }

    public function testPrepareCopiesUpdaterAndWritesState(): void
    {
        $latest = self::nextVersion();
        $config = ConfigurationFixture::make($this->temp->path());
        $logger = new Logger($this->temp->path('var/logs'), 'error', 'test');
        $fetcher = function (string $url, array $headers) use ($latest): array {
            $payload = [
                'tag_name' => 'v' . $latest,
                'draft' => false,
                'prerelease' => false,
                'html_url' => 'https://github.com/ytassy/php-website-manager/releases/tag/v' . $latest,
                'published_at' => '2026-12-15T10:00:00Z',
                'assets' => [[
                    'name' => 'php-website-manager-' . $latest . '.zip',
                    'browser_download_url' => 'https://github.com/ytassy/php-website-manager/releases/download/v' . $latest . '/php-website-manager-' . $latest . '.zip',
                    'size' => 6886968,
                    'digest' => 'sha256:' . str_repeat('a', 64),
                ]],
            ];
            if (str_contains($url, 'api.github.com')) {
                return [
                    'status' => 200,
                    'body' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'headers' => [],
                    'error' => '',
                ];
            }

            return [
                'status' => 200,
                'body' => json_encode(['version' => $latest, 'tag' => 'v' . $latest], JSON_THROW_ON_ERROR),
                'headers' => [],
                'error' => '',
            ];
        };
        $service = new UpdateService(
            $config,
            $logger,
            new UpdateChecker($config, $logger, $fetcher),
        );

        $result = $service->prepare();

        self::assertSame($latest, $result['version']);
        self::assertSame(str_repeat('a', 64), $result['sha256']);
        $id = $result['id'];
        self::assertSame('/updater_' . $id . '/index.php', $result['url']);
        self::assertFileExists($this->temp->path('public/updater_' . $id . '/index.php'));

        $state = json_decode(
            (string) file_get_contents($this->temp->path('var/updates/' . $id . '/state.json')),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('prepared', $state['status']);
        self::assertSame(1, $state['step']);
        self::assertSame($latest, $state['release']['version']);
        self::assertSame(str_repeat('a', 64), $state['release']['asset']['sha256']);
    }

    public function testPreflightRejectsGitCheckout(): void
    {
        mkdir($this->temp->path('.git'), 0755, true);

        $preflight = $this->service()->preflight();

        self::assertFalse($preflight['ok']);
        self::assertStringContainsString('checkout', implode(' ', $preflight['errors']));
    }
}
