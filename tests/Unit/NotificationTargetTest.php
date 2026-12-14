<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Backup\NotificationService;

final class NotificationTargetTest extends TestCase
{
    private const CHANNEL = [
        'bot_token' => 'standard:token',
        'chat_id' => '-1001',
        'error_bot_token' => 'error:token',
        'error_chat_id' => '-1002',
    ];

    public function testSuccessUsesStandardBotAndChat(): void
    {
        self::assertSame(
            ['token' => 'standard:token', 'chat_id' => '-1001'],
            NotificationService::telegramTarget(self::CHANNEL, false),
        );
    }

    public function testFailureUsesDedicatedErrorBotAndChat(): void
    {
        self::assertSame(
            ['token' => 'error:token', 'chat_id' => '-1002'],
            NotificationService::telegramTarget(self::CHANNEL, true),
        );
    }

    public function testFailureFallsBackToStandardTargetWhenErrorValuesAreAbsent(): void
    {
        $channel = ['bot_token' => 'standard:token', 'chat_id' => '-1001'];
        self::assertSame(
            ['token' => 'standard:token', 'chat_id' => '-1001'],
            NotificationService::telegramTarget($channel, true),
        );
    }

    public function testFailureFallsBackOnEmptyErrorValues(): void
    {
        $channel = [
            'bot_token' => 'standard:token',
            'chat_id' => '-1001',
            'error_bot_token' => '',
            'error_chat_id' => '',
        ];
        self::assertSame(
            ['token' => 'standard:token', 'chat_id' => '-1001'],
            NotificationService::telegramTarget($channel, true),
        );
    }

    public function testFailureCanUseDedicatedBotWithStandardChat(): void
    {
        $channel = [
            'bot_token' => 'standard:token',
            'chat_id' => '-1001',
            'error_bot_token' => 'error:token',
        ];
        self::assertSame(
            ['token' => 'error:token', 'chat_id' => '-1001'],
            NotificationService::telegramTarget($channel, true),
        );
    }
}
