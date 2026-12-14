<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\PasswordHasher;

final class UsersSampleTest extends TestCase
{
    public function testSampleCanBeLoadedAsAnAccount(): void
    {
        $path = dirname(__DIR__, 2) . '/config/users.sample.json';
        $repository = new AccountRepository($path, new PasswordHasher());
        $accounts = $repository->all();

        self::assertCount(1, $accounts);
        self::assertSame('admin', $accounts[0]->id);
        self::assertTrue($accounts[0]->active);
        self::assertFalse($accounts[0]->mustChangePassword);
        self::assertMatchesRegularExpression('/\A\$argon2id\$/', $accounts[0]->passwordHash);
    }
}
