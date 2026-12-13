<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Auth\AccountException;
use WebsiteManager\Auth\PasswordHasher;

final class PasswordHasherTest extends TestCase
{
    public function testHashAndVerify(): void
    {
        $hasher = new PasswordHasher();
        $hash = $hasher->hash('correct horse battery staple');

        self::assertTrue($hasher->verify('correct horse battery staple', $hash));
        self::assertFalse($hasher->verify('wrong', $hash));
        self::assertFalse($hasher->needsRehash($hash));
    }

    public function testPolicyRejectsShortAndCommonPasswords(): void
    {
        $hasher = new PasswordHasher();

        $this->expectException(AccountException::class);
        $hasher->assertPolicy('trop court', 'alice', 'alice@example.fr');
    }

    public function testPolicyRejectsIdentifierAndWeakPassword(): void
    {
        $hasher = new PasswordHasher();

        try {
            $hasher->assertPolicy('alicealicealice', 'alicealicealice', 'alice@example.fr');
            self::fail('Mot de passe égal à l’identifiant accepté.');
        } catch (AccountException) {
            self::assertTrue(true);
        }

        $this->expectException(AccountException::class);
        $hasher->assertPolicy('azerty123456', 'alice', 'alice@example.fr');
    }
}
