<?php

declare(strict_types=1);

namespace WebsiteManager\Auth\Telegram;

/** Transport minimal vers l'API Bot Telegram, injectable pour les tests. */
interface TelegramTransport
{
    /**
     * @param array<string, mixed> $payload
     * @return array{ok:bool,result:mixed,error_code:int,description:string}
     */
    public function call(string $method, array $payload, ?int $timeout = null): array;
}
