<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Auth\Telegram\TelegramChallengeStore;
use WebsiteManager\Tests\Support\TempDir;

final class TelegramChallengeStoreTest extends TestCase
{
    private TempDir $temp;
    private TelegramChallengeStore $store;

    protected function setUp(): void
    {
        $this->temp = new TempDir();
        $this->store = new TelegramChallengeStore($this->temp->path('var'));
    }

    protected function tearDown(): void
    {
        $this->temp->remove();
    }

    public function testChallengeLifecycleWithNumberMatching(): void
    {
        $challenge = $this->store->createChallenge(
            'admin',
            '123456789',
            hash('sha256', 'session'),
            '203.0.113.10',
            600,
            1,
            hash('sha256', '42'),
            ['42', '17', '88'],
        );

        self::assertSame('pending', $challenge['status']);
        self::assertSame(['42', '17', '88'], $challenge['choices']);
        self::assertSame(0, $challenge['attempts']);

        $attempt = $this->store->recordAttempt((string) $challenge['id']);
        self::assertSame(1, $attempt['attempts']);
        self::assertSame('pending', $attempt['status']);

        $decided = $this->store->decide((string) $challenge['id'], 'approved');
        self::assertSame('approved', $decided['status']);
        self::assertIsInt($decided['decided_at']);

        self::assertFalse($this->store->consume(
            (string) $challenge['id'],
            hash('sha256', 'other-session'),
            'admin',
        ));
        self::assertTrue($this->store->consume(
            (string) $challenge['id'],
            hash('sha256', 'session'),
            'admin',
        ));
        self::assertFalse($this->store->consume(
            (string) $challenge['id'],
            hash('sha256', 'session'),
            'admin',
        ));
    }

    public function testDecideNumberAllowsOnlyOneDecision(): void
    {
        $challenge = $this->store->createChallenge(
            'admin',
            '123456789',
            hash('sha256', 'session'),
            '203.0.113.10',
            600,
            1,
            hash('sha256', '42'),
            ['42', '17', '88'],
        );
        $id = (string) $challenge['id'];

        $first = $this->store->decideNumber($id, hash('sha256', '17'));
        self::assertTrue($first['decided']);
        self::assertSame('refused', $first['record']['status']);
        self::assertSame(1, $first['record']['attempts']);

        $second = $this->store->decideNumber($id, hash('sha256', '42'));
        self::assertFalse($second['decided']);
        self::assertSame('refused', $second['record']['status']);
        self::assertSame(1, $second['record']['attempts']);
    }

    public function testExpiredChallengeIsReportedAsExpired(): void
    {
        $challenge = $this->store->createChallenge('admin', '123456789', 'hash', '203.0.113.10', 30, 1);
        $id = (string) $challenge['id'];
        // Force une expiration passée sans attendre.
        $this->store->updateChallenge($id, ['expires_at' => time() - 1]);

        $record = $this->store->challenge($id);
        self::assertNotNull($record);
        self::assertSame('expired', $record['status']);
        self::assertSame('expired', $this->store->recordAttempt($id)['status']);
    }

    public function testLinkCodeIsSingleUseAndCarriesAuthVersion(): void
    {
        $link = $this->store->createLink('admin', 3, 600);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{16}\z/', $link['code']);
        self::assertSame(
            ['user_id' => 'admin', 'auth_version' => 3],
            $this->store->consumeLink($link['code']),
        );
        self::assertNull($this->store->consumeLink($link['code']));

        self::assertNull($this->store->consumeLink('code-invalide'));
        self::assertNull($this->store->consumeLink(str_repeat('a', 16)));
    }

    public function testLinksCanBeRevokedForOneAccount(): void
    {
        $first = $this->store->createLink('admin', 1, 600);
        $second = $this->store->createLink('admin', 1, 600);
        $other = $this->store->createLink('other', 1, 600);

        $this->store->revokeLinks('admin');

        self::assertNull($this->store->consumeLink($first['code']));
        self::assertNull($this->store->consumeLink($second['code']));
        self::assertSame('other', $this->store->consumeLink($other['code'])['user_id'] ?? null);
    }

    public function testOffsetAndWebhookMarker(): void
    {
        self::assertSame(0, $this->store->offset());
        $this->store->setOffset(42);
        self::assertSame(42, $this->store->offset());

        self::assertFalse($this->store->isWebhookActive());
        $this->store->markWebhookActive();
        self::assertTrue($this->store->isWebhookActive());
        $this->store->clearWebhookActive();
        self::assertFalse($this->store->isWebhookActive());
    }
}
