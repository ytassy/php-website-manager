<?php

declare(strict_types=1);

namespace WebsiteManager\Tests\Support;

use WebsiteManager\Auth\Telegram\TelegramTransport;

/** Transport Telegram simulé pour les tests, sans réseau. */
final class FakeTelegramTransport implements TelegramTransport
{
    /** @var list<array{method:string,payload:array<string,mixed>,timeout:?int}> */
    public array $calls = [];

    /** @var list<array{ok:bool,result:mixed,error_code:int,description:string}> */
    public array $responses = [];

    public function call(string $method, array $payload, ?int $timeout = null): array
    {
        $this->calls[] = ['method' => $method, 'payload' => $payload, 'timeout' => $timeout];
        if ($this->responses !== []) {
            return array_shift($this->responses);
        }
        return [
            'ok' => true,
            'result' => ['message_id' => 100 + count($this->calls)],
            'error_code' => 0,
            'description' => '',
        ];
    }

    /** @return array{method:string,payload:array<string,mixed>,timeout:?int}|null */
    public function last(string $method): ?array
    {
        for ($index = count($this->calls) - 1; $index >= 0; --$index) {
            if ($this->calls[$index]['method'] === $method) {
                return $this->calls[$index];
            }
        }
        return null;
    }

    /** @return list<array{method:string,payload:array<string,mixed>,timeout:?int}> */
    public function byMethod(string $method): array
    {
        return array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['method'] === $method,
        ));
    }
}
