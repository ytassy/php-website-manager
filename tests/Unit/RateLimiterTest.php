<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Tests\Support\TempDir;

final class RateLimiterTest extends TestCase
{
    private TempDir $temp;
    private RateLimiter $limiter;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->limiter = new RateLimiter($this->temp->path());
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testLimitAndClear(): void
    {
        $first = $this->limiter->consume('login:127.0.0.1:alice', 2, 60);
        $second = $this->limiter->consume('login:127.0.0.1:alice', 2, 60);
        $third = $this->limiter->consume('login:127.0.0.1:alice', 2, 60);

        self::assertTrue($first->allowed);
        self::assertSame(1, $first->remaining);
        self::assertTrue($second->allowed);
        self::assertSame(0, $second->remaining);
        self::assertFalse($third->allowed);
        self::assertGreaterThan(0, $third->retryAfter);

        $this->limiter->clear('login:127.0.0.1:alice');
        self::assertTrue($this->limiter->consume('login:127.0.0.1:alice', 2, 60)->allowed);
    }

    public function testKeysAreSeparate(): void
    {
        $this->limiter->consume('a', 1, 60);
        self::assertFalse($this->limiter->consume('a', 1, 60)->allowed);
        self::assertTrue($this->limiter->consume('b', 1, 60)->allowed);
    }
}
