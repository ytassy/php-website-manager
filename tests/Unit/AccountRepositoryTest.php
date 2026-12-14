<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Auth\AccountException;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Tests\Support\TempDir;

final class AccountRepositoryTest extends TestCase
{
    private TempDir $temp;
    private AccountRepository $repository;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->repository = new AccountRepository(
            $this->temp->path('users.json'),
            new PasswordHasher(),
            4,
        );
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testCreateFindAndVerify(): void
    {
        $account = $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
        );

        self::assertSame('alice', $account->id);
        self::assertTrue($account->twoFactor);
        self::assertEquals($account, $this->repository->find('alice'));
        self::assertEquals($account, $this->repository->findByIdentifier('ALICE@EXAMPLE.FR'));
        self::assertTrue($this->repository->verifyPassword($account, 'correct horse battery staple'));
        self::assertFalse($this->repository->verifyPassword($account, 'wrong password'));
    }

    public function testDuplicateIdentifierAndEmailAreRejected(): void
    {
        $this->repository->create('alice', 'alice@example.fr', 'Alice', 'correct horse battery staple');

        try {
            $this->repository->create('alice', 'other@example.fr', 'Other', 'correct horse battery staple');
            self::fail('Identifiant dupliqué accepté.');
        } catch (AccountException) {
            self::assertTrue(true);
        }

        $this->expectException(AccountException::class);
        $this->repository->create('other', 'ALICE@example.fr', 'Other', 'correct horse battery staple');
    }

    public function testLastActiveAccountCannotBeDeactivated(): void
    {
        $this->repository->create('alice', 'alice@example.fr', 'Alice', 'correct horse battery staple');

        $this->expectException(AccountException::class);
        $this->repository->update('alice', ['active' => false]);
    }

    public function testDeactivateSecondAccountAndBumpVersion(): void
    {
        $this->repository->create('alice', 'alice@example.fr', 'Alice', 'correct horse battery staple');
        $bob = $this->repository->create('bob', 'bob@example.fr', 'Bob', 'correct horse battery staple');

        $updated = $this->repository->update('bob', ['active' => false]);
        self::assertFalse($updated->active);
        self::assertGreaterThan($bob->authVersion, $updated->authVersion);
        self::assertSame(1, $this->repository->countActive());
    }

    public function testPasswordChangeBumpsVersionAndMarksTemporary(): void
    {
        $account = $this->repository->create('alice', 'alice@example.fr', 'Alice', 'correct horse battery staple');

        $updated = $this->repository->setPassword('alice', 'another strong password', true);
        self::assertSame($account->authVersion + 1, $updated->authVersion);
        self::assertTrue($updated->mustChangePassword);
        self::assertTrue($this->repository->verifyPassword($updated, 'another strong password'));
    }

    public function testUnderscoreIsAllowedInIdentifier(): void
    {
        $account = $this->repository->create(
            'alice_admin',
            'alice.admin@example.fr',
            'Alice Admin',
            'correct horse battery staple',
        );

        self::assertSame('alice_admin', $account->id);
        self::assertEquals($account, $this->repository->find('alice_admin'));
    }

    public function testInvalidIdentifierIsRejected(): void
    {
        $this->expectException(AccountException::class);
        $this->repository->create('Alice!', 'alice@example.fr', 'Alice', 'correct horse battery staple');
    }
}
