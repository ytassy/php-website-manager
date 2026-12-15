<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Version;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\TempDir;
use WebsiteManager\Updates\UpdateChecker;

final class UpdateCheckerTest extends TestCase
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

    private static function nextVersion(): string
    {
        $parts = explode('.', Version::CURRENT);
        $major = $parts[0] ?? '0';
        $minor = $parts[1] ?? '0';
        $patch = (int) ($parts[2] ?? 0);

        return $major . '.' . $minor . '.' . ($patch + 1);
    }

    /** @param callable(string, list<string>): array{status:int, body:string, headers:array<string,string>, error:string} $fetcher */
    private function checker(callable $fetcher): UpdateChecker
    {
        $config = ConfigurationFixture::make($this->temp->path());
        $logger = new Logger($this->temp->path('var/logs'), 'error', 'test');

        return new UpdateChecker($config, $logger, $fetcher);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array{status:int, body:string, headers:array<string,string>, error:string}
     */
    private function response(int $status, array $payload = [], array $headers = []): array
    {
        return [
            'status' => $status,
            'body' => json_encode($payload, JSON_THROW_ON_ERROR),
            'headers' => $headers,
            'error' => '',
        ];
    }

    /** @return array{status:int, body:string, headers:array<string,string>, error:string} */
    private function textResponse(int $status, string $body): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => [], 'error' => ''];
    }

    /** @return array<string, mixed> */
    private function releasePayload(): array
    {
        $version = self::nextVersion();
        $tag = 'v' . $version;

        return [
            'tag_name' => $tag,
            'draft' => false,
            'prerelease' => false,
            'html_url' => 'https://github.com/ytassy/php-website-manager/releases/tag/' . $tag,
            'published_at' => '2026-12-15T10:00:00Z',
            'assets' => [[
                'name' => 'php-website-manager-' . $version . '.zip',
                'browser_download_url' => 'https://github.com/ytassy/php-website-manager/releases/download/'
                    . $tag . '/php-website-manager-' . $version . '.zip',
                'size' => 6886968,
                'digest' => 'sha256:' . str_repeat('a', 64),
            ]],
        ];
    }

    public function testCheckUsesVersionFileWithoutCallingApi(): void
    {
        $latest = self::nextVersion();
        $calls = [];
        $fetcher = function (string $url, array $headers) use (&$calls, $latest): array {
            $calls[] = $url;

            return $this->response(200, ['version' => $latest, 'tag' => 'v' . $latest], ['etag' => '"v1"']);
        };

        $status = $this->checker($fetcher)->status(true);

        self::assertSame(Version::CURRENT, $status['current']);
        self::assertSame($latest, $status['latest']);
        self::assertTrue($status['available']);
        self::assertSame('version.json', $status['source']);
        self::assertSame(
            'https://github.com/ytassy/php-website-manager/releases/tag/v' . $latest,
            $status['html_url'],
        );
        self::assertNull($status['sha256']);
        self::assertCount(1, $calls);
        self::assertStringContainsString('raw.githubusercontent.com', $calls[0]);
        self::assertStringNotContainsString('api.github.com', $calls[0]);
    }

    public function testCachedCheckDoesNotCallNetwork(): void
    {
        $latest = self::nextVersion();
        $calls = 0;
        $fetcher = function (string $url, array $headers) use (&$calls, $latest): array {
            $calls++;

            return $this->response(200, ['version' => $latest, 'tag' => 'v' . $latest]);
        };

        $checker = $this->checker($fetcher);
        $checker->status(true);
        $status = $checker->status(false);

        self::assertSame($latest, $status['latest']);
        self::assertSame(1, $calls);
    }

    public function testVersionFileFailureFallsBackToApi(): void
    {
        $latest = self::nextVersion();
        $calls = [];
        $fetcher = function (string $url, array $headers) use (&$calls): array {
            $calls[] = $url;
            if (str_contains($url, 'raw.githubusercontent.com')) {
                return $this->response(404, ['message' => 'Not Found']);
            }
            if (str_contains($url, 'api.github.com')) {
                return $this->response(200, $this->releasePayload());
            }

            return $this->response(500);
        };

        $status = $this->checker($fetcher)->status(true);

        self::assertSame($latest, $status['latest']);
        self::assertTrue($status['available']);
        self::assertSame('github-api', $status['source']);
        self::assertSame(str_repeat('a', 64), $status['sha256']);
        self::assertNotNull($status['error']);
        self::assertCount(2, $calls);
    }

    public function testStaleCacheIsUsedWhenVersionFileFails(): void
    {
        $latest = self::nextVersion();
        $calls = 0;
        $fail = false;
        $fetcher = function (string $url, array $headers) use (&$calls, &$fail, $latest): array {
            $calls++;
            if ($fail) {
                return $this->response(500);
            }

            return $this->response(200, ['version' => $latest, 'tag' => 'v' . $latest]);
        };

        $checker = $this->checker($fetcher);
        $checker->status(true);
        $fail = true;
        $status = $checker->status(true);

        self::assertTrue($status['stale']);
        self::assertSame($latest, $status['latest']);
        self::assertNotNull($status['error']);
        self::assertSame(2, $calls);
    }

    public function testReleaseUsesApiAssetAndDigest(): void
    {
        $latest = self::nextVersion();
        $fetcher = function (string $url, array $headers): array {
            if (str_contains($url, 'api.github.com')) {
                return $this->response(200, $this->releasePayload());
            }

            return $this->response(404);
        };

        $release = $this->checker($fetcher)->release($latest, 'v' . $latest);

        self::assertSame($latest, $release['version']);
        self::assertSame('github-api', $release['source']);
        self::assertSame(str_repeat('a', 64), $release['asset']['sha256']);
        self::assertSame(6886968, $release['asset']['size']);
    }

    public function testReleaseFallsBackToShaAssetWhenApiIsLimited(): void
    {
        $latest = self::nextVersion();
        $fetcher = function (string $url, array $headers) use ($latest): array {
            if (str_contains($url, 'api.github.com')) {
                return $this->response(403, ['message' => 'API rate limit exceeded'], [
                    'x-ratelimit-reset' => '1797326064',
                ]);
            }
            if (str_ends_with($url, '.sha256')) {
                return $this->textResponse(
                    200,
                    str_repeat('b', 64) . '  build/php-website-manager-' . $latest . ".zip\n",
                );
            }

            return $this->response(404);
        };

        $release = $this->checker($fetcher)->release($latest, 'v' . $latest);

        self::assertSame($latest, $release['version']);
        self::assertSame('asset', $release['source']);
        self::assertSame(str_repeat('b', 64), $release['asset']['sha256']);
        self::assertSame(0, $release['asset']['size']);
        self::assertSame(
            'https://github.com/ytassy/php-website-manager/releases/download/v' . $latest
                . '/php-website-manager-' . $latest . '.zip',
            $release['asset']['url'],
        );
    }

    public function testNormalizeVersion(): void
    {
        self::assertSame('0.9.8', UpdateChecker::normalizeVersion('v0.9.8'));
        self::assertSame('0.9.8', UpdateChecker::normalizeVersion('0.9.8'));
        self::assertSame('1.0.0-rc.1', UpdateChecker::normalizeVersion('V1.0.0-rc.1'));
        self::assertNull(UpdateChecker::normalizeVersion('dev'));
        self::assertNull(UpdateChecker::normalizeVersion('v1.0'));
    }
}
