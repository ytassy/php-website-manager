<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Auth\Account;
use WebsiteManager\Auth\AccountException;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Tests\Support\TempDir;

final class AccountMfaTest extends TestCase
{
    private TempDir $temp;
    private AccountRepository $repository;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->repository = new AccountRepository($this->temp->path('users.json'), new PasswordHasher(), 4);
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testTelegramAccountHidesChatIdFromSanitizedData(): void
    {
        $account = $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_TELEGRAM_NUMBER,
            '-1001234567890',
            'alice_tg',
        );

        $sanitized = $account->sanitized();
        self::assertSame(Account::MFA_TELEGRAM_NUMBER, $sanitized['mfa_method']);
        self::assertTrue($sanitized['telegram_linked']);
        self::assertSame('alice_tg', $sanitized['telegram_username']);
        self::assertArrayNotHasKey('telegram_chat_id', $sanitized);
        self::assertSame('••••7890', $sanitized['telegram_link_hint']);
    }

    public function testTelegramMethodRequiresAValidChatId(): void
    {
        $this->expectException(AccountException::class);
        $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_TELEGRAM_CODE,
        );
    }

    public function testTelegramMethodRequiresChatEvenWhenTwoFactorIsDisabled(): void
    {
        $this->expectException(AccountException::class);
        $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            false,
            Account::MFA_TELEGRAM_CODE,
        );
    }

    public function testUpdateCannotStoreTelegramMethodWithoutChat(): void
    {
        $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            false,
        );

        $this->expectException(AccountException::class);
        $this->repository->update('alice', [
            'mfa_method' => Account::MFA_TELEGRAM_CODE,
        ]);
    }

    public function testInvalidChatIdIsRejected(): void
    {
        $this->expectException(AccountException::class);
        $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_TELEGRAM_CODE,
            'not-a-chat',
        );
    }

    public function testLinkTelegramIsAtomicAndRefusesASecondChat(): void
    {
        $account = $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_EMAIL,
        );

        $linked = $this->repository->linkTelegram('alice', '123456789', 'alice_tg', $account->authVersion);
        self::assertSame('123456789', $linked->telegramChatId);
        self::assertSame('alice_tg', $linked->telegramUsername);
        self::assertSame($account->authVersion, $linked->authVersion);

        $this->expectException(AccountException::class);
        $this->repository->linkTelegram('alice', '987654321', 'other_tg', $account->authVersion);
    }

    public function testLinkTelegramRejectsAStaleAuthVersion(): void
    {
        $account = $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_EMAIL,
        );
        $this->repository->setPassword('alice', 'another strong password', false);

        $this->expectException(AccountException::class);
        $this->repository->linkTelegram('alice', '123456789', 'alice_tg', $account->authVersion);
    }

    public function testChangingMethodBumpsAuthVersionButLinkingChatDoesNot(): void
    {
        $account = $this->repository->create(
            'alice',
            'alice@example.fr',
            'Alice',
            'correct horse battery staple',
            true,
            Account::MFA_EMAIL,
        );

        $linked = $this->repository->update('alice', [
            'telegram_chat_id' => '123456789',
            'telegram_linked_at' => '2026-12-17T10:00:00+00:00',
        ]);
        self::assertSame($account->authVersion, $linked->authVersion);
        self::assertSame('123456789', $linked->telegramChatId);

        $changed = $this->repository->update('alice', [
            'mfa_method' => Account::MFA_TELEGRAM_NUMBER,
        ]);
        self::assertSame($linked->authVersion + 1, $changed->authVersion);
        self::assertSame(Account::MFA_TELEGRAM_NUMBER, $changed->mfaMethod);
    }

    public function testLegacyAccountDefaultsToEmail(): void
    {
        $raw = [
            'schema' => 1,
            'users' => [[
                'id' => 'legacy',
                'email' => 'legacy@example.fr',
                'display_name' => 'Legacy',
                'password_hash' => '$argon2id$v=19$m=65536,t=3,p=1$abc$def',
                'two_factor' => true,
                'active' => true,
                'must_change_password' => false,
                'auth_version' => 1,
                'created_at' => '2026-01-01T00:00:00+00:00',
                'updated_at' => '2026-01-01T00:00:00+00:00',
            ]],
        ];
        file_put_contents($this->temp->path('users.json'), json_encode($raw, JSON_THROW_ON_ERROR));

        $account = $this->repository->find('legacy');
        self::assertNotNull($account);
        self::assertSame(Account::MFA_EMAIL, $account->mfaMethod);
        self::assertNull($account->telegramChatId);
    }

    public function testLegacyInconsistentTelegramRecordStaysReadableAndCanBeRepaired(): void
    {
        $raw = [
            'schema' => 1,
            'users' => [[
                'id' => 'legacy',
                'email' => 'legacy@example.fr',
                'display_name' => 'Legacy',
                'password_hash' => '$argon2id$v=19$m=65536,t=3,p=1$abc$def',
                'two_factor' => false,
                'mfa_method' => Account::MFA_TELEGRAM_CODE,
                'telegram_chat_id' => null,
                'active' => true,
                'must_change_password' => false,
                'auth_version' => 1,
                'created_at' => '2026-01-01T00:00:00+00:00',
                'updated_at' => '2026-01-01T00:00:00+00:00',
            ]],
        ];
        file_put_contents($this->temp->path('users.json'), json_encode($raw, JSON_THROW_ON_ERROR));

        $account = $this->repository->find('legacy');
        self::assertNotNull($account);
        self::assertSame(Account::MFA_TELEGRAM_CODE, $account->mfaMethod);

        $updated = $this->repository->update('legacy', ['display_name' => 'Legacy repaired']);
        self::assertSame('Legacy repaired', $updated->displayName);

        $fixed = $this->repository->update('legacy', ['mfa_method' => Account::MFA_EMAIL]);
        self::assertSame(Account::MFA_EMAIL, $fixed->mfaMethod);
    }
}
