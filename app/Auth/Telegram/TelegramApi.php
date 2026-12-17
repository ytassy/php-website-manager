<?php

declare(strict_types=1);

namespace WebsiteManager\Auth\Telegram;

use WebsiteManager\Config\Configuration;
use WebsiteManager\Support\Logger;

/** Appels HTTPS à l'API Bot Telegram, sans jamais journaliser le jeton. */
final class TelegramApi implements TelegramTransport
{
    private const BASE_URL = 'https://api.telegram.org/bot';

    public function __construct(
        private readonly Configuration $config,
        private readonly Logger $logger,
    ) {
    }

    public function call(string $method, array $payload, ?int $timeout = null): array
    {
        $token = $this->config->telegramBotToken();
        if ($token === '') {
            return [
                'ok' => false,
                'result' => null,
                'error_code' => 0,
                'description' => 'Bot Telegram non configuré.',
            ];
        }
        if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $method) !== 1) {
            return [
                'ok' => false,
                'result' => null,
                'error_code' => 0,
                'description' => 'Méthode Telegram invalide.',
            ];
        }

        $timeout ??= $this->config->telegramTimeout();
        $curl = curl_init(self::BASE_URL . $token . '/' . $method);
        if ($curl === false) {
            return ['ok' => false, 'result' => null, 'error_code' => 0, 'description' => 'Initialisation HTTP impossible.'];
        }
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => max(1, $timeout),
                CURLOPT_TIMEOUT => max(1, $timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'User-Agent: PHP-Website-Manager'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            $body = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($body === false) {
                $this->logger->warning('Appel Telegram interrompu.', ['method' => $method, 'status' => $status]);
                return ['ok' => false, 'result' => null, 'error_code' => 0, 'description' => 'Échec réseau Telegram.'];
            }
            /** @var mixed $decoded */
            $decoded = json_decode((string) $body, true, 16);
            if (!is_array($decoded)) {
                return ['ok' => false, 'result' => null, 'error_code' => $status, 'description' => 'Réponse Telegram illisible.'];
            }
            $ok = ($decoded['ok'] ?? false) === true;
            if (!$ok) {
                $this->logger->warning('Appel Telegram en échec.', [
                    'method' => $method,
                    'status' => $status,
                    'error_code' => (int) ($decoded['error_code'] ?? $status),
                ]);
            }
            return [
                'ok' => $ok,
                'result' => $decoded['result'] ?? null,
                'error_code' => (int) ($decoded['error_code'] ?? $status),
                'description' => is_string($decoded['description'] ?? null)
                    ? mb_substr($decoded['description'], 0, 300) : '',
            ];
        } finally {
            curl_close($curl);
        }
    }
}
