<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\Account;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\AuthService;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Auth\Telegram\TelegramChallengeStore;
use WebsiteManager\Auth\Telegram\TelegramMfaService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Mail\MailerInterface;
use WebsiteManager\Security\Csrf;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Security\SessionManager;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Paths;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\FakeTelegramTransport;
use WebsiteManager\Tests\Support\TempDir;

final class AuthServiceTelegramFlowTest extends TestCase
{
    private TempDir $temp;
    private Configuration $config;
    private AccountRepository $accounts;
    private AuthService $auth;
    private TelegramMfaService $telegram;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->config = ConfigurationFixture::make($this->temp->path(), [
            'security' => [
                'two_factor' => [
                    'telegram' => [
                        'enabled' => true,
                        'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz',
                        'bot_username' => 'wm_test_bot',
                        'delivery' => 'webhook',
                    ],
                ],
            ],
        ]);
        Paths::ensure($this->config->dataDir(), $this->config->archiveDir());
        $logger = new Logger($this->config->dataDir() . '/logs', 'debug', 'test');
        $audit = new AuditLogger($this->config->dataDir() . '/logs', 'test', '203.0.113.1', 'phpunit');
        $hasher = new PasswordHasher();
        $accounts = new AccountRepository($this->config->usersFile(), $hasher, 20);
        $this->accounts = $accounts;
        $accounts->create(
            'admin',
            'admin@example.fr',
            'Admin',
            'correct horse battery staple',
            true,
            Account::MFA_TELEGRAM_NUMBER,
            '123456789',
            'admin_tg',
        );
        $session = new SessionManager($this->config);
        $csrf = new Csrf($session);
        $limiter = new RateLimiter($this->config->dataDir() . '/ratelimit');
        $mailer = new class implements MailerInterface {
            public function send(string $to, string $subject, string $text, ?string $html = null): void
            {
            }
        };
        $transport = new FakeTelegramTransport();
        $this->telegram = new TelegramMfaService(
            $this->config,
            $transport,
            new TelegramChallengeStore($this->config->dataDir()),
            $accounts,
            $audit,
            $logger,
        );
        $this->auth = new AuthService(
            $this->config,
            $accounts,
            $hasher,
            $session,
            $csrf,
            $limiter,
            $mailer,
            $this->telegram,
            $audit,
            $logger,
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $this->temp->remove();
    }

    public function testNumberMatchingCompletesTheLogin(): void
    {
        $login = $this->auth->login('admin', 'correct horse battery staple', '203.0.113.10');

        self::assertTrue($login['two_factor_required']);
        self::assertSame(Account::MFA_TELEGRAM_NUMBER, $login['method']);
        self::assertMatchesRegularExpression('/\A[0-9]{2}\z/', (string) $login['number']);

        $pending = $this->auth->twoFactorStatus();
        self::assertTrue($pending['two_factor_required']);
        self::assertSame($login['number'], $pending['number']);

        $this->telegram->handleUpdate([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb-1',
                'data' => 'n:' . $login['challenge']['id'] . ':' . $login['number'],
                'message' => [
                    'message_id' => 90,
                    'chat' => ['id' => 123456789, 'type' => 'private'],
                ],
            ],
        ]);

        $completed = $this->auth->twoFactorStatus();
        self::assertTrue($completed['authenticated']);
        self::assertSame('admin', $completed['user']['id']);
        self::assertSame(Account::MFA_TELEGRAM_NUMBER, $completed['user']['mfa_method']);
    }

    public function testPasswordResetRevokesThePendingChallenge(): void
    {
        $login = $this->auth->login('admin', 'correct horse battery staple', '203.0.113.10');
        self::assertTrue($login['two_factor_required']);

        $this->accounts->setPassword('admin', 'another strong password', false);

        $status = $this->auth->twoFactorStatus();
        self::assertTrue($status['expired']);
        self::assertFalse($status['authenticated']);
    }
}
