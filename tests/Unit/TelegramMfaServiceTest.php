<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Auth\Account;
use WebsiteManager\Auth\AccountRepository;
use WebsiteManager\Auth\PasswordHasher;
use WebsiteManager\Auth\Telegram\TelegramChallengeStore;
use WebsiteManager\Auth\Telegram\TelegramMfaService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Paths;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\FakeTelegramTransport;
use WebsiteManager\Tests\Support\TempDir;

final class TelegramMfaServiceTest extends TestCase
{
    private TempDir $temp;
    private Configuration $config;
    private AccountRepository $accounts;
    private TelegramChallengeStore $store;
    private FakeTelegramTransport $transport;
    private TelegramMfaService $service;
    private Account $account;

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
                        'delivery' => 'polling',
                        'timeout' => 5,
                        'link_ttl_minutes' => 10,
                    ],
                ],
            ],
        ]);
        Paths::ensure($this->config->dataDir(), $this->config->archiveDir());
        $logger = new Logger($this->config->dataDir() . '/logs', 'debug', 'test');
        $audit = new AuditLogger($this->config->dataDir() . '/logs', 'test', '203.0.113.1', 'phpunit');
        $this->accounts = new AccountRepository($this->config->usersFile(), new PasswordHasher(), 20);
        $this->account = $this->accounts->create(
            'admin',
            'admin@example.fr',
            'Admin',
            'correct horse battery staple',
            true,
            Account::MFA_TELEGRAM_NUMBER,
            '123456789',
            'admin_tg',
        );
        $this->store = new TelegramChallengeStore($this->config->dataDir());
        $this->transport = new FakeTelegramTransport();
        $this->service = new TelegramMfaService(
            $this->config,
            $this->transport,
            $this->store,
            $this->accounts,
            $audit,
            $logger,
        );
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testStartNumberChallengeSendsChoicesWithoutWritingTheNumberInText(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');

        self::assertMatchesRegularExpression('/\A[0-9]{2}\z/', $challenge['number']);
        $send = $this->transport->last('sendMessage');
        self::assertNotNull($send);
        $payload = $send['payload'];
        self::assertStringContainsString('écran de connexion', (string) $payload['text']);
        self::assertStringNotContainsString('Numéro : ' . $challenge['number'], (string) $payload['text']);

        $keyboard = $payload['reply_markup']['inline_keyboard'];
        self::assertCount(3, $keyboard);
        $numberButtons = array_map(
            static fn (array $button): string => (string) $button['callback_data'],
            array_merge($keyboard[0], $keyboard[1]),
        );
        self::assertCount(5, $numberButtons);
        self::assertContains('n:' . $challenge['id'] . ':' . $challenge['number'], $numberButtons);
        self::assertSame('r:' . $challenge['id'], $keyboard[2][0]['callback_data']);
    }

    public function testCorrectNumberApprovesTheChallenge(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');
        $this->transport->calls = [];

        $this->service->handleUpdate($this->callbackUpdate($challenge['id'], $challenge['number']));

        $record = $this->store->challenge($challenge['id']);
        self::assertNotNull($record);
        self::assertSame('approved', $record['status']);
        self::assertNotNull($this->transport->last('answerCallbackQuery'));
        self::assertNotNull($this->transport->last('editMessageText'));
    }

    public function testWrongNumberImmediatelyRefusesTheChallenge(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');
        $payload = $this->transport->last('sendMessage')['payload'];
        $rows = $payload['reply_markup']['inline_keyboard'];
        $candidates = array_map(
            static fn (array $button): string => (string) $button['callback_data'],
            array_merge($rows[0], $rows[1]),
        );
        $wrong = null;
        foreach ($candidates as $candidate) {
            if (!str_ends_with($candidate, ':' . $challenge['number'])) {
                $wrong = substr($candidate, -2);
                break;
            }
        }
        self::assertNotNull($wrong);

        $this->service->handleUpdate($this->callbackUpdate($challenge['id'], $wrong));
        $record = $this->store->challenge($challenge['id']);
        self::assertNotNull($record);
        self::assertSame('refused', $record['status']);
        self::assertSame(1, $record['attempts']);
    }

    public function testNumberCallbackIsRejectedAfterAccountRevocation(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');
        $this->accounts->setPassword('admin', 'another strong password', false);

        $this->service->handleUpdate($this->callbackUpdate($challenge['id'], $challenge['number']));

        $record = $this->store->challenge($challenge['id']);
        self::assertNotNull($record);
        self::assertSame('expired', $record['status']);
    }

    public function testRefusalButtonRefusesTheChallenge(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');

        $this->service->handleUpdate([
            'update_id' => 3,
            'callback_query' => [
                'id' => 'cb-refuse',
                'data' => 'r:' . $challenge['id'],
                'message' => [
                    'message_id' => 101,
                    'chat' => ['id' => 123456789, 'type' => 'private'],
                ],
            ],
        ]);

        $record = $this->store->challenge($challenge['id']);
        self::assertNotNull($record);
        self::assertSame('refused', $record['status']);
    }

    public function testCallbackFromAnotherChatIsRejected(): void
    {
        $challenge = $this->service->startNumberChallenge($this->account, hash('sha256', 'session'), '203.0.113.10');

        $this->service->handleUpdate([
            'update_id' => 4,
            'callback_query' => [
                'id' => 'cb-other',
                'data' => 'n:' . $challenge['id'] . ':' . $challenge['number'],
                'message' => [
                    'message_id' => 101,
                    'chat' => ['id' => 999999999, 'type' => 'private'],
                ],
            ],
        ]);

        self::assertSame('pending', $this->store->challenge($challenge['id'])['status']);
        $answer = $this->transport->last('answerCallbackQuery');
        self::assertNotNull($answer);
        self::assertTrue((bool) $answer['payload']['show_alert']);
    }

    public function testLinkCodeAssociatesTheChat(): void
    {
        $linker = $this->accounts->create(
            'linker',
            'linker@example.fr',
            'Linker',
            'correct horse battery staple',
            false,
            Account::MFA_EMAIL,
        );
        $link = $this->service->createLink($linker);
        self::assertStringStartsWith('https://t.me/wm_test_bot?start=', (string) $link['url']);

        $this->service->handleUpdate([
            'update_id' => 5,
            'message' => [
                'message_id' => 7,
                'chat' => ['id' => 987654321, 'type' => 'private'],
                'from' => ['id' => 987654321, 'username' => 'victim_tg'],
                'text' => '/start ' . $link['code'],
            ],
        ]);

        $updated = $this->accounts->find('linker');
        self::assertNotNull($updated);
        self::assertSame('987654321', $updated->telegramChatId);
        self::assertSame('victim_tg', $updated->telegramUsername);
        self::assertNull($this->store->consumeLink($link['code']));
    }

    public function testLinkCodeCannotReplaceAConcurrentlyAssociatedChat(): void
    {
        $linker = $this->accounts->create(
            'linker',
            'linker@example.fr',
            'Linker',
            'correct horse battery staple',
            false,
            Account::MFA_EMAIL,
        );
        $link = $this->service->createLink($linker);
        $this->accounts->update('linker', [
            'telegram_chat_id' => '111111111',
            'telegram_username' => 'other_tg',
            'telegram_linked_at' => gmdate('c'),
        ]);

        $this->service->handleUpdate([
            'update_id' => 7,
            'message' => [
                'message_id' => 9,
                'chat' => ['id' => 987654321, 'type' => 'private'],
                'from' => ['id' => 987654321, 'username' => 'victim_tg'],
                'text' => '/start ' . $link['code'],
            ],
        ]);

        $updated = $this->accounts->find('linker');
        self::assertNotNull($updated);
        self::assertSame('111111111', $updated->telegramChatId);
        $message = $this->transport->last('sendMessage');
        self::assertNotNull($message);
        self::assertStringContainsString('déjà associé', (string) $message['payload']['text']);
    }

    public function testLinkCreationIsRejectedWhenChatAlreadyLinked(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->service->createLink($this->account);
    }

    public function testLinkIsRejectedAfterPasswordChange(): void
    {
        $linker = $this->accounts->create(
            'linker',
            'linker@example.fr',
            'Linker',
            'correct horse battery staple',
            false,
            Account::MFA_EMAIL,
        );
        $link = $this->service->createLink($linker);
        $this->accounts->setPassword('linker', 'another strong password', false);

        $this->service->handleUpdate([
            'update_id' => 6,
            'message' => [
                'message_id' => 8,
                'chat' => ['id' => 987654321, 'type' => 'private'],
                'from' => ['id' => 987654321, 'username' => 'victim_tg'],
                'text' => '/start ' . $link['code'],
            ],
        ]);

        $updated = $this->accounts->find('linker');
        self::assertNotNull($updated);
        self::assertNull($updated->telegramChatId);
        $message = $this->transport->last('sendMessage');
        self::assertNotNull($message);
        self::assertStringContainsString('révoqué', (string) $message['payload']['text']);
    }

    public function testParseCallbackData(): void
    {
        $id = str_repeat('a', 32);
        self::assertSame(
            ['action' => 'number', 'id' => $id, 'number' => '42'],
            TelegramMfaService::parseCallbackData('n:' . $id . ':42'),
        );
        self::assertSame(
            ['action' => 'refuse', 'id' => $id],
            TelegramMfaService::parseCallbackData('r:' . $id),
        );
        self::assertNull(TelegramMfaService::parseCallbackData('a:' . $id));
        self::assertNull(TelegramMfaService::parseCallbackData('n:' . $id . ':123'));
    }

    /** @return array<string, mixed> */
    private function callbackUpdate(string $challengeId, string $number): array
    {
        return [
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb-' . $challengeId,
                'data' => 'n:' . $challengeId . ':' . $number,
                'message' => [
                    'message_id' => 101,
                    'chat' => ['id' => 123456789, 'type' => 'private'],
                ],
            ],
        ];
    }
}
