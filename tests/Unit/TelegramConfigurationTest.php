<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Config\ConfigurationException;
use WebsiteManager\Tests\Support\ConfigurationFixture;
use WebsiteManager\Tests\Support\TempDir;

final class TelegramConfigurationTest extends TestCase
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

    public function testTelegramDefaultsToDisabled(): void
    {
        $config = ConfigurationFixture::make($this->temp->path());

        self::assertFalse($config->telegramMfaEnabled());
        self::assertSame('', $config->telegramBotToken());
        self::assertSame('auto', $config->telegramDelivery());
        self::assertSame(10, $config->telegramLinkTtlMinutes());
        self::assertStringEndsWith('/telegram.php', $config->telegramWebhookUrl());
        self::assertSame(48, strlen($config->telegramWebhookSecret()));
    }

    public function testEnabledTelegramRequiresAValidToken(): void
    {
        $this->expectException(ConfigurationException::class);
        ConfigurationFixture::make($this->temp->path(), [
            'security' => [
                'two_factor' => [
                    'telegram' => ['enabled' => true, 'bot_token' => ''],
                ],
            ],
        ]);
    }

    public function testDeliveryMustBeKnown(): void
    {
        $this->expectException(ConfigurationException::class);
        ConfigurationFixture::make($this->temp->path(), [
            'security' => [
                'two_factor' => [
                    'telegram' => [
                        'enabled' => true,
                        'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz',
                        'delivery' => 'carrier-pigeon',
                    ],
                ],
            ],
        ]);
    }

    public function testValidTelegramConfigurationIsNormalized(): void
    {
        $config = ConfigurationFixture::make($this->temp->path(), [
            'security' => [
                'two_factor' => [
                    'telegram' => [
                        'enabled' => true,
                        'bot_token' => '123456:abcdefghijklmnopqrstuvwxyz',
                        'bot_username' => '@wm_test_bot',
                        'delivery' => 'webhook',
                        'timeout' => 8,
                        'link_ttl_minutes' => 15,
                    ],
                ],
            ],
        ]);

        self::assertTrue($config->telegramMfaEnabled());
        self::assertSame('wm_test_bot', $config->telegramBotUsername());
        self::assertSame('webhook', $config->telegramDelivery());
        self::assertSame(8, $config->telegramTimeout());
        self::assertSame(15, $config->telegramLinkTtlMinutes());
    }
}
